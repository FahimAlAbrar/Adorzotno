<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PaymentGatewayException;
use App\Models\Coupon;
use App\Models\CustomerLedger;
use App\Models\InventoryBatch;
use App\Models\InventoryTransaction;
use App\Models\OnlinePaymentTransaction;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\ShipmentZone;
use App\Models\Sku;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Services\SslCommerzPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OrderController extends BaseApiController
{
    /**
     * Create order from cart
     */
    public function checkout(Request $request, SslCommerzPaymentService $paymentService): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return $this->unauthorized('Not authenticated');
        }

        $validator = Validator::make($request->all(), [
            'items' => 'required|array',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'shipping_address' => 'required|string',
            'phone' => 'required|string',
            'payment_method' => ['nullable', Rule::in(['cod', 'online'])],
            'email' => [Rule::requiredIf($request->input('payment_method') === 'online'), 'nullable', 'email'],
            'customer_name' => 'nullable|string|max:255',
            'coupon_code' => 'nullable|string',
            'shipment_zone_id' => [
                'nullable',
                'integer',
                Rule::exists('shipping_zones', 'id')->where('status', 'active'),
            ],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $paymentMethod = $request->input('payment_method', 'cod');

        if ($paymentMethod === 'online' && ! $paymentService->isConfigured()) {
            return $this->error(null, 'Online payments are not configured. Please choose cash on delivery or contact support.', 503);
        }

        DB::beginTransaction();
        try {
            $customer = $this->authenticatedCustomer(true);
            $cartItems = $request->items;
            $totalAmount = 0;
            $coupon = null;
            $couponDiscountAmount = 0.0;
            $shipmentZone = $request->filled('shipment_zone_id')
                ? ShipmentZone::query()->find((int) $request->shipment_zone_id)
                : null;
            $shippingFee = $shipmentZone ? (float) $shipmentZone->charge : 0.0;
            $products = Product::query()
                ->with(['productImages', 'sku.stockBalances'])
                ->whereIn('id', collect($cartItems)->pluck('product_id')->unique()->values())
                ->get()
                ->keyBy('id');

            $activeWarehouses = $this->getActiveCheckoutWarehouses();

            if ($activeWarehouses->isEmpty()) {
                DB::rollBack();

                return $this->error(null, 'No active warehouse is configured for online checkout', 400);
            }

            $fulfillmentPlan = $this->planCheckoutFulfillment($cartItems, $products, $activeWarehouses);

            if (isset($fulfillmentPlan['error'])) {
                DB::rollBack();

                return $this->error(null, $fulfillmentPlan['error'], 400);
            }

            $primaryWarehouse = $fulfillmentPlan['primary_warehouse'];
            $branchId = (int) $primaryWarehouse->branch_id;

            // Create order
            $orderNumber = 'ORD-'.date('YmdHis').'-'.$user->id;

            $order = SalesOrder::create([
                'branch_id' => $branchId,
                'warehouse_id' => (int) $primaryWarehouse->id,
                'order_no' => $orderNumber,
                'customer_id' => $customer?->id,
                'cashier_id' => $user->id,
                'sales_channel' => 'online',
                'order_date' => now(),
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'fulfillment_status' => 'unfulfilled',
                'sub_total' => 0,
                'grand_total' => 0,
                'paid_total' => 0,
                'due_total' => 0,
                'shipping_fee' => $shippingFee,
                'customer_note' => $request->notes ?? null,
                'internal_note' => $this->buildInternalNote($request, $shipmentZone),
            ]);

            if ($customer !== null) {
                $customer->shipping_address = $request->shipping_address;
                $customer->phone = $request->phone;
                $customer->save();
            }

            // Create order items and update stock
            $subTotal = 0;
            foreach ($fulfillmentPlan['items_plan'] as $itemPlan) {
                $product = $itemPlan['product'];
                $itemQuantity = (int) $itemPlan['quantity'];

                $unitPrice = $product->default_discount_type === 'percent' && $product->default_discount_value > 0
                    ? $product->selling_price - ($product->selling_price * $product->default_discount_value / 100)
                    : $product->selling_price - $product->default_discount_value;
                $itemTotal = $unitPrice * $itemQuantity;
                $subTotal += $itemTotal;
                $totalAmount += $itemTotal;

                foreach ($itemPlan['allocations'] as $allocation) {
                    $allocWarehouse = $allocation['warehouse'];
                    $allocSku = $allocation['sku'];
                    $allocQuantity = (int) $allocation['quantity'];
                    $allocBranchId = (int) ($allocWarehouse->branch_id ?? $branchId);

                    $batchAllocations = $this->deductCheckoutStock(
                        $allocSku,
                        $allocBranchId,
                        (int) $allocWarehouse->id,
                        (int) $order->id,
                        $allocQuantity,
                        (int) $user->id,
                        $orderNumber
                    );

                    foreach ($batchAllocations as $batchAlloc) {
                        $allocatedQuantity = (int) $batchAlloc['quantity'];

                        SalesOrderItem::create([
                            'sales_order_id' => $order->id,
                            'sku_id' => $allocSku->id,
                            'warehouse_id' => (int) $allocWarehouse->id,
                            'batch_id' => $batchAlloc['batch_id'],
                            'quantity' => $allocatedQuantity,
                            'unit_price' => $unitPrice,
                            'cost_price' => (float) ($batchAlloc['unit_cost'] ?? $allocSku->cost_price ?? 0),
                            'discount_amount' => 0,
                            'tax_amount' => 0,
                            'line_total' => $unitPrice * $allocatedQuantity,
                            'returned_quantity' => 0,
                        ]);
                    }
                }
            }

            if ($request->filled('coupon_code')) {
                $couponCode = trim((string) $request->input('coupon_code'));
                $coupon = Coupon::query()
                    ->whereRaw('LOWER(code) = ?', [mb_strtolower($couponCode)])
                    ->lockForUpdate()
                    ->first();

                if ($coupon === null) {
                    DB::rollBack();

                    return $this->notFound('Coupon not found');
                }

                if (! $coupon->isCurrentlyValid()) {
                    DB::rollBack();

                    return $this->error(null, 'Coupon is not active or has expired', 400);
                }

                if ($coupon->min_order_amount !== null && $subTotal < (float) $coupon->min_order_amount) {
                    DB::rollBack();

                    return $this->error([
                        'min_order_amount' => (float) $coupon->min_order_amount,
                    ], 'Order total does not meet the coupon minimum amount', 400);
                }

                $couponDiscountAmount = $coupon->calculateDiscount($subTotal);
            }

            // Update order total
            $grandTotal = round(max(0, $totalAmount - $couponDiscountAmount) + $shippingFee, 2);
            $order->update([
                'grand_total' => $grandTotal,
                'sub_total' => $subTotal,
                'cart_discount_total' => $couponDiscountAmount,
                'due_total' => $grandTotal,
                'paid_total' => 0,
            ]);
            CustomerLedger::syncSalesOrderEntry($order);

            if ($coupon !== null && $couponDiscountAmount > 0) {
                $order->coupons()->attach($coupon->id, [
                    'discount_amount' => $couponDiscountAmount,
                ]);

                $coupon->increment('used_count');
            }

            $paymentUrl = $paymentMethod === 'online'
                ? $paymentService->initiate($order, $user, $request)
                : null;

            DB::commit();

            return $this->success([
                'order' => $order->load(['items.sku.product', 'coupons', 'items.sku.product.reviews' => function ($query) {
                    $query->where(function ($reviewQuery) {
                        $reviewQuery->whereNull('status')
                            ->orWhereRaw('LOWER(status) = ?', ['approved']);
                    })->with('customer')->latest();
                }, ]),
                'order_number' => $orderNumber,
                'sub_total' => $subTotal,
                'discount_amount' => $couponDiscountAmount,
                'coupon' => $coupon ? $this->formatCouponForResponse($coupon, $couponDiscountAmount) : null,
                'shipping_fee' => $shippingFee,
                'total_amount' => $grandTotal,
                'payment_url' => $paymentUrl,
            ], 'Order created successfully', 201);
        } catch (PaymentGatewayException $e) {
            DB::rollBack();
            Log::warning('Online payment initialization failed.', [
                'user_id' => $user->id,
                'reason' => $e->getMessage(),
            ]);

            return $this->error(null, 'Online payment could not be initialized. Please try again or choose cash on delivery.', 502);
        } catch (\RuntimeException $e) {
            DB::rollBack();

            return $this->error(null, $e->getMessage(), 400);
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->serverError('Order creation failed: '.$e->getMessage());
        }
    }

    public function confirmPaidOrder($id, Request $request): JsonResponse
    {
        if ($request->user() === null) {
            return $this->unauthorized('Not authenticated');
        }

        $customer = $this->authenticatedCustomer();

        if ($customer === null) {
            return $this->notFound('Order not found');
        }

        $result = DB::transaction(function () use ($id, $customer) {
            $order = SalesOrder::query()
                ->where('customer_id', $customer?->id)
                ->lockForUpdate()
                ->find($id);

            if ($order === null) {
                return ['error' => 'not_found'];
            }

            if ($order->status === 'cancelled') {
                return ['error' => 'cancelled'];
            }

            if ($order->payment_status !== 'paid') {
                return ['error' => 'payment_required'];
            }

            if ($order->status === 'pending') {
                $order->update(['status' => 'processing']);
            }

            return ['order' => $order->fresh(['items.sku.product', 'coupons'])];
        });

        if (isset($result['error'])) {
            return match ($result['error']) {
                'not_found' => $this->notFound('Order not found'),
                'cancelled' => $this->error(null, 'Cancelled orders cannot be placed.', 400),
                default => $this->error(null, 'Payment must be verified before placing this order.', 400),
            };
        }

        return $this->success([
            'order' => $result['order'],
        ], 'Order placed successfully', 200);
    }

    /**
     * Get user's orders
     */
    public function index(Request $request): JsonResponse
    {
        if ($request->user() === null) {
            return $this->unauthorized('Not authenticated');
        }

        $customer = $this->authenticatedCustomer();

        $orders = SalesOrder::where('customer_id', $customer?->id)
            ->with(['items.sku.product.sku.stockBalances', 'items.sku.stockBalances', 'coupons', 'items.sku.product.reviews' => function ($query) {
                $query->where(function ($reviewQuery) {
                    $reviewQuery->whereNull('status')
                        ->orWhereRaw('LOWER(status) = ?', ['approved']);
                })->with('customer')->latest();
            }])
            ->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 10);
        $this->decorateOrdersWithStorefrontProductData($orders->getCollection());

        return $this->success($orders->toArray(), 'Orders retrieved successfully', 200);
    }

    /**
     * Get order details
     *
     * @param  int  $id
     */
    public function show($id): JsonResponse
    {
        if (request()->user() === null) {
            return $this->unauthorized('Not authenticated');
        }

        $customer = $this->authenticatedCustomer();

        $order = SalesOrder::with(['items.sku.product.sku.stockBalances', 'items.sku.stockBalances', 'coupons', 'items.sku.product.reviews' => function ($query) {
            $query->where(function ($reviewQuery) {
                $reviewQuery->whereNull('status')
                    ->orWhereRaw('LOWER(status) = ?', ['approved']);
            })->with('customer')->latest();
        }])
            ->where('customer_id', $customer?->id)
            ->find($id);

        if (! $order) {
            return $this->notFound('Order not found');
        }

        $this->decorateOrderWithStorefrontProductData($order);

        return $this->success([
            'order' => $order,
        ], 'Order retrieved successfully', 200);
    }

    /**
     * Get order invoice
     *
     * @param  int  $id
     */
    public function invoice($id): JsonResponse
    {
        if (request()->user() === null) {
            return $this->unauthorized('Not authenticated');
        }

        $customer = $this->authenticatedCustomer();

        $order = SalesOrder::with(['items.sku.product', 'coupons'])
            ->where('customer_id', $customer?->id)
            ->find($id);

        if (! $order) {
            return $this->notFound('Order not found');
        }

        // Prefer a verified (paid) online transaction, otherwise the most recent attempt,
        // so the receipt can show the payment-gateway reference for this order.
        $onlineTransaction = OnlinePaymentTransaction::query()
            ->where('sales_order_id', $order->id)
            ->orderByRaw("CASE WHEN status = 'paid' THEN 0 ELSE 1 END")
            ->latest()
            ->first();

        $latestPayment = $order->payments()->latest('payment_date')->first();

        return $this->success([
            'order' => $order,
            'invoice' => [
                'invoice_no' => $order->invoice_no,
                'order_no' => $order->order_no,
                'issued_at' => optional($order->order_date)->toISOString(),
                'customer_name' => $order->customer?->name,
                'customer_phone' => $order->customer?->phone,
                'shipping_address' => $order->customer?->shipping_address,
                'items' => $order->items->map(fn ($item) => [
                    'product_id' => $item->sku?->product?->id,
                    'product_name' => $item->sku?->product?->name,
                    'sku_id' => $item->sku_id,
                    'sku_code' => $item->sku?->sku_code,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'line_total' => (float) $item->line_total,
                ])->values(),
                'sub_total' => (float) $order->sub_total,
                'discount_amount' => (float) $order->cart_discount_total,
                'coupons' => $order->coupons->map(fn (Coupon $coupon) => $this->formatCouponForResponse(
                    $coupon,
                    (float) ($coupon->pivot?->discount_amount ?? 0)
                ))->values(),
                'shipping_fee' => (float) $order->shipping_fee,
                'grand_total' => (float) $order->grand_total,
                'paid_total' => (float) $order->paid_total,
                'due_total' => (float) $order->due_total,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
            ],
            'payment' => $onlineTransaction ? [
                'provider' => $onlineTransaction->provider,
                'method' => $latestPayment?->payment_method,
                'transaction_id' => $onlineTransaction->tran_id,
                'gateway_reference' => $onlineTransaction->gateway_payment_id,
                'card_type' => data_get($onlineTransaction->gateway_response, 'card_type'),
                'status' => $onlineTransaction->status,
                'amount' => (float) $onlineTransaction->amount,
                'currency' => $onlineTransaction->currency,
                'paid_at' => optional($onlineTransaction->paid_at)->toISOString(),
            ] : null,
            'invoice_url' => null,
        ], 'Invoice retrieved successfully', 200);
    }

    /**
     * Cancel order
     *
     * @param  int  $id
     */
    public function cancel($id, Request $request): JsonResponse
    {
        if ($request->user() === null) {
            return $this->unauthorized('Not authenticated');
        }

        $customer = $this->authenticatedCustomer();

        $order = SalesOrder::with('items.sku.product')
            ->where('customer_id', $customer?->id)
            ->find($id);

        if (! $order) {
            return $this->notFound('Order not found');
        }

        if ($order->status !== 'pending') {
            return $this->error(null, 'Only pending orders can be cancelled', 400);
        }

        if (
            $order->payment_status === 'paid'
            || OnlinePaymentTransaction::query()
                ->where('sales_order_id', $order->id)
                ->where('status', 'pending')
                ->exists()
        ) {
            return $this->error(null, 'Orders with a completed or pending online payment cannot be cancelled here. Please contact support.', 400);
        }

        DB::beginTransaction();
        try {
            $order = SalesOrder::query()
                ->with('items.sku.product')
                ->where('customer_id', $customer?->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($order->status !== 'pending') {
                DB::rollBack();

                return $this->error(null, 'Only pending orders can be cancelled', 400);
            }

            if (
                $order->payment_status === 'paid'
                || OnlinePaymentTransaction::query()
                    ->where('sales_order_id', $order->id)
                    ->where('status', 'pending')
                    ->exists()
            ) {
                DB::rollBack();

                return $this->error(null, 'Orders with a completed or pending online payment cannot be cancelled here. Please contact support.', 400);
            }

            foreach ($order->items as $item) {
                $this->restoreCheckoutStock($order, $item, (int) $request->user()->id);
            }

            $order->update([
                'status' => 'cancelled',
                'payment_status' => $order->paid_total > 0 ? 'partial' : 'unpaid',
            ]);

            DB::commit();

            return $this->success([
                'order' => $order,
            ], 'Order cancelled successfully', 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->serverError('Order cancellation failed: '.$e->getMessage());
        }
    }

    private function getActiveCheckoutWarehouses()
    {
        return Warehouse::query()
            ->with('branch')
            ->where(function ($query) {
                $query->whereNull('is_active')
                    ->orWhere('is_active', true);
            })
            ->whereHas('branch', function ($query) {
                $query->whereNull('is_active')
                    ->orWhere('is_active', true);
            })
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    private function planCheckoutFulfillment(array $cartItems, $products, $activeWarehouses): array
    {
        // 1. Total available check across active warehouses
        foreach ($cartItems as $item) {
            $product = $products->get((int) $item['product_id']);
            if (! $product) {
                return ['error' => 'One or more items are not available'];
            }

            $totalAvailable = (int) $activeWarehouses->sum(
                fn (Warehouse $wh) => $this->getProductAvailableStockForWarehouse($product, (int) $wh->id)
            );

            if ((int) $item['quantity'] > $totalAvailable) {
                return ['error' => "{$product->name}: Only {$totalAvailable} in stock"];
            }
        }

        // 2. Check if a single warehouse can fulfill all items
        $singleWarehouseCandidates = [];
        foreach ($activeWarehouses as $wh) {
            $canFulfill = true;
            $totalStockForCart = 0;
            foreach ($cartItems as $item) {
                $product = $products->get((int) $item['product_id']);
                $stock = $this->getProductAvailableStockForWarehouse($product, (int) $wh->id);
                if ($stock < (int) $item['quantity']) {
                    $canFulfill = false;
                    break;
                }
                $totalStockForCart += $stock;
            }

            if ($canFulfill) {
                $singleWarehouseCandidates[] = [
                    'warehouse' => $wh,
                    'is_default' => (bool) $wh->is_default,
                    'total_stock' => $totalStockForCart,
                ];
            }
        }

        if (! empty($singleWarehouseCandidates)) {
            // Prefer default warehouse, then warehouse with highest stock
            usort($singleWarehouseCandidates, function ($a, $b) {
                if ($a['is_default'] !== $b['is_default']) {
                    return $b['is_default'] <=> $a['is_default'];
                }

                return $b['total_stock'] <=> $a['total_stock'];
            });

            $chosenWarehouse = $singleWarehouseCandidates[0]['warehouse'];
            $itemsPlan = [];
            foreach ($cartItems as $item) {
                $product = $products->get((int) $item['product_id']);
                $quantity = (int) $item['quantity'];
                $sku = $this->selectCheckoutSku($product, $quantity, (int) $chosenWarehouse->id);
                if (! $sku) {
                    return ['error' => "{$product->name}: No stockable SKU is available"];
                }
                $itemsPlan[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'allocations' => [
                        [
                            'warehouse' => $chosenWarehouse,
                            'sku' => $sku,
                            'quantity' => $quantity,
                        ],
                    ],
                ];
            }

            return [
                'primary_warehouse' => $chosenWarehouse,
                'primary_branch_id' => (int) $chosenWarehouse->branch_id,
                'items_plan' => $itemsPlan,
            ];
        }

        // 3. Multi-warehouse fulfillment:
        // Pick primary warehouse based on which warehouse can fulfill the most items
        $warehouseScores = [];
        foreach ($activeWarehouses as $wh) {
            $fulfilledItemsCount = 0;
            foreach ($cartItems as $item) {
                $product = $products->get((int) $item['product_id']);
                if ($this->getProductAvailableStockForWarehouse($product, (int) $wh->id) >= (int) $item['quantity']) {
                    $fulfilledItemsCount++;
                }
            }
            $warehouseScores[] = [
                'warehouse' => $wh,
                'score' => $fulfilledItemsCount,
                'is_default' => (bool) $wh->is_default,
            ];
        }

        usort($warehouseScores, function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $b['is_default'] <=> $a['is_default'];
        });

        $primaryWarehouse = $warehouseScores[0]['warehouse'];
        $itemsPlan = [];

        foreach ($cartItems as $item) {
            $product = $products->get((int) $item['product_id']);
            $remaining = (int) $item['quantity'];
            $itemAllocations = [];

            // First check if primary warehouse can fulfill the entire item
            if ($this->getProductAvailableStockForWarehouse($product, (int) $primaryWarehouse->id) >= $remaining) {
                $sku = $this->selectCheckoutSku($product, $remaining, (int) $primaryWarehouse->id);
                if ($sku) {
                    $itemAllocations[] = [
                        'warehouse' => $primaryWarehouse,
                        'sku' => $sku,
                        'quantity' => $remaining,
                    ];
                    $remaining = 0;
                }
            }

            // Next check if another single warehouse can fulfill the entire item
            if ($remaining > 0) {
                foreach ($activeWarehouses as $wh) {
                    if ($wh->id === $primaryWarehouse->id) {
                        continue;
                    }
                    if ($this->getProductAvailableStockForWarehouse($product, (int) $wh->id) >= $remaining) {
                        $sku = $this->selectCheckoutSku($product, $remaining, (int) $wh->id);
                        if ($sku) {
                            $itemAllocations[] = [
                                'warehouse' => $wh,
                                'sku' => $sku,
                                'quantity' => $remaining,
                            ];
                            $remaining = 0;
                            break;
                        }
                    }
                }
            }

            // If still remaining, split across warehouses that have stock
            if ($remaining > 0) {
                $orderedWarehouses = $activeWarehouses->sortByDesc(fn ($w) => $w->id === $primaryWarehouse->id ? 1 : 0);
                foreach ($orderedWarehouses as $wh) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $whStock = $this->getProductAvailableStockForWarehouse($product, (int) $wh->id);
                    if ($whStock <= 0) {
                        continue;
                    }

                    $take = min($remaining, $whStock);
                    $sku = $this->selectCheckoutSku($product, $take, (int) $wh->id);
                    if (! $sku) {
                        $sku = Sku::query()
                            ->with('stockBalances')
                            ->where('product_id', $product->id)
                            ->get()
                            ->first(fn ($s) => $this->getSkuAvailableStockForWarehouse($s, (int) $wh->id) > 0);
                        if ($sku) {
                            $skuStock = $this->getSkuAvailableStockForWarehouse($sku, (int) $wh->id);
                            $take = min($take, $skuStock);
                        }
                    }

                    if ($sku && $take > 0) {
                        $itemAllocations[] = [
                            'warehouse' => $wh,
                            'sku' => $sku,
                            'quantity' => $take,
                        ];
                        $remaining -= $take;
                    }
                }
            }

            if ($remaining > 0) {
                return ['error' => "{$product->name}: Unable to allocate sufficient stock across warehouses"];
            }

            $itemsPlan[] = [
                'product' => $product,
                'quantity' => (int) $item['quantity'],
                'allocations' => $itemAllocations,
            ];
        }

        return [
            'primary_warehouse' => $primaryWarehouse,
            'primary_branch_id' => (int) $primaryWarehouse->branch_id,
            'items_plan' => $itemsPlan,
        ];
    }

    private function selectCheckoutSku(Product $product, int $quantity, int $warehouseId): ?Sku
    {
        $skus = Sku::query()
            ->with('stockBalances')
            ->where('product_id', $product->id)
            ->get();

        return $skus
            ->sortByDesc(fn (Sku $sku) => $this->getSkuAvailableStockForWarehouse($sku, $warehouseId))
            ->first(fn (Sku $sku) => $this->getSkuAvailableStockForWarehouse($sku, $warehouseId) >= $quantity);
    }

    private function getProductAvailableStockForWarehouse(Product $product, int $warehouseId): int
    {
        if (! $product->relationLoaded('sku')) {
            $product->load('sku.stockBalances');
        }

        return (int) $product->sku->sum(fn (Sku $sku) => $this->getSkuAvailableStockForWarehouse($sku, $warehouseId));
    }

    private function getSkuAvailableStockForWarehouse(Sku $sku, int $warehouseId): int
    {
        if (! $sku->relationLoaded('stockBalances')) {
            $sku->load('stockBalances');
        }

        return (int) $sku->stockBalances
            ->where('warehouse_id', $warehouseId)
            ->sum(fn (StockBalance $balance) => max(
                0,
                (int) $balance->available_quantity - (int) $balance->reserved_quantity
            ));
    }

    private function deductCheckoutStock(
        Sku $sku,
        int $branchId,
        int $warehouseId,
        int $orderId,
        int $quantity,
        int $userId,
        string $orderNumber
    ): array {
        $remaining = $quantity;
        $allocations = [];
        $balances = StockBalance::query()
            ->with('batch')
            ->where('branch_id', $branchId)
            ->where('warehouse_id', $warehouseId)
            ->where('sku_id', $sku->id)
            ->whereRaw('(available_quantity - reserved_quantity) > 0')
            ->orderByRaw('batch_id IS NULL')
            ->orderBy('batch_id')
            ->lockForUpdate()
            ->get();

        foreach ($balances as $balance) {
            if ($remaining <= 0) {
                break;
            }

            $available = max(0, (int) $balance->available_quantity - (int) $balance->reserved_quantity);
            $deductQuantity = min($remaining, $available);

            if ($deductQuantity <= 0) {
                continue;
            }

            $balance->available_quantity = (int) $balance->available_quantity - $deductQuantity;
            $balance->updated_at = now();
            $balance->save();

            if ($balance->batch_id !== null) {
                InventoryBatch::query()
                    ->whereKey($balance->batch_id)
                    ->lockForUpdate()
                    ->decrement('available_quantity', $deductQuantity);
            }

            InventoryTransaction::create([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'sku_id' => (int) $sku->id,
                'batch_id' => $balance->batch_id,
                'reference_type' => 'sales_order',
                'reference_id' => $orderId,
                'movement_type' => 'sale',
                'quantity' => -$deductQuantity,
                'balance_after' => (int) $balance->available_quantity,
                'unit_cost' => $balance->batch?->purchase_price ?? $sku->cost_price ?? 0,
                'remarks' => 'Online checkout '.$orderNumber,
                'occurred_at' => now(),
                'created_by' => $userId,
            ]);

            $allocations[] = [
                'batch_id' => $balance->batch_id,
                'quantity' => $deductQuantity,
                'unit_cost' => $balance->batch?->purchase_price ?? $sku->cost_price ?? 0,
            ];

            $remaining -= $deductQuantity;
        }

        if ($remaining > 0) {
            throw new \RuntimeException("{$sku->product?->name}: Only ".($quantity - $remaining).' in stock');
        }

        return $allocations;
    }

    private function restoreCheckoutStock(SalesOrder $order, SalesOrderItem $item, int $userId): void
    {
        $warehouseId = $item->warehouse_id ?: $order->warehouse_id;

        if ($warehouseId === null || $item->sku_id === null) {
            return;
        }

        $warehouse = Warehouse::query()->find((int) $warehouseId);
        $branchId = (int) ($warehouse?->branch_id ?? $order->branch_id);

        if ($branchId <= 0) {
            return;
        }

        $quantity = (int) $item->quantity;
        $balance = StockBalance::query()->lockForUpdate()->firstOrNew([
            'branch_id' => $branchId,
            'warehouse_id' => (int) $warehouseId,
            'sku_id' => (int) $item->sku_id,
            'batch_id' => $item->batch_id,
        ], [
            'available_quantity' => 0,
            'reserved_quantity' => 0,
            'reorder_level' => 0,
        ]);

        $balance->available_quantity = (int) $balance->available_quantity + $quantity;
        $balance->updated_at = now();
        $balance->save();

        if ($item->batch_id !== null) {
            InventoryBatch::query()
                ->whereKey($item->batch_id)
                ->lockForUpdate()
                ->increment('available_quantity', $quantity);
        }

        InventoryTransaction::create([
            'branch_id' => $branchId,
            'warehouse_id' => (int) $warehouseId,
            'sku_id' => (int) $item->sku_id,
            'batch_id' => $item->batch_id,
            'reference_type' => 'sales_order',
            'reference_id' => (int) $order->id,
            'movement_type' => 'sale_cancel',
            'quantity' => $quantity,
            'balance_after' => (int) $balance->available_quantity,
            'unit_cost' => $item->cost_price,
            'remarks' => 'Online order cancellation '.$order->order_no,
            'occurred_at' => now(),
            'created_by' => $userId,
        ]);
    }

    private function formatCouponForResponse(Coupon $coupon, float $discountAmount): array
    {
        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'discount_type' => $coupon->discount_type,
            'discount_value' => (float) $coupon->discount_value,
            'discount_amount' => round($discountAmount, 2),
            'min_order_amount' => $coupon->min_order_amount !== null ? (float) $coupon->min_order_amount : null,
            'max_discount_amount' => $coupon->max_discount_amount !== null ? (float) $coupon->max_discount_amount : null,
            'usage_limit' => $coupon->usage_limit,
            'used_count' => (int) $coupon->used_count,
            'status' => $coupon->status,
        ];
    }

    private function decorateOrdersWithStorefrontProductData($orders): void
    {
        $orders->each(fn (SalesOrder $order) => $this->decorateOrderWithStorefrontProductData($order));
    }

    private function decorateOrderWithStorefrontProductData(SalesOrder $order): void
    {
        $order->items->each(function (SalesOrderItem $item) {
            if ($item->sku !== null) {
                $this->decorateSkuWithStock($item->sku);
            }

            if ($item->sku?->product !== null) {
                $this->decorateProductWithStock($item->sku->product);
            }
        });
    }

    private function buildInternalNote(Request $request, ?ShipmentZone $shipmentZone): string
    {
        $segments = [
            'sale type: Online',
            'payment method: '.($request->input('payment_method') === 'online' ? 'Online payment' : 'Cash on delivery'),
            'shipping address: '.trim((string) $request->shipping_address),
            'phone: '.trim((string) $request->phone),
        ];

        if ($request->filled('shipment_zone_id')) {
            $segments[] = 'shipment zone id: '.$request->shipment_zone_id;
        }

        if ($shipmentZone !== null) {
            $segments[] = 'shipment zone: '.$shipmentZone->name;
        }

        return implode(' | ', $segments);
    }
}

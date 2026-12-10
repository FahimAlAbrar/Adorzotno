<?php

namespace App\Services;

use App\Exceptions\PaymentGatewayException;
use App\Models\CustomerLedger;
use App\Models\OnlinePaymentTransaction;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SslCommerzPaymentService
{
    public function isConfigured(): bool
    {
        return filled(config('services.sslcommerz.store_id'))
            && filled(config('services.sslcommerz.store_password'));
    }

    public function initiate(SalesOrder $order, User $user, Request $request): string
    {
        if (! $this->isConfigured()) {
            throw new PaymentGatewayException('Online payments are not configured.');
        }

        $sandbox = (bool) config('services.sslcommerz.sandbox');
        $baseUrl = $sandbox
            ? 'https://sandbox.sslcommerz.com'
            : 'https://securepay.sslcommerz.com';
        $transactionId = 'ORD'.$order->id.'-'.Str::upper(Str::random(16));
        $transaction = OnlinePaymentTransaction::query()->create([
            'sales_order_id' => $order->id,
            'provider' => 'sslcommerz',
            'tran_id' => $transactionId,
            'amount' => $order->grand_total,
            'currency' => 'BDT',
            'status' => 'pending',
        ]);

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(20)
                ->post($baseUrl.'/gwprocess/v4/api.php', [
                    'store_id' => config('services.sslcommerz.store_id'),
                    'store_passwd' => config('services.sslcommerz.store_password'),
                    'total_amount' => number_format((float) $order->grand_total, 2, '.', ''),
                    'currency' => 'BDT',
                    'tran_id' => $transactionId,
                    'success_url' => route('payments.sslcommerz.success'),
                    'fail_url' => route('payments.sslcommerz.fail'),
                    'cancel_url' => route('payments.sslcommerz.cancel'),
                    'ipn_url' => route('payments.sslcommerz.ipn'),
                    'cus_name' => $request->input('customer_name') ?: $user->name,
                    'cus_email' => $request->input('email') ?: $user->email,
                    'cus_add1' => $request->input('shipping_address'),
                    'cus_city' => 'Dhaka',
                    'cus_country' => 'Bangladesh',
                    'cus_phone' => $request->input('phone'),
                    'shipping_method' => 'NO',
                    'product_name' => 'Pharmacy order '.$order->order_no,
                    'product_category' => 'Healthcare',
                    'product_profile' => 'general',
                ]);
        } catch (ConnectionException $exception) {
            throw new PaymentGatewayException('Could not connect to the online payment provider.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new PaymentGatewayException('The online payment provider rejected the payment request.');
        }

        $gatewayResponse = $response->json();
        $paymentUrl = $gatewayResponse['GatewayPageURL'] ?? null;
        $paymentHost = is_string($paymentUrl) ? parse_url($paymentUrl, PHP_URL_HOST) : null;

        if (
            ($gatewayResponse['status'] ?? null) !== 'SUCCESS'
            || ! is_string($paymentUrl)
            || parse_url($paymentUrl, PHP_URL_SCHEME) !== 'https'
            || ! in_array($paymentHost, ['sandbox.sslcommerz.com', 'securepay.sslcommerz.com'], true)
        ) {
            throw new PaymentGatewayException('The online payment provider did not return a valid checkout link.');
        }

        return $paymentUrl;
    }

    public function completeFromCallback(Request $request): OnlinePaymentTransaction
    {
        $transactionId = (string) $request->input('tran_id');
        $transaction = OnlinePaymentTransaction::query()
            ->where('tran_id', $transactionId)
            ->first();

        if ($transaction === null) {
            throw new PaymentGatewayException('Payment transaction was not found.');
        }

        if ($transaction->status === 'paid') {
            return $transaction->load('salesOrder');
        }

        $validationId = (string) $request->input('val_id');

        if ($validationId === '') {
            throw new PaymentGatewayException('The payment provider did not return a validation ID.');
        }

        $sandbox = (bool) config('services.sslcommerz.sandbox');
        $baseUrl = $sandbox
            ? 'https://sandbox.sslcommerz.com'
            : 'https://securepay.sslcommerz.com';

        try {
            $response = Http::acceptJson()
                ->timeout(20)
                ->get($baseUrl.'/validator/api/validationserverAPI.php', [
                    'val_id' => $validationId,
                    'store_id' => config('services.sslcommerz.store_id'),
                    'store_passwd' => config('services.sslcommerz.store_password'),
                    'format' => 'json',
                ]);
        } catch (ConnectionException $exception) {
            throw new PaymentGatewayException('Could not verify the payment with the provider.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new PaymentGatewayException('The payment provider could not verify the transaction.');
        }

        $validated = $response->json();
        $validatedAmount = $validated['amount'] ?? $validated['currency_amount'] ?? null;

        if (
            ! in_array($validated['status'] ?? null, ['VALID', 'VALIDATED'], true)
            || (string) ($validated['tran_id'] ?? '') !== $transaction->tran_id
            || (string) ($validated['currency'] ?? '') !== $transaction->currency
            || ! is_numeric($validatedAmount)
            || abs((float) $validatedAmount - (float) $transaction->amount) > 0.009
        ) {
            throw new PaymentGatewayException('The verified payment details do not match the order.');
        }

        return DB::transaction(function () use ($transaction, $validated, $validationId) {
            $lockedTransaction = OnlinePaymentTransaction::query()
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTransaction->status === 'paid') {
                return $lockedTransaction->load('salesOrder');
            }

            $order = SalesOrder::query()
                ->whereKey($lockedTransaction->sales_order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->payment_status === 'paid') {
                throw new PaymentGatewayException('This order has already been paid.');
            }

            $method = $this->resolvePaymentMethod((string) ($validated['card_type'] ?? ''));
            $payment = Payment::query()->create([
                'sales_order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'branch_id' => $order->branch_id,
                'payment_direction' => 'in',
                'payment_purpose' => 'sale',
                'payment_method' => $method,
                'amount' => $lockedTransaction->amount,
                'payment_date' => now(),
                'reference_no' => $validated['bank_tran_id'] ?? $lockedTransaction->tran_id,
                'note' => 'Online payment verified via SSLCommerz.',
                'received_by' => null,
            ]);

            CustomerLedger::syncCollectionEntry($payment);

            $order->update([
                'paid_total' => $lockedTransaction->amount,
                'due_total' => 0,
                'payment_status' => 'paid',
            ]);

            $lockedTransaction->update([
                'val_id' => $validationId,
                'status' => 'paid',
                'gateway_payment_id' => $validated['bank_tran_id'] ?? null,
                'gateway_response' => [
                    'card_type' => $validated['card_type'] ?? null,
                    'bank_tran_id' => $validated['bank_tran_id'] ?? null,
                ],
                'paid_at' => now(),
            ]);

            return $lockedTransaction->load('salesOrder');
        });
    }

    public function recordUnsuccessfulAttempt(Request $request, string $status): ?OnlinePaymentTransaction
    {
        $transaction = OnlinePaymentTransaction::query()
            ->where('tran_id', (string) $request->input('tran_id'))
            ->first();

        if ($transaction === null) {
            return null;
        }

        if ($transaction->status === 'pending') {
            $transaction->update(['status' => $status]);
        }

        return $transaction->load('salesOrder');
    }

    private function resolvePaymentMethod(string $cardType): string
    {
        $normalized = strtolower($cardType);

        if (str_contains($normalized, 'bkash') || str_contains($normalized, 'nagad') || str_contains($normalized, 'rocket')) {
            return 'mobile_banking';
        }

        if (str_contains($normalized, 'bank')) {
            return 'bank';
        }

        if (str_contains($normalized, 'visa') || str_contains($normalized, 'master') || str_contains($normalized, 'card')) {
            return 'card';
        }

        return 'other';
    }
}

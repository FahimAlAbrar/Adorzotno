"use client";

import Image from "next/image";
import Link from "next/link";
import { useEffect, useState } from "react";
import { toast } from "sonner";
import {
  CheckCircle2,
  ChevronRight,
  Download,
  Home,
  Package,
  ShoppingBag,
} from "lucide-react";
import {
  getStoredCheckoutOrder,
  storeCheckoutOrder,
} from "@/lib/checkoutOrderStorage";
import { getImageUrl } from "@/lib/imageHelpers";
import { openReceipt } from "@/lib/receipt";
import { useCart } from "@/lib/useCart";
import {
  useConfirmPaidOrderMutation,
  useLazyGetOrderInvoiceQuery,
} from "@/redux/features/order/orderApi";

const toNumber = (value) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
};

export default function CheckoutConfirmationPage({ orderNumber, paymentStatus }) {
  const [orderSummary, setOrderSummary] = useState(null);
  const [order, setOrder] = useState(null);
  const [isLoadingOrder, setIsLoadingOrder] = useState(true);
  const [confirmPaidOrder, { isLoading: isPlacingOrder }] =
    useConfirmPaidOrderMutation();
  const [fetchInvoice, { isFetching: isBuildingReceipt }] =
    useLazyGetOrderInvoiceQuery();
  const { clearCart } = useCart();
  const orderItems = order?.items || [];
  const canDownloadReceipt =
    paymentStatus === "success" || order?.payment_status === "paid";
  const isReadyToPlaceOrder =
    paymentStatus === "success" && order?.status === "pending";
  const paymentFailed =
    paymentStatus === "failed" || paymentStatus === "cancelled";
  const statusHeading = paymentFailed
    ? paymentStatus === "cancelled"
      ? "Payment Cancelled"
      : "Payment Failed"
    : isReadyToPlaceOrder
      ? "Payment Successful"
      : "Order Confirmed";
  const orderHeading = paymentFailed
    ? "Your order is awaiting payment"
    : isReadyToPlaceOrder
      ? "Your payment is verified. Place your order to complete checkout."
      : "Thank you for your order";
  const statusDescription = paymentFailed
    ? "No payment was recorded. Please contact support to arrange payment."
    : isReadyToPlaceOrder
      ? "Your payment was verified by SSLCommerz. Click Place Order to confirm your purchase."
      : paymentStatus === "success"
        ? "Your order has been placed and is being processed."
        : "Your order has been placed successfully and is now waiting for confirmation.";

  useEffect(() => {
    const storedOrder = getStoredCheckoutOrder();

    if (storedOrder && (!orderNumber || storedOrder.order_number === orderNumber)) {
      setOrderSummary(storedOrder);
      setOrder(storedOrder.order || null);
    } else {
      setOrderSummary(null);
      setOrder(null);
    }
    setIsLoadingOrder(false);
  }, [orderNumber]);

  const handlePlaceOrder = async () => {
    if (!order?.id) {
      toast.error("We could not find this order. Please contact support.");
      return;
    }

    try {
      const response = await confirmPaidOrder(order.id).unwrap();
      const confirmedOrder = response?.data?.order;

      if (!confirmedOrder) {
        toast.error("The order could not be confirmed. Please contact support.");
        return;
      }

      const updatedSummary = {
        ...orderSummary,
        order: confirmedOrder,
      };
      storeCheckoutOrder(updatedSummary);
      setOrderSummary(updatedSummary);
      setOrder(confirmedOrder);
      clearCart();
      toast.success("Your order has been confirmed.");
    } catch (error) {
      toast.error(
        error?.data?.message || "Unable to confirm the order right now.",
      );
    }
  };

  const handleDownloadReceipt = async () => {
    if (!order?.id) {
      toast.error("We could not find this order's receipt.");
      return;
    }

    try {
      const invoiceData = await fetchInvoice(order.id).unwrap();

      if (!invoiceData?.invoice) {
        toast.error("The receipt is not available yet. Please try again shortly.");
        return;
      }

      const openedInWindow = openReceipt(invoiceData);
      if (!openedInWindow) {
        toast.message("Popup blocked — the receipt was downloaded as a file instead.");
      }
    } catch (error) {
      toast.error(
        error?.data?.message || "Unable to generate the receipt right now.",
      );
    }
  };

  if (isLoadingOrder) {
    return (
      <div className="px-3 py-6 sm:px-4 sm:py-10">
        <div className="mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm">
          <p className="text-sm text-slate-500">Loading your order...</p>
        </div>
      </div>
    );
  }

  if (!orderSummary || !order) {
    return (
      <div className="px-3 py-6 sm:px-4 sm:py-10">
        <div className="mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm">
          <h1 className="text-xl font-bold text-slate-800 sm:text-2xl">
            Order confirmation not found
          </h1>
          <p className="mt-3 text-sm text-slate-500 sm:text-base">
            We could not find the latest order summary. You can continue shopping from the home page.
          </p>
          <Link
            href="/"
            className="mt-6 inline-flex items-center justify-center rounded-xl bg-primary px-5 py-3 text-sm font-semibold text-white transition hover:bg-secondary"
          >
            Back to Home
          </Link>
        </div>
      </div>
    );
  }

  return (
    <div className="px-3 py-5 sm:px-4 sm:py-8">
      <div className="mb-5 flex items-center gap-1.5 text-xs text-gray-600 sm:mb-8 sm:gap-2 sm:text-sm">
        <Link href="/" className="hover:text-primary">
          <Home size={14} className="sm:h-4 sm:w-4" />
        </Link>
        <ChevronRight size={14} className="sm:h-4 sm:w-4" />
        <span className="font-semibold text-gray-800">Order Confirmation</span>
      </div>

      <div className="mx-auto max-w-6xl space-y-5 sm:space-y-6">
        <div className={`rounded-2xl border p-5 shadow-sm sm:p-7 ${
          paymentFailed
            ? "border-amber-200 bg-amber-50"
            : "border-emerald-100 bg-gradient-to-r from-emerald-50 via-white to-emerald-50"
        }`}>
          <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex items-start gap-3">
              <span className={`flex h-11 w-11 items-center justify-center rounded-full sm:h-14 sm:w-14 ${
                paymentFailed
                  ? "bg-amber-100 text-amber-700"
                  : "bg-emerald-100 text-emerald-600"
              }`}>
                <CheckCircle2 className="h-6 w-6 sm:h-7 sm:w-7" />
              </span>
              <div>
                <p className={`text-xs font-semibold uppercase tracking-[0.16em] ${
                  paymentFailed
                    ? "text-amber-700"
                    : "text-emerald-600"
                }`}>
                  {statusHeading}
                </p>
                <h1 className="mt-1 text-xl font-bold text-slate-800 sm:text-3xl">
                  {orderHeading}
                </h1>
                <p className="mt-2 text-sm text-slate-600 sm:text-base">
                  {statusDescription}
                </p>
              </div>
            </div>
            <div className="rounded-xl bg-white px-4 py-3 shadow-sm">
              <p className="text-xs uppercase tracking-[0.14em] text-slate-400">
                Order Number
              </p>
              <p className="mt-1 text-sm font-bold text-slate-800 sm:text-base">
                {orderSummary.order_number}
              </p>
            </div>
          </div>
        </div>

        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_360px] lg:gap-6">
          <div className="space-y-4 sm:space-y-6">
            <div className="rounded-2xl border bg-white p-4 shadow-sm sm:p-6">
              <div className="mb-4 flex items-center gap-2">
                <Package className="h-5 w-5 text-primary" />
                <h2 className="text-lg font-bold text-slate-800 sm:text-xl">Order Items</h2>
              </div>

              <div className="space-y-4">
                {orderItems.map((item) => {
                  const product = item?.sku?.product;
                  const imageSrc = getImageUrl(product?.thumbnail_image || "");
                  const productHref = product?.slug ? `/product/${product.slug}` : "#";

                  return (
                    <div
                      key={item.id}
                      className="flex gap-3 border-b border-slate-100 pb-4 last:border-b-0"
                    >
                      <Link href={productHref} className="shrink-0">
                        <Image
                          src={imageSrc}
                          alt={product?.name || "Ordered product"}
                          width={72}
                          height={72}
                          className="h-16 w-16 rounded-lg object-cover sm:h-[72px] sm:w-[72px]"
                          unoptimized
                        />
                      </Link>
                      <div className="min-w-0 flex-1">
                        <Link href={productHref} className="block">
                          <p className="line-clamp-2 text-sm font-semibold text-slate-800 transition hover:text-primary sm:text-base">
                            {product?.name || "Product"}
                          </p>
                        </Link>
                        <p className="mt-1 text-xs text-slate-500 sm:text-sm">
                          SKU: {item?.sku?.sku_code || "N/A"}
                        </p>
                        <p className="mt-1 text-xs text-slate-500 sm:text-sm">
                          Quantity: {item.quantity}
                        </p>
                      </div>
                      <div className="text-right">
                        <p className="text-sm font-bold text-slate-800 sm:text-base">
                          Tk {toNumber(item.line_total).toFixed(2)}
                        </p>
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          </div>

          <div className="space-y-4 sm:space-y-6">
            <div className="rounded-2xl border bg-white p-4 shadow-sm sm:p-6 lg:sticky lg:top-24">
              <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-primary sm:text-xs">
                Order Summary
              </p>
              <h2 className="mt-1.5 text-lg font-bold text-slate-800 sm:text-2xl">
                Purchase Details
              </h2>

              <div className="mt-5 space-y-3 sm:space-y-4">
                <div className="flex items-center justify-between text-xs text-slate-600 sm:text-sm">
                  <span>Status</span>
                  <span className="font-semibold capitalize text-slate-800">
                    {order.status}
                  </span>
                </div>
                <div className="flex items-center justify-between text-xs text-slate-600 sm:text-sm">
                  <span>Payment Status</span>
                  <span className="font-semibold capitalize text-slate-800">
                    {paymentStatus === "success" ? "paid" : order.payment_status}
                  </span>
                </div>
                <div className="flex items-center justify-between text-xs text-slate-600 sm:text-sm">
                  <span>Subtotal</span>
                  <span className="font-semibold text-slate-800">
                    Tk {toNumber(orderSummary.sub_total).toFixed(2)}
                  </span>
                </div>
                <div className="flex items-center justify-between text-xs text-slate-600 sm:text-sm">
                  <span>Delivery Charge</span>
                  <span className="font-semibold text-slate-800">
                    Tk {toNumber(orderSummary.shipping_fee).toFixed(2)}
                  </span>
                </div>
                <div className="rounded-xl bg-slate-50 px-3 py-3 sm:px-4 sm:py-4">
                  <div className="flex items-center justify-between">
                    <span className="text-sm font-semibold text-slate-700 sm:text-base">
                      Total Amount
                    </span>
                    <span className="text-xl font-bold text-primary sm:text-2xl">
                      Tk {toNumber(orderSummary.total_amount).toFixed(2)}
                    </span>
                  </div>
                </div>
              </div>

              <div className="mt-6 grid gap-3">
                {isReadyToPlaceOrder && (
                  <button
                    type="button"
                    onClick={handlePlaceOrder}
                    disabled={isPlacingOrder}
                    className="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-5 py-3 text-sm font-semibold text-white transition hover:bg-secondary disabled:cursor-not-allowed disabled:opacity-70"
                  >
                    <ShoppingBag className="h-4 w-4" />
                    {isPlacingOrder ? "Placing Order..." : "Place Order"}
                  </button>
                )}
                {canDownloadReceipt && (
                  <button
                    type="button"
                    onClick={handleDownloadReceipt}
                    disabled={isBuildingReceipt}
                    className="inline-flex items-center justify-center gap-2 rounded-xl border border-primary px-5 py-3 text-sm font-semibold text-primary transition hover:bg-primary hover:text-white disabled:cursor-not-allowed disabled:opacity-70"
                  >
                    <Download className="h-4 w-4" />
                    {isBuildingReceipt ? "Preparing Receipt..." : "Download Receipt"}
                  </button>
                )}
                <Link
                  href="/profile?tab=orders"
                  className="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-5 py-3 text-sm font-semibold text-white transition hover:bg-secondary"
                >
                  <ShoppingBag className="h-4 w-4" />
                  View My Orders
                </Link>
                <Link
                  href="/"
                  className="inline-flex items-center justify-center rounded-xl border border-slate-200 px-5 py-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
                >
                  Continue Shopping
                </Link>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

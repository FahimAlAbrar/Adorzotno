<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PaymentGatewayException;
use App\Models\OnlinePaymentTransaction;
use App\Services\SslCommerzPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentController extends BaseApiController
{
    public function handleSuccess(Request $request, SslCommerzPaymentService $paymentService): RedirectResponse
    {
        try {
            $transaction = $paymentService->completeFromCallback($request);

            return $this->checkoutRedirect($transaction, 'success');
        } catch (PaymentGatewayException $exception) {
            Log::warning('SSLCommerz success callback could not be verified.', [
                'tran_id' => $request->input('tran_id'),
                'reason' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Unexpected error while processing SSLCommerz success callback.', [
                'tran_id' => $request->input('tran_id'),
                'exception' => $exception,
            ]);
        }

        return $this->checkoutRedirect(
            OnlinePaymentTransaction::query()->where('tran_id', $request->input('tran_id'))->first(),
            'failed'
        );
    }

    public function fail(Request $request, SslCommerzPaymentService $paymentService): RedirectResponse
    {
        $transaction = $paymentService->recordUnsuccessfulAttempt($request, 'failed');

        return $this->checkoutRedirect(
            $transaction,
            $transaction?->status === 'paid' ? 'success' : 'failed'
        );
    }

    public function cancel(Request $request, SslCommerzPaymentService $paymentService): RedirectResponse
    {
        $transaction = $paymentService->recordUnsuccessfulAttempt($request, 'cancelled');

        return $this->checkoutRedirect(
            $transaction,
            $transaction?->status === 'paid' ? 'success' : 'cancelled'
        );
    }

    public function ipn(Request $request, SslCommerzPaymentService $paymentService): JsonResponse
    {
        try {
            $paymentService->completeFromCallback($request);

            return response()->json(['status' => 'accepted']);
        } catch (PaymentGatewayException $exception) {
            Log::warning('SSLCommerz IPN could not be verified.', [
                'tran_id' => $request->input('tran_id'),
                'reason' => $exception->getMessage(),
            ]);

            return response()->json(['status' => 'rejected'], 422);
        } catch (Throwable $exception) {
            Log::error('Unexpected error while processing SSLCommerz IPN.', [
                'tran_id' => $request->input('tran_id'),
                'exception' => $exception,
            ]);

            return response()->json(['status' => 'error'], 500);
        }
    }

    private function checkoutRedirect(?OnlinePaymentTransaction $transaction, string $paymentStatus): RedirectResponse
    {
        $query = array_filter([
            'order' => $transaction?->salesOrder?->order_no,
            'payment' => $paymentStatus,
        ]);
        $url = rtrim((string) config('services.sslcommerz.storefront_url'), '/')
            .'/checkout?'.http_build_query($query);

        return redirect()->away($url);
    }
}

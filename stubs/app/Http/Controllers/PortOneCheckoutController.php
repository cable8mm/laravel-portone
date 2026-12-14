<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Cable8mm\LaravelPortone\Exceptions\AmountMismatchException;
use Cable8mm\LaravelPortone\Exceptions\BillingKeyNotFoundException;
use Cable8mm\LaravelPortone\Exceptions\BillingKeyNotIssuedException;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\DuplicatePaymentException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotFoundException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotPaidException;
use Cable8mm\PortonePhp\Browser\BillingKeyRedirectResult;
use Cable8mm\PortonePhp\Browser\BrowserBillingKeyRequest;
use Cable8mm\PortonePhp\Browser\BrowserPaymentRequest;
use Cable8mm\PortonePhp\Browser\RedirectResult;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PortOneCheckoutController
{
    /** The name shown for a card registration; replace it with your own. */
    private const BILLING_KEY_ISSUE_NAME = 'Card registration';

    /** The currency of browser payments (Korean won). */
    private const CURRENCY = 'KRW';

    public function show(Request $request): View
    {
        $product = $this->product($request);
        $storeId = config('portone.store_id');
        $channelKey = config('portone.channel_key');
        $missingConfiguration = blank($storeId) || blank($channelKey);

        return view('portone.checkout', [
            'product' => $product,
            'storeId' => $storeId,
            'channelKey' => $channelKey,
            'prepareUrl' => route('portone.checkout.prepare'),
            'payMethods' => $this->payMethods(),
            'missingConfiguration' => $missingConfiguration,
            'state' => $missingConfiguration ? 'error' : 'initial',
            'statusText' => $missingConfiguration ? 'Error' : 'Idle',
        ]);
    }

    public function prepare(Request $request): JsonResponse
    {
        $method = $this->paymentMethod($request);

        if ($method === null) {
            return response()->json(['error' => 'Unknown payment method.'], 422);
        }

        [$payMethod, $easyPay] = $method;
        $product = $this->product($request);
        $payment = auth()->user()->preparePayment($product->price, $product->name);
        $checkout = $payment->checkoutParameters();

        $browser = new BrowserPaymentRequest(
            storeId: (string) config('portone.store_id'),
            channelKey: (string) config('portone.channel_key'),
            paymentId: $checkout['paymentId'],
            orderName: $checkout['orderName'],
            totalAmount: $checkout['totalAmount'],
            redirectUrl: route('portone.checkout.completed', ['paymentId' => $payment->payment_id]),
            customerId: $checkout['customerId'],
            payMethod: $payMethod,
            currency: self::CURRENCY,
            forceRedirect: true,
            easyPay: $easyPay,
            customerName: auth()->user()->name,
        );

        return response()->json($browser->toArray());
    }

    public function complete(Request $request): JsonResponse
    {
        try {
            $payment = auth()->user()->completePayment((string) $request->input('paymentId'));
        } catch (PaymentNotFoundException|PaymentNotPaidException|AmountMismatchException|DuplicatePaymentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        } catch (ConfigurationException|PortOneException $exception) {
            return response()->json(['error' => $exception->getMessage()], 500);
        }

        if ($payment->status !== 'PAID') {
            return response()->json(['status' => $payment->status]);
        }

        return response()->json([
            'status' => $payment->status,
            'redirectUrl' => route('portone.checkout.completed', ['paymentId' => $payment->payment_id]),
        ]);
    }

    public function completed(Request $request, string $paymentId): View
    {
        // The path Payment ID identifies the record; the query carries the redirect result.
        $redirect = RedirectResult::fromQuery(['paymentId' => $paymentId] + $request->query());

        if ($redirect->isFailure()) {
            $payment = auth()->user()->findPayment($redirect->paymentId);
            abort_unless($payment, 404);

            return view('portone.completed', ['payment' => $payment, 'failed' => true]);
        }

        $payment = auth()->user()->findPayment($paymentId);
        abort_unless($payment, 404);

        if (in_array($payment->status, ['PENDING', 'EXPIRED'], true)) {
            try {
                $payment = auth()->user()->completePayment($paymentId);
            } catch (PaymentNotFoundException|PaymentNotPaidException|AmountMismatchException|DuplicatePaymentException|ConfigurationException|PortOneException $exception) {
                return view('portone.completed', ['payment' => $payment->fresh() ?? $payment, 'failed' => true]);
            }
        }

        // Only a payment that has been paid has an order to show; a later refund keeps the page.
        abort_unless(in_array($payment->status, ['PAID', 'PARTIALLY_CANCELLED', 'CANCELLED'], true), 404);

        return view('portone.completed', ['payment' => $payment, 'failed' => false]);
    }

    public function billingKey(): View
    {
        $storeId = config('portone.store_id');
        $channelKey = config('portone.billing_channel_key');
        $missingConfiguration = blank($storeId) || blank($channelKey);

        return view('portone.billing-key', [
            'storeId' => $storeId,
            'channelKey' => $channelKey,
            'prepareUrl' => route('portone.billing-key.prepare'),
            'payMethods' => $this->payMethods(),
            'missingConfiguration' => $missingConfiguration,
            'state' => $missingConfiguration ? 'error' : 'initial',
            'statusText' => $missingConfiguration ? 'Error' : 'Idle',
        ]);
    }

    public function prepareBillingKey(Request $request): JsonResponse
    {
        $method = $this->paymentMethod($request);

        if ($method === null) {
            return response()->json(['error' => 'Unknown payment method.'], 422);
        }

        [$payMethod, $easyPay] = $method;
        $billingKey = auth()->user()->prepareBillingKey(self::BILLING_KEY_ISSUE_NAME);
        $issue = $billingKey->issueParameters();

        $browser = new BrowserBillingKeyRequest(
            storeId: (string) config('portone.store_id'),
            channelKey: (string) config('portone.billing_channel_key'),
            billingKeyMethod: $payMethod,
            issueId: $issue['issueId'],
            issueName: $issue['issueName'],
            redirectUrl: route('portone.billing-key.completed', ['issueId' => $billingKey->issue_id]),
            customerId: $issue['customerId'],
            forceRedirect: true,
            easyPay: $easyPay,
        );

        return response()->json($browser->toArray());
    }

    public function billingKeyCompleted(Request $request, string $issueId): View
    {
        try {
            $redirect = BillingKeyRedirectResult::fromQuery($request->query());
        } catch (\InvalidArgumentException) {
            // A return without a billing key or an error code is not a successful issuance.
            return $this->billingKeyResult($issueId, issued: false);
        }

        // A failure query also carries a billing key that was never issued; leave every record as it is.
        if ($redirect->isFailure() || $redirect->billingKey === null) {
            return $this->billingKeyResult($issueId, issued: false);
        }

        try {
            auth()->user()->completeBillingKey($issueId, $redirect->billingKey);
        } catch (BillingKeyNotFoundException|BillingKeyNotIssuedException|ConfigurationException|PortOneException) {
            return $this->billingKeyResult($issueId, issued: false);
        }

        return $this->billingKeyResult($issueId, issued: true);
    }

    /**
     * The billing-key page after the redirect return; it never shows the billing key itself.
     */
    private function billingKeyResult(string $issueId, bool $issued): View
    {
        return view('portone.billing-key', [
            'storeId' => null,
            'channelKey' => null,
            'prepareUrl' => route('portone.billing-key.prepare'),
            'payMethods' => $this->payMethods(),
            'missingConfiguration' => false,
            'state' => $issued ? 'issued' : 'failed',
            'statusText' => $issued ? 'Issued' : 'Failed',
            'issueId' => $issueId,
        ]);
    }

    /**
     * The payment methods the pages offer (portone.pay_methods).
     *
     * @return list<string>
     */
    private function payMethods(): array
    {
        return array_values((array) config('portone.pay_methods'));
    }

    /**
     * The browser SDK method and easy-payment values of the pay_methods entry the request names,
     * or null when the request names no configured entry.
     *
     * @return array{string, array<string, mixed>|null}|null
     */
    private function paymentMethod(Request $request): ?array
    {
        $entry = $request->input('payMethod');

        if (! is_string($entry) || ! in_array($entry, $this->payMethods(), true)) {
            return null;
        }

        [$method, $provider] = explode(':', $entry, 2) + [1 => null];

        if ($method !== 'EASY_PAY') {
            return [$method, null];
        }

        $easyPay = array_filter([
            'easyPayProvider' => $provider,
            'availablePayMethods' => array_values((array) config('portone.easy_pay_available_pay_methods')),
        ]);

        return [$method, $easyPay === [] ? null : $easyPay];
    }

    /**
     * The product being paid for; the amount and order name always come from here, never from the request.
     */
    private function product(Request $request): object
    {
        // Replace this sample product with your product from the database,
        // e.g. return Product::findOrFail($request->input('product'));
        return (object) ['id' => 1, 'name' => 'Order A', 'price' => 10000];
    }
}

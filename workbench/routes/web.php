<?php

declare(strict_types=1);

use Cable8mm\LaravelPortone\Exceptions\BillingKeyNotIssuedException;
use Cable8mm\PortonePhp\Browser\BillingKeyRedirectResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Workbench\App\Http\Controllers\CustomerController;
use Workbench\App\Http\Controllers\PaymentController;
use Workbench\App\Http\Controllers\ProductController;
use Workbench\App\Http\Controllers\WebhookLogController;
use Workbench\App\Http\Middleware\MapBrowserSdkImport;
use Workbench\App\Http\Middleware\TrustLoopbackProxies;

// The checkout stubs are published into the application by
// `vendor:publish --tag=portone-stubs`; include them once they exist.
$controller = app_path('Http/Controllers/PortOneCheckoutController.php');
$routes = base_path('routes/portone.php');

// Trust loopback forwarding headers (cloudflared, LAN relays) so generated URLs
// follow the proxy scheme. Direct local requests stay untouched.
Route::middleware(TrustLoopbackProxies::class)->group(function () use ($controller, $routes): void {
    if (is_file($controller) && is_file($routes)) {
        require_once $controller;

        Route::middleware(MapBrowserSdkImport::class)->group($routes);
    } elseif (! app()->runningUnitTests()) {
        // Otherwise the sample shop uses its copy of the stubs, edited only at the product lookup.
        // PHPUnit runs (live tests included) never see it, so they always exercise the published stubs.
        Route::group([], __DIR__.'/portone.php');
    }

    // Developer guide of `composer serve`; signing in is a link, never automatic.
    Route::get('/', function () use ($controller, $routes) {
        $settings = ['api_secret', 'webhook_secret', 'base_url', 'webhook_path', 'store_id', 'channel_key'];

        return view('workbench::index', [
            'configured' => collect($settings)->mapWithKeys(fn (string $key) => [
                'PORTONE_'.strtoupper($key) => filled(config('portone.'.$key)),
            ])->all(),
            'webhookPath' => Route::has('portone.webhook') ? route('portone.webhook', absolute: false) : null,
            'checkoutStubs' => match (true) {
                is_file($controller) && is_file($routes) => 'published',
                Route::has('portone.checkout') => 'sample',
                default => null,
            },
            'pendingExpireAfter' => config('portone.pending_expire_after'),
            'signInUrl' => Route::has('workbench.login') ? route('workbench.login', ['userId' => 'test@example.com']) : null,
        ]);
    })->name('workbench.guide');

    // Guests reaching an `auth` route are sent back to the guide.
    Route::redirect('/login', '/')->name('login');

    // The sample shop: plain Application code on top of the Billable methods.
    Route::middleware('auth')->prefix('shop')->name('shop.')->group(function (): void {
        Route::get('/', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::get('/payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::post('/payments/expire', [PaymentController::class, 'expire'])->name('payments.expire');
        Route::get('/payments/{paymentId}', [PaymentController::class, 'show'])->name('payments.show');
        Route::post('/payments/{paymentId}/complete', [PaymentController::class, 'complete'])->name('payments.complete');
        Route::post('/payments/{paymentId}/refund', [PaymentController::class, 'refund'])->name('payments.refund');
        Route::get('/customer', [CustomerController::class, 'show'])->name('customer.show');
        Route::post('/customer', [CustomerController::class, 'store'])->name('customer.store');
        Route::get('/webhooks', [WebhookLogController::class, 'index'])->name('webhooks.index');
    });

    // Lets a live test have the human pay any Package-prepared payment of the signed-in user.
    Route::middleware('auth')->get('/workbench/pay/{paymentId}', function (string $paymentId) {
        $payment = auth()->user()->findPayment($paymentId) ?? abort(404);

        return view('workbench::pay', [
            'storeId' => config('portone.store_id'),
            'channelKey' => config('portone.channel_key'),
            'checkout' => $payment->checkoutParameters(),
            'sdkUrl' => MapBrowserSdkImport::SDK_URL,
        ]);
    })->name('workbench.pay');

    // Lets a live test have the human register a card for a Package-prepared billing key of the signed-in user.
    Route::middleware('auth')->get('/workbench/billing-key/{issueId}', function (string $issueId) {
        $record = auth()->user()->billingKeys()->where('issue_id', $issueId)->first() ?? abort(404);

        return view('workbench::billing-key', [
            'storeId' => config('portone.store_id'),
            'channelKey' => config('portone.billing_channel_key'),
            'issuance' => $record->issueParameters(),
            'redirectUrl' => route('workbench.billing-key.completed', ['issueId' => $issueId]),
            'sdkUrl' => MapBrowserSdkImport::SDK_URL,
        ]);
    })->name('workbench.billing-key');

    // The redirectUrl of that page: completes the issuance through the Package (EL-073).
    Route::middleware('auth')->get('/workbench/billing-key/{issueId}/completed', function (Request $request, string $issueId) {
        $user = auth()->user();
        $user->billingKeys()->where('issue_id', $issueId)->exists() || abort(404);
        $redirect = BillingKeyRedirectResult::fromQuery($request->query());
        $result = 'failed';
        $error = null;

        // A failure redirect also carries a never-issued billingKey (T-045), so decide by the failure first.
        if ($redirect->isFailure() || $redirect->billingKey === null) {
            $error = $redirect->code;
        } else {
            try {
                $result = $user->completeBillingKey($issueId, $redirect->billingKey)->status === 'ISSUED' ? 'issued' : 'failed';
            } catch (BillingKeyNotIssuedException $exception) {
                $error = $exception->getMessage();
            }
        }

        return view('workbench::billing-key-completed', [
            'issueId' => $issueId,
            'result' => $result,
            'status' => $user->billingKeys()->where('issue_id', $issueId)->value('status'),
            'error' => $error,
        ]);
    })->name('workbench.billing-key.completed');

    // Lets a live test have the human register a card for a Package pre-registered subscription (EL-103, EL-104).
    // registrationSecret reaches the browser in the page body, never in a URL (T-059).
    Route::middleware('auth')->get('/workbench/subscription/{subscription}', function (int $subscription) {
        $record = auth()->user()->subscriptions()->whereKey($subscription)->first() ?? abort(404);

        return view('workbench::subscription-registration', [
            'registration' => $record->registrationParameters(),
            'issueName' => 'Workbench subscription '.$record->id,
            'redirectUrl' => route('workbench.subscription.completed', ['subscription' => $record->id]),
            'sdkUrl' => MapBrowserSdkImport::SDK_URL,
        ]);
    })->name('workbench.subscription');

    // The redirectUrl of that page for redirect windows; the record itself is completed by webhooks (FLOW-009).
    Route::middleware('auth')->get('/workbench/subscription/{subscription}/completed', function (Request $request, int $subscription) {
        auth()->user()->subscriptions()->whereKey($subscription)->exists() || abort(404);

        return response('<main data-workbench-subscription data-result="'.($request->query('code') === null ? 'registered' : 'error').'"></main>');
    })->name('workbench.subscription.completed');
});

<main
    data-portone-checkout
    data-store-id="{{ $storeId }}"
    data-channel-key="{{ $channelKey }}"
    data-prepare-url="{{ $prepareUrl }}"
    data-product="{{ $product->id }}"
    data-csrf-token="{{ csrf_token() }}"
    data-state="{{ $state }}"
>
    <h1>{{ $product->name }}</h1>
    <p>{{ number_format($product->price) }} KRW</p>
    @foreach($payMethods as $payMethod)
        <button @if($loop->first) id="portone-checkout-button" @endif type="button" data-portone-pay-method="{{ $payMethod }}" @disabled($missingConfiguration)>Start payment{{ count($payMethods) > 1 ? " ({$payMethod})" : '' }}</button>
    @endforeach
    <p id="portone-checkout-status" role="status">{{ $statusText }}</p>
</main>

@vite('resources/js/portone-checkout.js')

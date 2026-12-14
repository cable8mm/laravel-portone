<main
    data-portone-billing-key
    data-store-id="{{ $storeId }}"
    data-channel-key="{{ $channelKey }}"
    data-prepare-url="{{ $prepareUrl }}"
    data-csrf-token="{{ csrf_token() }}"
    data-state="{{ $state }}"
    @isset($issueId) data-issue-id="{{ $issueId }}" @endisset
>
    <h1>Register a card</h1>
    @if(in_array($state, ['issued', 'failed'], true))
        <p id="portone-billing-key-status" role="status">{{ $statusText }}</p>
        <a href="{{ route('portone.billing-key') }}">Back</a>
    @else
        @foreach($payMethods as $payMethod)
            <button @if($loop->first) id="portone-billing-key-button" @endif type="button" data-portone-pay-method="{{ $payMethod }}" @disabled($missingConfiguration)>{{ $payMethod === 'CARD' ? 'Register card' : "Register ({$payMethod})" }}</button>
        @endforeach
        <p id="portone-billing-key-status" role="status">{{ $statusText }}</p>
    @endif
</main>

@vite('resources/js/portone-billing-key.js')

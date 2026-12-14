<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Workbench subscription registration</title>
</head>
<body>
    {{-- Registers a payment method for one Package pre-registered subscription (requestSubscriptionRegistration, T-059). --}}
    <main data-workbench-subscription data-result="pending">
        <button id="workbench-subscription-button" type="button" disabled>Register a test card ({{ $issueName }})</button>
    </main>
    <script id="workbench-subscription-config" type="application/json">{!! json_encode(compact('registration', 'issueName', 'redirectUrl'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
    <script type="module">
        import PortOne from "{{ $sdkUrl }}";

        const { registration, issueName, redirectUrl } = JSON.parse(document.querySelector("#workbench-subscription-config").textContent);
        const main = document.querySelector("[data-workbench-subscription]");
        const button = document.querySelector("#workbench-subscription-button");

        // KCP opens its window only when the SDK is called synchronously in the click handler (T-045).
        button.addEventListener("click", () => {
            button.disabled = true;

            PortOne.requestSubscriptionRegistration({
                ...registration,
                billingKeyMethod: "CARD",
                issueName,
                issueId: `workbench-${registration.subscriptionId}`,
                redirectUrl,
            }).then(
                // T-059 on PC: the promise resolves with transactionType SUBSCRIPTION_REGISTRATION; a failure adds code.
                (result) => { main.dataset.result = result && !result.code && result.transactionType === "SUBSCRIPTION_REGISTRATION" ? "registered" : "error"; },
                () => { main.dataset.result = "error"; },
            );
        });
        button.disabled = false;
    </script>
</body>
</html>

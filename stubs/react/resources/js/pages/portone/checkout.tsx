import { Head } from "@inertiajs/react";
import PortOne from "@portone/browser-sdk/v2";
import { useEffect, useState } from "react";

type CheckoutState = "initial" | "loading" | "error";

type CheckoutProps = {
  product: { id: number | string; name: string; price: number };
  storeId: string | null;
  channelKey: string | null;
  prepareUrl: string;
  payMethods: string[];
  csrfToken: string;
  missingConfiguration: boolean;
  state: CheckoutState;
  statusText: string;
};

export default function Checkout({
  product,
  prepareUrl,
  payMethods,
  csrfToken,
  missingConfiguration,
  state: initialState,
  statusText: initialStatusText,
}: CheckoutProps) {
  const [state, setState] = useState<CheckoutState>(initialState);
  const [statusText, setStatusText] = useState(initialStatusText);

  const fail = () => {
    setState("error");
    setStatusText("Error");
  };

  // A closed payment window returns nothing; back navigation must not leave Loading stuck.
  useEffect(() => {
    const onPageShow = () => {
      setState((current) => {
        if (current === "loading") {
          setStatusText("Error");
          return "error";
        }

        return current;
      });
    };

    window.addEventListener("pageshow", onPageShow);

    return () => window.removeEventListener("pageshow", onPageShow);
  }, []);

  const startPayment = async (payMethod: string) => {
    setState("loading");
    setStatusText("Loading");

    try {
      // The prepare route responds with JSON, so it is a fetch request, not an Inertia visit.
      const response = await fetch(prepareUrl, {
        method: "POST",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          "X-CSRF-TOKEN": csrfToken,
        },
        body: JSON.stringify({ product: product.id, payMethod }),
      });

      if (!response.ok) {
        throw new Error(
          `Checkout request failed with HTTP ${response.status}.`,
        );
      }

      const parameters = await response.json();
      await PortOne.requestPayment(parameters);

      // The redirect flow leaves this page; reaching here means it did not start.
      fail();
    } catch {
      fail();
    }
  };

  return (
    <>
      <Head title="Checkout" />
      <main data-portone-checkout data-state={state}>
        <h1>{product.name}</h1>
        <p>{new Intl.NumberFormat("en-US").format(product.price)} KRW</p>
        {payMethods.map((payMethod, index) => (
          <button
            key={payMethod}
            id={index === 0 ? "portone-checkout-button" : undefined}
            type="button"
            data-portone-pay-method={payMethod}
            disabled={missingConfiguration || state === "loading"}
            onClick={() => startPayment(payMethod)}
          >
            {payMethods.length > 1
              ? `Start payment (${payMethod})`
              : "Start payment"}
          </button>
        ))}
        <p id="portone-checkout-status" role="status">
          {statusText}
        </p>
      </main>
    </>
  );
}

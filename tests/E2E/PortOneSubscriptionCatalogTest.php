<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\SubscriptionCatalog;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Throwable;

/**
 * T-065: live subscription catalog (EL-101, EL-111, EL-112, FR-193, ERR-031, AC-135).
 *
 * A product and a discount are created, read, and archived, and an invoice email template is created, read, updated,
 * activated, deactivated, and deleted through the Package; a template active before the test is activated again. The decoded responses are recorded for the unit tests.
 */
class PortOneSubscriptionCatalogTest extends TestCase
{
    private const OBSERVATION = 'portone-subscription-catalog-observation.json';

    public function test_products_discounts_and_invoice_email_templates_round_trip_through_portone(): void
    {
        $catalog = $this->app->make(SubscriptionCatalog::class);
        $suffix = bin2hex(random_bytes(4));
        $productId = "t065-p-{$suffix}";
        $discountId = "t065-d-{$suffix}";
        $templateId = null;
        $observed = [];
        $activeBefore = array_values(array_filter($this->items($catalog->invoiceEmailTemplates()), static fn (array $template): bool => ($template['isActive'] ?? false) === true));

        try {
            $observed['createProduct'] = $catalog->createProduct('T-065 product', 1000, '1 MONTH', $productId);
            $observed['createOneTimeProduct'] = $catalog->createProduct('T-065 one-time', 500, null, "{$productId}-once");
            $observed['products'] = $catalog->products();
            $observed['archiveProduct'] = $catalog->archiveProduct($productId);
            $catalog->archiveProduct("{$productId}-once");

            $observed['createDiscount'] = $catalog->createDiscount('T-065 300 KRW', 'AMOUNT', 300, $discountId, new \DateTimeImmutable('+30 days'));
            $observed['discounts'] = $catalog->discounts();
            $observed['archiveDiscount'] = $catalog->archiveDiscount($discountId);
            $observed['unarchiveDiscount'] = $catalog->unarchiveDiscount($discountId);
            $catalog->archiveDiscount($discountId);

            try {
                $catalog->archiveProduct("t065-missing-{$suffix}");
                self::fail('Archiving a missing product must throw the PortOne exception.');
            } catch (PortOneException $exception) {
                $observed['archiveMissingProduct'] = ['exception' => $exception::class, 'message' => $exception->getMessage()];
            }

            $observed['createInvoiceEmailTemplate'] = $catalog->createInvoiceEmailTemplate([
                'name' => "T-065 template {$suffix}",
                'senders' => ['koKr' => ['companyName' => 'T-065 상점', 'email' => 'billing@example.com']],
                'fromEmail' => ['type' => 'PORTONE'],
                'events' => ['PAID'],
            ]);
            $templateId = $this->templateId($observed['createInvoiceEmailTemplate']);
            $observed['invoiceEmailTemplates'] = $catalog->invoiceEmailTemplates();
            $observed['updateInvoiceEmailTemplate'] = $catalog->updateInvoiceEmailTemplate($templateId, ['name' => "T-065 template {$suffix} updated", 'events' => ['PAID', 'REFUNDED']]);
            // Activating deactivates the store's other templates; the one that was active is activated again below.
            $observed['activateInvoiceEmailTemplate'] = $catalog->activateInvoiceEmailTemplate($templateId);

            try {
                $catalog->deleteInvoiceEmailTemplate($templateId);
                self::fail('Deleting an active template must throw the PortOne exception.');
            } catch (PortOneException $exception) {
                $observed['deleteActiveInvoiceEmailTemplate'] = ['exception' => $exception::class, 'message' => $exception->getMessage()];
            }

            $observed['deactivateInvoiceEmailTemplate'] = $catalog->deactivateInvoiceEmailTemplate($templateId);
            $observed['deleteInvoiceEmailTemplate'] = $catalog->deleteInvoiceEmailTemplate($templateId);
            $templateId = null;
        } finally {
            $this->cleanUp($catalog, $productId, $discountId, $templateId);

            foreach ($activeBefore as $template) {
                $catalog->activateInvoiceEmailTemplate((string) $template['id']);
            }
        }

        self::assertSame($productId, $observed['createProduct']['product']['id'] ?? null);
        self::assertContains($productId, array_column($this->items($observed['products']), 'id'));
        self::assertContains($discountId, array_column($this->items($observed['discounts']), 'id'));
        self::assertContains("T-065 template {$suffix}", array_column($this->items($observed['invoiceEmailTemplates']), 'name'));
        self::assertSame(0, Subscription::query()->count(), 'The catalog writes no record.');

        $this->recordObservation(self::OBSERVATION, ['recordedAt' => gmdate(DATE_ATOM), 'client' => 'cable8mm/portone-php through cable8mm/laravel-portone', 'responses' => $observed]);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function templateId(array $response): string
    {
        $template = $response['invoiceEmailTemplate'] ?? null;
        $id = is_array($template) ? ($template['id'] ?? null) : null;
        self::assertIsString($id, 'createInvoiceEmailTemplate returned no template id: '.implode(',', array_keys($response)));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    private function items(array $response): array
    {
        $items = $response['items'] ?? [];

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    private function cleanUp(SubscriptionCatalog $catalog, string $productId, string $discountId, ?string $templateId): void
    {
        $steps = [
            fn () => $catalog->archiveProduct($productId),
            fn () => $catalog->archiveProduct("{$productId}-once"),
            fn () => $catalog->archiveDiscount($discountId),
        ];

        if ($templateId !== null) {
            $steps[] = fn () => $catalog->deactivateInvoiceEmailTemplate($templateId);
            $steps[] = fn () => $catalog->deleteInvoiceEmailTemplate($templateId);
        }

        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable) {
                // Already archived or never created.
            }
        }
    }
}

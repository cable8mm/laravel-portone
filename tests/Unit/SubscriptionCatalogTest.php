<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\PortOneRequestExecutor;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Cable8mm\LaravelPortone\SubscriptionCatalog;
use Cable8mm\PortonePhp\Exception\InvalidRequestException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * T-065: the subscription catalog (EL-101, EL-111, EL-112, FR-193, ERR-031, AC-135).
 *
 * Responses are the ones recorded by the live test in tests/E2E/portone-subscription-catalog-observation.json; the
 * refusal is the 400 recorded in probes/2026-12-14-invoice-email-template/observation.json.
 */
class SubscriptionCatalogTest extends TestCase
{
    private const PRODUCT = '{"product":{"id":"t065-p-9320b4ac","name":"T-065 product","pricingType":"RECURRING","interval":{"unit":"MONTH","count":1},"amount":1000,"currency":"KRW","billingPaused":false,"archived":false,"metadata":[],"createdAt":"2026-12-14T12:13:59.47319Z","updatedAt":"2026-12-14T12:13:59.47319Z"}}';

    private const ONE_TIME = '{"product":{"id":"t065-p-9320b4ac-once","name":"T-065 one-time","pricingType":"ONE_TIME","amount":500,"currency":"KRW","billingPaused":false,"archived":false,"metadata":[],"createdAt":"2026-12-14T12:13:59.560206Z","updatedAt":"2026-12-14T12:13:59.560206Z"}}';

    private const DISCOUNT = '{"discount":{"id":"t065-d-9320b4ac","name":"T-065 300 KRW","type":"AMOUNT","value":300,"currency":"KRW","redeemBy":"2027-01-13","archived":false,"createdAt":"2026-12-14T12:13:59.874013Z","updatedAt":"2026-12-14T12:13:59.874013Z"}}';

    private const TEMPLATE = '{"invoiceEmailTemplate":{"id":"invoice-email-template-01a27479-5cc4-7681-8627-82008b790cf8","name":"T-065 template 9320b4ac","senders":{"koKr":{"companyName":"T-065 상점","email":"billing@example.com"}},"fromEmail":{"type":"PORTONE"},"events":["PAID"],"isActive":false,"createdAt":"2026-12-14T12:14:00.388284Z","updatedAt":"2026-12-14T12:14:00.388284Z"}}';

    private const TEMPLATE_ID = 'invoice-email-template-01a27479-5cc4-7681-8627-82008b790cf8';

    /** @var array<array{request: RequestInterface, response: ResponseInterface|null, error: mixed, options: array<mixed>}> */
    private array $history = [];

    private MockHandler $responses;

    private int $writes = 0;

    protected function getPackageProviders($app): array
    {
        return [PortOneServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('portone.api_secret', 'test-secret');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->responses = new MockHandler;
        $stack = HandlerStack::create($this->responses);
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);
        $this->app->bind(PortOneRequestExecutor::class, static fn ($app, array $parameters) => new class($parameters['apiSecret'], $parameters['baseUrl'], $http) extends PortOneRequestExecutor
        {
            public function __construct(string $apiSecret, string $baseUrl, private readonly Client $http)
            {
                parent::__construct($apiSecret, $baseUrl);
            }

            protected function createClient(): Client
            {
                return $this->http;
            }
        });

        DB::listen(function (QueryExecuted $query): void {
            if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
                $this->writes++;
            }
        });
    }

    public function test_products_are_created_listed_and_archived_with_the_portone_responses(): void
    {
        $this->respond(self::PRODUCT, self::ONE_TIME, '{"items":['.substr(self::ONE_TIME, 11, -1).'],"page":{"number":0,"size":20,"totalCount":1}}', self::PRODUCT);
        $catalog = $this->app->make(SubscriptionCatalog::class);

        $created = $catalog->createProduct('T-065 product', 1000, '1 MONTH', 't065-p-9320b4ac');
        $catalog->createProduct('T-065 one-time', 500, null, 't065-p-9320b4ac-once');
        $listed = $catalog->products();
        $catalog->archiveProduct('t065-p-9320b4ac');

        $this->assertSame(json_decode(self::PRODUCT, true), $created);
        $this->assertSame('t065-p-9320b4ac-once', $listed['items'][0]['id']);
        $this->assertSame([
            ['POST', '/products', ['id' => 't065-p-9320b4ac', 'name' => 'T-065 product', 'pricingType' => 'RECURRING', 'interval' => ['unit' => 'MONTH', 'count' => 1], 'amount' => 1000, 'currency' => 'KRW']],
            ['POST', '/products', ['id' => 't065-p-9320b4ac-once', 'name' => 'T-065 one-time', 'pricingType' => 'ONE_TIME', 'amount' => 500, 'currency' => 'KRW']],
            ['GET', '/products', null],
            ['POST', '/products/t065-p-9320b4ac/archive', null],
        ], $this->sent());
        $this->assertSame(0, $this->writes);
    }

    public function test_discounts_send_krw_only_for_amounts_and_redeem_by_as_a_seoul_date(): void
    {
        $this->respond(self::DISCOUNT, self::DISCOUNT, '{"items":[],"page":{"number":0,"size":20,"totalCount":0}}', self::DISCOUNT, self::DISCOUNT);
        $catalog = $this->app->make(SubscriptionCatalog::class);

        $created = $catalog->createDiscount('T-065 300 KRW', 'AMOUNT', 300, 't065-d-9320b4ac', new \DateTimeImmutable('2027-01-12T15:30:00Z'));
        $catalog->createDiscount('T-065 10%', 'PERCENT', 10);
        $catalog->discounts();
        $catalog->archiveDiscount('t065-d-9320b4ac');
        $catalog->unarchiveDiscount('t065-d-9320b4ac');

        $this->assertSame(json_decode(self::DISCOUNT, true), $created);
        $this->assertSame([
            ['POST', '/discounts', ['id' => 't065-d-9320b4ac', 'name' => 'T-065 300 KRW', 'type' => 'AMOUNT', 'value' => 300, 'currency' => 'KRW', 'redeemBy' => '2027-01-13']],
            ['POST', '/discounts', ['name' => 'T-065 10%', 'type' => 'PERCENT', 'value' => 10]],
            ['GET', '/discounts', null],
            ['POST', '/discounts/t065-d-9320b4ac/archive', null],
            ['POST', '/discounts/t065-d-9320b4ac/unarchive', null],
        ], $this->sent());
        $this->assertSame(0, $this->writes);
    }

    public function test_invoice_email_templates_send_every_field_and_reach_each_template_operation(): void
    {
        $this->respond(self::TEMPLATE, '{"items":[],"page":{"number":0,"size":20,"totalCount":0}}', self::TEMPLATE, self::TEMPLATE, self::TEMPLATE, '{"invoiceEmailTemplateId":"'.self::TEMPLATE_ID.'"}');
        $catalog = $this->app->make(SubscriptionCatalog::class);
        $senders = ['koKr' => ['companyName' => 'T-065 상점', 'email' => 'billing@example.com']];

        $created = $catalog->createInvoiceEmailTemplate(['name' => 'T-065 template 9320b4ac', 'senders' => $senders, 'fromEmail' => ['type' => 'PORTONE'], 'events' => ['PAID']]);
        $catalog->invoiceEmailTemplates();
        $catalog->updateInvoiceEmailTemplate(self::TEMPLATE_ID, ['events' => ['PAID', 'REFUNDED']]);
        $catalog->activateInvoiceEmailTemplate(self::TEMPLATE_ID);
        $catalog->deactivateInvoiceEmailTemplate(self::TEMPLATE_ID);
        $deleted = $catalog->deleteInvoiceEmailTemplate(self::TEMPLATE_ID);

        $this->assertSame(['type' => 'PORTONE'], $created['invoiceEmailTemplate']['fromEmail']);
        $this->assertSame(['invoiceEmailTemplateId' => self::TEMPLATE_ID], $deleted);
        $this->assertSame([
            ['POST', '/invoice-email-templates', ['name' => 'T-065 template 9320b4ac', 'senders' => $senders, 'events' => ['PAID'], 'fromEmail' => ['type' => 'PORTONE']]],
            ['GET', '/invoice-email-templates', null],
            ['PATCH', '/invoice-email-templates/'.self::TEMPLATE_ID, ['events' => ['PAID', 'REFUNDED']]],
            ['POST', '/invoice-email-templates/'.self::TEMPLATE_ID.'/activate', null],
            ['POST', '/invoice-email-templates/'.self::TEMPLATE_ID.'/deactivate', null],
            ['DELETE', '/invoice-email-templates/'.self::TEMPLATE_ID, null],
        ], $this->sent());
        $this->assertSame(0, $this->writes);
    }

    public function test_bad_arguments_send_nothing_and_a_portone_refusal_is_thrown_unwrapped(): void
    {
        $catalog = $this->app->make(SubscriptionCatalog::class);

        foreach (['MONTH', '0 MONTH', '1 month', '1 HOUR'] as $interval) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => $catalog->createProduct('P', 1000, $interval)));
        }
        $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => $catalog->createDiscount('D', 'FIXED', 10)));
        $this->assertSame([], $this->history);

        $this->responses->append(new Response(400, [], '{"type":"INVALID_REQUEST","message":"Invalid value for: body\n\nReason: missing required field \"fromEmail\""}'));
        $refusal = $this->caught(fn () => $catalog->createInvoiceEmailTemplate(['name' => 'T', 'senders' => ['koKr' => ['companyName' => 'T']], 'events' => ['PAID']]));
        $this->assertInstanceOf(InvalidRequestException::class, $refusal);

        config(['portone.api_secret' => null]);
        $this->assertInstanceOf(ConfigurationException::class, $this->caught(fn () => $catalog->products()));
        $this->assertCount(1, $this->history);
        $this->assertSame(0, $this->writes);
    }

    private function respond(string ...$bodies): void
    {
        foreach ($bodies as $body) {
            $this->responses->append(new Response(200, [], $body));
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    private function sent(): array
    {
        return array_values(array_map(static function (array $entry): array {
            $body = (string) $entry['request']->getBody();

            return [$entry['request']->getMethod(), $entry['request']->getUri()->getPath(), $body === '' || $body === '{}' ? null : json_decode($body, true)];
        }, $this->history));
    }

    private function caught(\Closure $operation): ?Throwable
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }
}

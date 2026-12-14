<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\Route;
use Laravel\Dusk\Browser;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\Dusk\Options;
use Orchestra\Testbench\Dusk\TestCase as DuskTestCase;
use Workbench\App\Http\Middleware\MapBrowserSdkImport;
use Workbench\App\Models\User;

use function Orchestra\Testbench\default_migration_path;
use function Orchestra\Testbench\package_path;
use function Orchestra\Testbench\workbench_path;

/**
 * Live tests drive the Workbench app, served by Testbench Dusk, with the
 * published checkout stubs. Testbench Dusk boots the served app from this
 * class, so defineEnvironment() applies to the test and the server alike.
 */
abstract class TestCase extends DuskTestCase
{
    use WithWorkbench;

    /** Seconds the human has to operate the PG payment window. */
    protected const PAYER_TIMEOUT = 900;

    private const PUBLISHED_STUBS = [
        'resources/views/portone/checkout.blade.php',
        'resources/views/portone/completed.blade.php',
        'resources/js/portone-checkout.js',
        'resources/views/portone/billing-key.blade.php',
        'resources/js/portone-billing-key.js',
        'app/Http/Controllers/PortOneCheckoutController.php',
        'routes/portone.php',
    ];

    /** @var list<string> */
    protected array $createdFiles = [];

    public static function setUpBeforeClass(): void
    {
        // The served app is a local address; Chrome's Local Network Access checks keep the PortOne
        // payment iframe from finishing against it, so the redirect return never happens (T-053).
        Options::addArgument('--disable-features=LocalNetworkAccessChecks');

        parent::setUpBeforeClass();
    }

    protected function getPackageProviders($app): array
    {
        // The parent returns the providers listed in testbench.yaml.
        return [...parent::getPackageProviders($app), PortOneServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // Providers register before this hook runs, so the Package configuration
        // was merged before the local .env was loaded; read it again.
        Dotenv::createImmutable(package_path())->safeLoad();
        $app['config']->set('portone', require package_path('config/portone.php'));
        $app['config']->set('auth.providers.users.model', User::class);

        // The served app (browser requests and webhooks) and the test process write the same SQLite file at once.
        // Writers take the lock when a transaction begins and wait for each other instead of failing with
        // "database is locked"; WAL keeps readers from blocking the writer.
        $app['config']->set('database.connections.sqlite.busy_timeout', 30_000);
        $app['config']->set('database.connections.sqlite.journal_mode', 'wal');
        $app['config']->set('database.connections.sqlite.transaction_mode', 'IMMEDIATE');
        // An error page of the served app never echoes a request, so a BillingKey webhook body with the
        // billing key cannot reach the webhook recording (FR-130).
        $app['config']->set('app.debug', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['api_secret', 'store_id', 'channel_key'] as $key) {
            self::assertNotEmpty(config('portone.'.$key), 'PORTONE_'.strtoupper($key).' must be set in the local .env file.');
        }

        $this->publishCheckoutStubs();
        $this->buildCheckoutEntry();
        $this->migrateFreshDatabase();

        // A destroyed test application is not collected at once, so its PDO would keep the SQLite file and its WAL
        // open into the next test, whose migrate:fresh empties the file under it; the next connection then waits on
        // that stale WAL until busy_timeout and fails with "database is locked". Close every connection first.
        $this->beforeApplicationDestroyed(function (): void {
            foreach (array_keys($this->app['db']->getConnections()) as $name) {
                $this->app['db']->disconnect($name);
            }
        });
    }

    protected function tearDown(): void
    {
        $createdFiles = $this->createdFiles;

        parent::tearDown();

        foreach ($createdFiles as $file) {
            if (is_link($file) || is_file($file)) {
                unlink($file);
            }
        }
    }

    protected function prepareDirectories(): void
    {
        foreach (['screenshots', 'console', 'source'] as $name) {
            $directory = __DIR__.'/debug/'.$name;

            if (! is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
        }

        Browser::$storeScreenshotsAt = __DIR__.'/debug/screenshots';
        Browser::$storeConsoleLogAt = __DIR__.'/debug/console';
        Browser::$storeSourceAt = __DIR__.'/debug/source';
    }

    /**
     * Tell the human what to do in the headed browser window.
     */
    protected function instruct(string $instruction): void
    {
        fwrite(STDOUT, PHP_EOL.'>>> '.$instruction.PHP_EOL);
    }

    /**
     * Have the human pay a Package-prepared payment on the Workbench pay page.
     */
    protected function payInBrowser(Browser $browser, User $user, Payment $payment, string $instruction): void
    {
        self::assertSame(
            'paid',
            $this->operatePaymentWindow($browser, $user, $payment, $instruction),
            'The browser SDK reported a payment error.',
        );
    }

    /**
     * Have the human close the PG window of a Package-prepared payment without paying.
     */
    protected function closeInBrowser(Browser $browser, User $user, Payment $payment, string $instruction): void
    {
        self::assertSame(
            'error',
            $this->operatePaymentWindow($browser, $user, $payment, $instruction),
            'The browser SDK reported a completed payment.',
        );
    }

    /**
     * Open the PG window on the Workbench pay page and return the SDK result once the human acts.
     */
    private function operatePaymentWindow(Browser $browser, User $user, Payment $payment, string $instruction): string
    {
        $browser->loginAs($user)
            ->visit(route('workbench.pay', ['paymentId' => $payment->payment_id], false))
            // Dusk reads a bare "#id:pseudo" selector as an element ID, so qualify it.
            ->waitFor('button#workbench-pay-button:enabled')
            ->click('#workbench-pay-button');

        $this->instruct($instruction);
        $browser->waitFor('[data-workbench-pay]:not([data-result="pending"])', self::PAYER_TIMEOUT);

        return (string) $browser->attribute('[data-workbench-pay]', 'data-result');
    }

    /**
     * Read an observation recorded by a live verification probe.
     *
     * @return array<string, mixed>
     */
    protected function probeObservation(string $name): array
    {
        return $this->readObservation(package_path('probes/'.$name));
    }

    /**
     * @return array<string, mixed>
     */
    protected function readObservation(string $path): array
    {
        $observation = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($observation);

        return $observation;
    }

    /**
     * Merge an observation into a recorded observation file next to the tests.
     *
     * @param  array<string, mixed>  $observation
     */
    protected function recordObservation(string $name, array $observation): void
    {
        $path = __DIR__.'/'.$name;
        $merged = array_replace_recursive(is_file($path) ? $this->readObservation($path) : [], $observation);
        $lines = explode("\n", json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        foreach ($lines as &$line) {
            $spaces = strspn($line, ' ');
            $line = str_repeat("\t", intdiv($spaces, 4)).substr($line, $spaces);
        }

        self::assertNotFalse(file_put_contents($path, implode("\n", $lines).PHP_EOL, LOCK_EX));
    }

    protected function publishCheckoutStubs(): void
    {
        $this->artisan('vendor:publish', [
            '--tag' => 'portone-stubs',
            '--force' => true,
            '--no-interaction' => true,
        ])->assertExitCode(0);

        foreach (self::PUBLISHED_STUBS as $path) {
            $file = $this->app->basePath($path);
            self::assertFileExists($file);
            $this->createdFiles[] = $file;
        }

        // The app booted before the first publish, so the Workbench routes
        // file found nothing to include yet.
        if (! Route::has('portone.checkout')) {
            Route::middleware('web')->group(workbench_path('routes/web.php'));
            Route::getRoutes()->refreshNameLookups();
        }
    }

    /**
     * Stand in for the Application's Vite build of the published entries: the
     * Package configures no bundler, so the entries are copied as-is behind a
     * manifest and their SDK import is resolved by MapBrowserSdkImport.
     */
    protected function buildCheckoutEntry(): void
    {
        $sdk = package_path('node_modules/@portone/browser-sdk/dist');
        self::assertFileExists($sdk.'/v2.js', 'Run npm ci to install @portone/browser-sdk.');

        $build = $this->app->publicPath('build');

        if (! is_dir($build)) {
            mkdir($build, 0777, true);
        }

        $sdkLink = $this->app->publicPath(dirname(ltrim(MapBrowserSdkImport::SDK_URL, '/')));

        if (is_link($sdkLink)) {
            unlink($sdkLink);
        }

        self::assertTrue(symlink($sdk, $sdkLink));
        $manifest = [];
        $this->createdFiles[] = $sdkLink;

        foreach (['resources/js/portone-checkout.js', 'resources/js/portone-billing-key.js'] as $entry) {
            $file = basename($entry);
            self::assertTrue(copy($this->app->basePath($entry), $build.'/'.$file));
            $manifest[$entry] = ['file' => $file, 'src' => $entry, 'isEntry' => true];
            $this->createdFiles[] = $build.'/'.$file;
        }

        self::assertNotFalse(file_put_contents($build.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $this->createdFiles[] = $build.'/manifest.json';
    }

    private function migrateFreshDatabase(): void
    {
        $database = config('database.connections.sqlite.database');
        self::assertSame('sqlite', config('database.default'));
        self::assertIsString($database);

        if (! is_file($database)) {
            touch($database);
        }

        $this->artisan('migrate:fresh', [
            '--path' => [default_migration_path(), package_path('database/migrations')],
            '--realpath' => true,
            '--force' => true,
        ])->assertExitCode(0);
    }

    /**
     * Wait until the Workbench app records the subscription event for the PortOne subscription from a webhook.
     *
     * @param  string  $observationDirectory  PORTONE_WEBHOOK_OBSERVATION_DIR of the served app
     * @param  int  $timeout  seconds to wait
     * @return array{event: array<string, mixed>}
     */
    protected function waitForSubscriptionEvent(string $observationDirectory, string $eventClass, string $portoneSubscriptionId, int $timeout): array
    {
        $deadline = time() + $timeout;

        while (time() < $deadline) {
            foreach ($this->readJsonLines($observationDirectory.'/subscription-events.jsonl') as $event) {
                if (($event['event'] ?? null) === $eventClass && ($event['portoneSubscriptionId'] ?? null) === $portoneSubscriptionId && ($event['webhookId'] ?? null) !== null) {
                    return ['event' => $event];
                }
            }

            usleep(250_000);
        }

        throw new \RuntimeException("Timed out waiting for {$eventClass} of {$portoneSubscriptionId}.");
    }

    /**
     * Wait until the Workbench app records the typed event in the observation directory, and return it with the webhook body.
     *
     * @return array{event: array<string, mixed>, body: string}
     */
    protected function waitForPaymentEvent(string $observationDirectory, string $eventClass, string $paymentId): array
    {
        $deadline = time() + self::PAYER_TIMEOUT;

        while (time() < $deadline) {
            foreach ($this->readJsonLines($observationDirectory.'/payment-events.jsonl') as $event) {
                if (($event['event'] ?? null) !== $eventClass || ($event['paymentId'] ?? null) !== $paymentId) {
                    continue;
                }

                foreach ($this->readJsonLines($observationDirectory.'/requests.jsonl') as $request) {
                    if (($request['headers']['webhook-id'] ?? null) === ($event['webhookId'] ?? null)) {
                        self::assertSame(200, $request['response']['status'] ?? null);

                        return ['event' => $event, 'body' => (string) ($request['body'] ?? '')];
                    }
                }
            }

            usleep(250_000);
        }

        throw new \RuntimeException("Timed out waiting for {$eventClass} for payment {$paymentId}.");
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function readJsonLines(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines,
        );
    }
}

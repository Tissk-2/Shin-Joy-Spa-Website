<?php

namespace Tests\Feature\Support;

use App\Contracts\PaymentGateway;
use App\Enums\PricingBasis;
use App\Models\Booking;
use App\Models\Payment;
use App\Support\Payments\MidtransGateway;
use App\Support\Payments\MidtransGatewayException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Tests\TestCase;

class MidtransGatewayTest extends TestCase
{
    private const SERVER_KEY = 'SB-Mid-server-secret-test-key';

    private \stdClass $logs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logs = new \stdClass;
        $this->logs->lines = [];
        $this->captureLogs();
        $this->configureMidtrans();

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('midtrans-contract');

        parent::tearDown();
    }

    public function test_container_resolves_payment_gateway_as_midtrans_gateway_singleton(): void
    {
        $first = app(PaymentGateway::class);
        $second = app(PaymentGateway::class);

        $this->assertInstanceOf(MidtransGateway::class, $first);
        $this->assertSame($first, $second);
    }

    public function test_create_snap_transaction_posts_per_person_items_jakarta_expiry_and_sanitized_customer(): void
    {
        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.enabled_payments' => ['other_qris'],
            'services.midtrans.ca_bundle' => 'storage/app/private/midtrans-ca.pem',
            'app.url' => 'https://spa.example',
        ]);

        $optionsSeen = [];
        Http::fake(function (Request $request, array $options) use (&$optionsSeen) {
            $optionsSeen = $options;

            return Http::response([
                'token' => 'snap-token-abc',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-abc',
            ], 201);
        });

        $booking = (new Booking)->forceFill([
            'reference' => 'SJ-01TESTREFERENCE0000000001',
            'customer_name' => '  Dewi   Lestari  ',
            'customer_email' => null,
            'customer_phone' => '',
            'guests' => 2,
            'pricing_basis' => PricingBasis::PerPerson,
            'package_name_en' => 'Nezuko Couple Ritual',
            'base_choice_code' => 'nezuko-regular-90',
            'base_price_idr' => 265000,
            'extension_choice_code' => 'hot-stone-30',
            'extension_name_en' => 'Hot Stone 30m',
            'extension_price_idr' => 100000,
            'total_price_idr' => 730000,
        ]);

        $payment = (new Payment)->forceFill([
            'provider_order_id' => 'SJ-01TESTREFERENCE0000000001-1',
            'amount_idr' => 730000,
        ]);

        $expiresAt = CarbonImmutable::now('UTC')->addSeconds(30);
        $result = app(PaymentGateway::class)->createSnapTransaction($booking, $payment, $expiresAt);

        $this->assertSame([
            'snap_token' => 'snap-token-abc',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-abc',
        ], $result);

        $this->assertSame(3, $optionsSeen['connect_timeout'] ?? null);
        $this->assertSame(15, $optionsSeen['timeout'] ?? null);
        $this->assertSame('storage/app/private/midtrans-ca.pem', $optionsSeen['verify'] ?? null);

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();
            $expectedAuth = 'Basic '.base64_encode(self::SERVER_KEY.':');

            return $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
                && $request->hasHeader('Authorization', $expectedAuth)
                && $data['transaction_details'] === [
                    'order_id' => 'SJ-01TESTREFERENCE0000000001-1',
                    'gross_amount' => 730000,
                ]
                && $data['enabled_payments'] === ['other_qris']
                && $data['expiry']['unit'] === 'minutes'
                && $data['expiry']['duration'] === 1
                && str_ends_with($data['expiry']['start_time'], '+0700')
                && $data['callbacks']['finish'] === 'https://spa.example/bookings/SJ-01TESTREFERENCE0000000001'
                && $data['customer_details'] === ['first_name' => 'Dewi Lestari']
                && $data['item_details'] === [
                    [
                        'id' => 'nezuko-regular-90',
                        'price' => 265000,
                        'quantity' => 2,
                        'name' => 'Nezuko Couple Ritual',
                    ],
                    [
                        'id' => 'hot-stone-30',
                        'price' => 100000,
                        'quantity' => 2,
                        'name' => 'Hot Stone 30m',
                    ],
                ];
        });
    }

    public function test_create_snap_transaction_handles_per_booking_items_and_production_endpoint(): void
    {
        config(['services.midtrans.is_production' => true]);

        Http::fake([
            'https://app.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'prod-token',
                'redirect_url' => 'https://app.midtrans.com/snap/v4/redirection/prod-token',
            ], 200),
        ]);

        $booking = (new Booking)->forceFill([
            'reference' => 'SJ-01TESTREFERENCE0000000002',
            'customer_name' => 'Sari',
            'customer_email' => 'sari@example.test',
            'customer_phone' => '+62 812-3456-7890',
            'guests' => 3,
            'pricing_basis' => PricingBasis::PerBooking,
            'package_name_en' => 'VIP Suite',
            'base_choice_code' => 'vip-suite-90',
            'base_price_idr' => 900000,
            'total_price_idr' => 900000,
        ]);

        $payment = (new Payment)->forceFill([
            'provider_order_id' => 'SJ-01TESTREFERENCE0000000002-1',
            'amount_idr' => 900000,
        ]);

        app(PaymentGateway::class)->createSnapTransaction($booking, $payment, CarbonImmutable::now('UTC')->addMinutes(15));

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->url() === 'https://app.midtrans.com/snap/v1/transactions'
                && $data['customer_details'] === [
                    'first_name' => 'Sari',
                    'email' => 'sari@example.test',
                    'phone' => '+6281234567890',
                ]
                && $data['item_details'] === [[
                    'id' => 'vip-suite-90',
                    'price' => 900000,
                    'quantity' => 1,
                    'name' => 'VIP Suite',
                ]];
        });
    }

    public function test_create_snap_transaction_falls_back_to_single_item_when_line_sum_differs(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'fallback-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/fallback-token',
            ], 200),
        ]);

        $booking = (new Booking)->forceFill([
            'reference' => 'SJ-01TESTREFERENCE0000000003',
            'customer_name' => 'Guest',
            'guests' => 2,
            'pricing_basis' => PricingBasis::PerPerson,
            'package_name_en' => 'Adjusted Booking',
            'base_choice_code' => 'pkg-1',
            'base_price_idr' => 250000,
            'total_price_idr' => 450000,
        ]);

        $payment = (new Payment)->forceFill([
            'provider_order_id' => 'SJ-01TESTREFERENCE0000000003-1',
            'amount_idr' => 450000,
        ]);

        app(PaymentGateway::class)->createSnapTransaction($booking, $payment, CarbonImmutable::now('UTC')->addMinutes(15));

        Http::assertSent(fn (Request $request): bool => $request->data()['item_details'] === [[
            'id' => 'booking',
            'price' => 450000,
            'quantity' => 1,
            'name' => 'Adjusted Booking',
        ]]);
    }

    public function test_verify_signature_validates_sha512_in_constant_time(): void
    {
        $gateway = app(PaymentGateway::class);
        $validSignature = hash('sha512', 'SJ-1-1'.'200'.'265000.00'.self::SERVER_KEY);

        $payload = [
            'order_id' => 'SJ-1-1',
            'status_code' => '200',
            'gross_amount' => '265000.00',
            'signature_key' => $validSignature,
        ];

        $this->assertTrue($gateway->verifySignature($payload));
        $this->assertTrue($gateway->verifySignature([...$payload, 'signature_key' => strtoupper($validSignature)]));

        $this->assertFalse($gateway->verifySignature([...$payload, 'gross_amount' => '265001.00']));
        $this->assertFalse($gateway->verifySignature([...$payload, 'order_id' => 'SJ-1-2']));
        $this->assertFalse($gateway->verifySignature([...$payload, 'status_code' => '201']));
        $this->assertFalse($gateway->verifySignature([...$payload, 'signature_key' => str_repeat('0', 128)]));
        $this->assertFalse($gateway->verifySignature([...$payload, 'signature_key' => 'not-hex']));
        $this->assertFalse($gateway->verifySignature(['order_id' => 'SJ-1-1']));

        config(['services.midtrans.server_key' => null]);
        $this->assertFalse($gateway->verifySignature($payload));
    }

    public function test_fetch_status_expire_and_refund_handle_sandbox_production_and_acquirer_rejections(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/ORDER-1/status' => Http::response(['transaction_status' => 'settlement'], 200),
            'https://api.sandbox.midtrans.com/v2/ORDER-1/expire' => Http::sequence()
                ->push(['status_code' => '200'], 200)
                ->push(['status_code' => '404'], 404)
                ->push(['status_code' => '412'], 412)
                ->push(['status_code' => '407'], 200),
            'https://api.sandbox.midtrans.com/v2/ORDER-1/refund' => Http::sequence()
                ->push(['status_code' => '200', 'status_message' => 'Success, refund is approved'], 200)
                ->push(['status_code' => '412', 'status_message' => 'Merchant cannot modify the status of the transaction'], 200)
                ->push(['status_code' => '400', 'status_message' => 'Refund not supported for QRIS'], 400),
        ]);

        $gateway = app(PaymentGateway::class);

        $this->assertSame(['transaction_status' => 'settlement'], $gateway->fetchStatus('ORDER-1'));

        $gateway->expireTransaction('ORDER-1');
        $gateway->expireTransaction('ORDER-1');
        $gateway->expireTransaction('ORDER-1');
        $gateway->expireTransaction('ORDER-1');

        $accepted = $gateway->refundTransaction('ORDER-1', 'refund:1:customer_cancel', 265000, 'Customer cancelled');
        $this->assertSame([
            'accepted' => true,
            'status_code' => '200',
            'message' => 'Success, refund is approved',
        ], $accepted);

        $declined200 = $gateway->refundTransaction('ORDER-1', 'refund:1:customer_cancel', 265000, 'Customer cancelled');
        $this->assertSame([
            'accepted' => false,
            'status_code' => '412',
            'message' => 'Merchant cannot modify the status of the transaction',
        ], $declined200);

        $declined400 = $gateway->refundTransaction('ORDER-1', 'refund:1:customer_cancel', 265000, 'Customer cancelled');
        $this->assertSame([
            'accepted' => false,
            'status_code' => '400',
            'message' => 'Refund not supported for QRIS',
        ], $declined400);
    }

    public function test_failures_are_sanitized_and_never_leak_server_key_or_pii(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push(['error_messages' => ['Unauthorized']], 401)
                ->push(['error_messages' => ['Server Error']], 500)
                ->whenEmpty(fn () => throw new ConnectionException('Connection failed with Basic '.base64_encode(self::SERVER_KEY.':'))),
        ]);

        $booking = (new Booking)->forceFill([
            'reference' => 'SJ-01TESTREFERENCE0000000004',
            'customer_name' => 'Secret Customer',
            'customer_email' => 'secret@example.test',
            'customer_phone' => '+6281234567899',
            'guests' => 1,
            'pricing_basis' => PricingBasis::PerBooking,
            'package_name_en' => 'Spa',
            'base_choice_code' => 'spa',
            'base_price_idr' => 200000,
            'total_price_idr' => 200000,
        ]);
        $payment = (new Payment)->forceFill([
            'provider_order_id' => 'SJ-01TESTREFERENCE0000000004-1',
            'amount_idr' => 200000,
        ]);
        $expires = CarbonImmutable::now('UTC')->addMinutes(15);
        $gateway = app(PaymentGateway::class);

        try {
            $gateway->createSnapTransaction($booking, $payment, $expires);
            $this->fail('Expected permanent MidtransGatewayException.');
        } catch (MidtransGatewayException $e) {
            $this->assertTrue($e->permanent());
            $this->assertSame(401, $e->httpStatus());
            $this->assertNull($e->getPrevious());
            $this->assertSame('Midtrans gateway request failed.', $e->getMessage());
        }

        try {
            $gateway->createSnapTransaction($booking, $payment, $expires);
            $this->fail('Expected retryable MidtransGatewayException.');
        } catch (MidtransGatewayException $e) {
            $this->assertFalse($e->permanent());
            $this->assertSame(500, $e->httpStatus());
        }

        try {
            $gateway->createSnapTransaction($booking, $payment, $expires);
            $this->fail('Expected retryable connection MidtransGatewayException.');
        } catch (MidtransGatewayException $e) {
            $this->assertFalse($e->permanent());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::SERVER_KEY, $e->safeDetail());
        }

        config(['services.midtrans.server_key' => '']);
        try {
            $gateway->fetchStatus('ORDER-1');
            $this->fail('Expected permanent MidtransGatewayException when server_key missing.');
        } catch (MidtransGatewayException $e) {
            $this->assertTrue($e->permanent());
            $this->assertSame('midtrans_not_configured', $e->errorCode());
        }

        Log::info('midtrans-contract-probe');
        foreach ($this->logs->lines as $line) {
            $this->assertStringNotContainsString(self::SERVER_KEY, $line);
            $this->assertStringNotContainsString('secret@example.test', $line);
            $this->assertStringNotContainsString('+6281234567899', $line);
        }
    }

    public function test_testing_environment_honors_base_url_overrides_and_non_testing_ignores_them(): void
    {
        Http::fake([
            'http://127.0.0.1:45123/snap/v1/transactions' => Http::response([
                'token' => 'local-snap-token',
                'redirect_url' => 'http://127.0.0.1:45123/snap/v4/redirection/local-snap-token',
            ], 201),
            'http://127.0.0.1:45123/v2/ORDER-OVERRIDE/status' => Http::response([
                'transaction_status' => 'settlement',
            ], 200),
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'sandbox-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/sandbox-token',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/ORDER-OVERRIDE/status' => Http::response([
                'transaction_status' => 'pending',
            ], 200),
            'https://app.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'prod-token',
                'redirect_url' => 'https://app.midtrans.com/snap/v4/redirection/prod-token',
            ], 201),
            'https://api.midtrans.com/v2/ORDER-OVERRIDE/status' => Http::response([
                'transaction_status' => 'settlement',
            ], 200),
        ]);

        $booking = (new Booking)->forceFill([
            'reference' => 'SJ-01TESTREFERENCE0000000005',
            'customer_name' => 'Test Guest',
            'guests' => 1,
            'pricing_basis' => PricingBasis::PerBooking,
            'package_name_en' => 'Spa Package',
            'base_choice_code' => 'spa',
            'base_price_idr' => 200000,
            'total_price_idr' => 200000,
        ]);
        $payment = (new Payment)->forceFill([
            'provider_order_id' => 'ORDER-OVERRIDE',
            'amount_idr' => 200000,
        ]);
        $expires = CarbonImmutable::now('UTC')->addMinutes(15);
        $gateway = app(PaymentGateway::class);

        $previousSnap = getenv('MIDTRANS_SNAP_BASE_URL');
        $previousApi = getenv('MIDTRANS_API_BASE_URL');

        try {
            $this->setEnvValue('MIDTRANS_SNAP_BASE_URL', 'http://127.0.0.1:45123/');
            $this->setEnvValue('MIDTRANS_API_BASE_URL', 'http://127.0.0.1:45123/');

            $snapResult = $gateway->createSnapTransaction($booking, $payment, $expires);
            $this->assertSame('local-snap-token', $snapResult['snap_token']);
            $this->assertSame(['transaction_status' => 'settlement'], $gateway->fetchStatus('ORDER-OVERRIDE'));

            $this->app->detectEnvironment(static fn (): string => 'production');
            config(['services.midtrans.is_production' => false]);
            $sandboxResult = $gateway->createSnapTransaction($booking, $payment, $expires);
            $this->assertSame('sandbox-token', $sandboxResult['snap_token']);
            $this->assertSame(['transaction_status' => 'pending'], $gateway->fetchStatus('ORDER-OVERRIDE'));

            config(['services.midtrans.is_production' => true]);
            $prodResult = $gateway->createSnapTransaction($booking, $payment, $expires);
            $this->assertSame('prod-token', $prodResult['snap_token']);
            $this->assertSame(['transaction_status' => 'settlement'], $gateway->fetchStatus('ORDER-OVERRIDE'));
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
            config(['services.midtrans.is_production' => false]);
            $this->setEnvValue('MIDTRANS_SNAP_BASE_URL', is_string($previousSnap) ? $previousSnap : '');
            $this->setEnvValue('MIDTRANS_API_BASE_URL', is_string($previousApi) ? $previousApi : '');
        }
    }

    private function setEnvValue(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function configureMidtrans(): void
    {
        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.merchant_id' => 'M12345',
            'services.midtrans.client_key' => 'SB-Mid-client-test',
            'services.midtrans.server_key' => self::SERVER_KEY,
            'services.midtrans.enabled_payments' => ['other_qris'],
            'services.midtrans.ca_bundle' => null,
        ]);
    }

    private function captureLogs(): void
    {
        $store = $this->logs;

        Log::forgetChannel('midtrans-contract');
        Log::extend('midtrans-contract', function () use ($store) {
            $logger = new Logger('midtrans-contract');
            $logger->pushHandler(new class($store) extends AbstractProcessingHandler
            {
                public function __construct(private readonly \stdClass $store)
                {
                    parent::__construct();
                }

                protected function write(LogRecord $record): void
                {
                    $this->store->lines[] = sprintf(
                        '%s: %s %s',
                        $record->level->getName(),
                        $record->message,
                        print_r($record->context, true),
                    );
                }
            });

            return $logger;
        });

        config([
            'logging.channels.midtrans-contract' => ['driver' => 'midtrans-contract'],
            'logging.default' => 'midtrans-contract',
        ]);
    }
}

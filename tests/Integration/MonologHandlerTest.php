<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Http\Mock\Client;
use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testkit\TestCase;
use Monolog\Logger as MonologLogger;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Monolog\Handler;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\Tracer;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Test;

/**
 * The site's records through a real boot on the real WordPress: the Monolog handler pushed on a Monolog 2 logger and
 * reaching the package through Observability::get(), the PSR-3 logger and the wp_observability/log action, a record
 * logged inside a REST callback exported with its channel and its request, and what WordPress's own objects export
 * from a context.
 */
final class MonologHandlerTest extends TestCase
{
    // The boot reads the request from $_SERVER, which a test sets: reset before each test and after the class.
    use Reset_Server;

    private const string ENDPOINT = 'http://collector:4318/v1/logs';

    private Client $client;

    private Tracer $tracer;

    private RecordingProcessor $spans;

    private RecordingLogRecordProcessor $records;

    private TestLogger $logged;

    protected function setUp(): void
    {
        parent::setUp();
        // rest_get_server() creates the server once per process: a fresh one fires rest_api_init again.
        unset($GLOBALS['wp_rest_server']);
        $this->client = new Client(new Psr17Factory());
        $this->spans = new RecordingProcessor();
        $this->records = new RecordingLogRecordProcessor();
        $this->logged = new TestLogger();
    }

    protected function tearDown(): void
    {
        Observability::set(null);
        ErrorHandlerState::reset();
        unset($GLOBALS['wp_rest_server']);
        parent::tearDown();
    }

    /** A boot exporting its log records alone, as wp-config.php would do it for this request. */
    private function boot(string $method = 'GET', string $uri = '/'): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        // The process boot of tests/bootstrap.php wired the accessor, which refuses a second builder.
        Observability::set(null);
        $factory = new Psr17Factory();
        $variables = ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => self::ENDPOINT, 'OTEL_SERVICE_NAME' => 'shop'];
        $tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => $variables[$name] ?? null)
            ->withHttpClient($this->client, $factory, $factory)
            ->withLogger($this->logged)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->tracer = $tracer;
        $tracer->addSpanProcessor($this->spans);
        Observability::get()->addLogRecordProcessor($this->records);
    }

    /**
     * The final step's flush, then the one OTLP/JSON request the exporter sent.
     *
     * @return array<mixed>
     */
    private function export(): array
    {
        foreach (Observability::get()->getLogRecordProcessors() as $processor) {
            $processor->forceFlush();
        }
        $this->assertCount(1, $this->client->getRequests());
        $request = $this->client->getRequests()[0];
        $this->assertSame(self::ENDPOINT, (string) $request->getUri());
        $body = \json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $body;
    }

    /**
     * @param list<array{key: string, value: array<string, mixed>}> $attributes
     * @return array<string, mixed>
     */
    private function values(array $attributes): array
    {
        $values = [];
        foreach ($attributes as $attribute) {
            $values[$attribute['key']] = \current($attribute['value']);
        }

        return $values;
    }

    /** @return list<array<string, mixed>> the attributes of each record, in order */
    private function attributes(): array
    {
        return \array_map(static fn (LogRecord $record): array => $record->attributes->toArray(), $this->records->records);
    }

    #[Test]
    public function aRecordLoggedInsideARestCallbackIsExportedUnderItsChannelWithItsSpanAndRequest(): void
    {
        $this->boot('POST', '/wp-json/wpobs/v1/pay');
        \add_action('rest_api_init', static function (): void {
            \register_rest_route('wpobs/v1', '/pay', [
                'methods' => 'POST',
                'permission_callback' => '__return_true',
                'callback' => static function (): array {
                    (new MonologLogger('payments', [new Handler()]))->warning('Payment refused for {order}', ['order' => ['id' => 12, 'total' => 9.5]]);

                    return ['ok' => false];
                },
            ]);
        });

        $response = \rest_do_request(new \WP_REST_Request('POST', '/wpobs/v1/pay'));

        $this->assertSame(200, $response->get_status());
        $dispatch = $this->spans->get('wp.rest.dispatch');
        $this->assertInstanceOf(SpanData::class, $dispatch);
        $body = $this->export();
        $scopeLogs = $body['resourceLogs'][0]['scopeLogs'];
        $this->assertCount(1, $scopeLogs, 'the channel alone: no record names the package\'s scope');
        $this->assertSame(['name' => 'payments'], $scopeLogs[0]['scope']);
        $this->assertCount(1, $scopeLogs[0]['logRecords']);
        $record = $scopeLogs[0]['logRecords'][0];
        $this->assertSame($dispatch->spanId->toString(), $record['spanId']);
        $this->assertSame($this->tracer->getTraceId()->toString(), $record['traceId']);
        $this->assertSame('WARNING', $record['severityText']);
        $this->assertSame(['stringValue' => 'Payment refused for {order}'], $record['body']);
        $this->assertSame([
            'wp.transaction.name' => $this->tracer->getRootSpan()->getName(),
            'wp.context' => 'rest',
            'http.request.method' => 'POST',
            'url.path' => '/wp-json/wpobs/v1/pay',
            'order' => '{"id":12,"total":9.5}',
        ], $this->values($record['attributes']));
        $this->assertSame([], $this->logged->records);
    }

    /**
     * The three places a record comes from export the same attributes on a real boot, here for WordPress's own objects:
     * a WP_Error writes its codes, messages and data, credentials included; a WP_User its public properties, the row of
     * the users table among them, the password's hash and the e-mail address included. Nothing inside is redacted.
     */
    #[Test]
    public function aRealWpErrorAndARealWpUserExportTheirPublicProperties(): void
    {
        $this->boot();
        $user = self::factory()->user->create_and_get(['user_login' => 'ann', 'user_email' => 'ann@example.com', 'user_pass' => 'hunter2', 'user_url' => '', 'display_name' => 'Ann', 'role' => 'subscriber']);
        $this->assertInstanceOf(\WP_User::class, $user);
        $error = new \WP_Error('http_request_failed', 'cURL error 28: https://u:p@api.test/?key=abc timed out', ['status' => 500]);
        $context = ['error' => $error, 'user' => $user];

        (new MonologLogger('app', [new Handler()]))->error('Sync failed', $context);
        Observability::get()->getLogger()->error('Sync failed', $context);
        \do_action('wp_observability/log', 'error', 'Sync failed', $context);

        $data = $user->data;
        $this->assertIsObject($data);
        $expected = [
            'error' => '{"errors":{"http_request_failed":["cURL error 28: https://u:p@api.test/?key=abc timed out"]},"error_data":{"http_request_failed":{"status":500}}}',
            'user' => \sprintf(
                '{"data":{"ID":"%d","user_login":"ann","user_pass":"%s","user_nicename":"ann","user_email":"ann@example.com","user_url":"","user_registered":"%s","user_activation_key":"","user_status":"0","display_name":"Ann"},"ID":%d,"caps":{"subscriber":true},"cap_key":"wptests_capabilities","roles":["subscriber"],"allcaps":{"read":true,"level_0":true,"subscriber":true},"filter":null}',
                $user->ID,
                (string) $data->user_pass,
                (string) $data->user_registered,
                $user->ID,
            ),
        ];
        $this->assertSame([$expected, $expected, $expected], $this->attributes());
        $this->assertStringContainsString('"user_pass":"$', (string) $this->attributes()[0]['user'], 'the hash leaves');
        $this->assertSame([], $this->logged->records);
    }

    /**
     * The action as a real boot wires it (LogCollectorTest drives the collector alone): the boot's context rule, the
     * package's scope.
     */
    #[Test]
    public function theActionOfARealBootEncodesANestedValueUnderThePackageScope(): void
    {
        $this->boot();

        \do_action('wp_observability/log', 'warning', 'Stock low', ['product' => ['sku' => 'A-1', 'left' => 2]]);

        $this->assertSame([['product' => '{"sku":"A-1","left":2}']], $this->attributes());
        $this->assertSame('warning', $this->records->records[0]->severityText);
        $this->assertNull($this->records->records[0]->scopeName);
    }
}

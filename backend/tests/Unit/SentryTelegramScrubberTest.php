<?php

namespace Tests\Unit;

use App\Support\SentryTelegramScrubber;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Client\Response as HttpClientResponse;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Laravel\Features\HttpClientIntegration;
use Sentry\Laravel\Integration;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

class SentryTelegramScrubberTest extends TestCase
{
    public function test_scrub_breadcrumb_redacts_telegram_bot_tokens_across_url_message_and_nested_metadata(): void
    {
        $token = '123456789:AAH_test-Token_0123456789';
        $encodedToken = '987654321%3AAAH_encoded-Token_xyz';

        $breadcrumb = new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_HTTP,
            'http',
            "POST https://api.telegram.org/bot{$token}/sendMessage failed",
            [
                'url' => "https://api.telegram.org/bot{$token}/sendMessage",
                'url.full' => "https://api.telegram.org/bot{$token}/sendMessage?chat_id=42",
                'http.query' => "next=https://api.telegram.org/bot{$encodedToken}/getMe",
                'http.response.status_code' => 200,
                'nested' => [
                    'retry_url' => "https://api.telegram.org/bot{$token}/getChat",
                    'ok' => true,
                ],
            ]
        );

        $scrubbed = SentryTelegramScrubber::scrubBreadcrumb($breadcrumb);

        $this->assertSame(
            'POST https://api.telegram.org/bot[REDACTED]/sendMessage failed',
            $scrubbed->getMessage()
        );
        $metadata = $scrubbed->getMetadata();
        $this->assertSame('https://api.telegram.org/bot[REDACTED]/sendMessage', $metadata['url']);
        $this->assertSame('https://api.telegram.org/bot[REDACTED]/sendMessage?chat_id=42', $metadata['url.full']);
        $this->assertSame('next=https://api.telegram.org/bot[REDACTED]/getMe', $metadata['http.query']);
        $this->assertSame(200, $metadata['http.response.status_code']);
        $this->assertSame('https://api.telegram.org/bot[REDACTED]/getChat', $metadata['nested']['retry_url']);
        $this->assertTrue($metadata['nested']['ok']);
        $this->assertStringNotContainsString($token, json_encode($metadata));
        $this->assertStringNotContainsString($encodedToken, json_encode($metadata));
    }

    public function test_scrub_breadcrumb_preserves_non_telegram_breadcrumbs_unchanged(): void
    {
        $breadcrumb = new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_HTTP,
            'http',
            'GET https://api.line.me/v2/bot/info',
            [
                'url' => 'https://api.line.me/v2/bot/info',
                'http.response.status_code' => 200,
            ]
        );

        $scrubbed = SentryTelegramScrubber::scrubBreadcrumb($breadcrumb);

        $this->assertSame($breadcrumb, $scrubbed);
    }

    public function test_scrub_transaction_redacts_telegram_bot_tokens_from_http_spans(): void
    {
        $token = '555666777:ZZZ_span-Token_987';
        $span = new Span(
            SpanContext::make()
                ->setOp('http.client')
                ->setDescription("POST https://api.telegram.org/bot{$token}/sendMessage")
                ->setData([
                    'url' => "https://api.telegram.org/bot{$token}/sendMessage",
                    'http.request.method' => 'POST',
                ])
        );

        $transaction = Event::createTransaction();
        $transaction->setSpans([$span]);

        $scrubbed = SentryTelegramScrubber::scrubTransaction($transaction);
        $scrubbedSpan = $scrubbed->getSpans()[0];

        $this->assertSame('POST https://api.telegram.org/bot[REDACTED]/sendMessage', $scrubbedSpan->getDescription());
        $this->assertSame('https://api.telegram.org/bot[REDACTED]/sendMessage', $scrubbedSpan->getData('url'));
        $this->assertSame('POST', $scrubbedSpan->getData('http.request.method'));
    }

    public function test_sentry_config_wires_serializable_scrubbers_and_redacts_http_client_breadcrumbs(): void
    {
        $rawConfig = require base_path('config/sentry.php');

        // Must be var_export-safe (no closures) so `php artisan config:cache` succeeds.
        $exported = var_export($rawConfig, true);
        $this->assertIsString($exported);
        $this->assertSame([SentryTelegramScrubber::class, 'scrubBreadcrumb'], $rawConfig['before_breadcrumb']);
        $this->assertSame([SentryTelegramScrubber::class, 'scrubTransaction'], $rawConfig['before_send_transaction']);

        $options = new Options([
            'before_breadcrumb' => $rawConfig['before_breadcrumb'],
            'before_send_transaction' => $rawConfig['before_send_transaction'],
            'integrations' => [new Integration()],
        ]);

        $capturedEvents = [];
        $transport = new class($capturedEvents) implements TransportInterface {
            public function __construct(private array &$events) {}

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = (new ClientBuilder($options))->setTransport($transport)->getClient();
        $previousHub = SentrySdk::getCurrentHub();
        $hub = new Hub($client, new Scope());
        SentrySdk::setCurrentHub($hub);

        try {
            $token = '777888999:AAH_live-Http_Token_abc';
            $url = "https://api.telegram.org/bot{$token}/sendMessage";
            $event = new ResponseReceived(
                new HttpClientRequest(new Psr7Request('POST', $url)),
                new HttpClientResponse(new Psr7Response(200, [], '{"ok":true}'))
            );

            $integration = $this->app->make(HttpClientIntegration::class);
            $integration->handleResponseReceivedHandlerForBreadcrumb($event);

            $hub->captureMessage('after telegram call');

            $this->assertCount(1, $capturedEvents);
            $breadcrumbs = $capturedEvents[0]->getBreadcrumbs();
            $this->assertNotEmpty($breadcrumbs);
            $httpCrumb = end($breadcrumbs);
            $this->assertSame('https://api.telegram.org/bot[REDACTED]/sendMessage', $httpCrumb->getMetadata()['url']);
            $this->assertStringNotContainsString($token, json_encode($httpCrumb->getMetadata()));
        } finally {
            SentrySdk::setCurrentHub($previousHub);
        }
    }
}

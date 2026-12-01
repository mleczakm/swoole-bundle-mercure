<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Integration;

use Closure;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Client;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\SwooleHub;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Swoole\HubRequestHandler;
use SwooleBundle\Mercure\Swoole\SwooleBroadcaster;
use SwooleBundle\Mercure\Tests\Unit\Security\AuthorizerTest;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use Symfony\Component\Mercure\Update;
use Throwable;

use function json_encode;
use function microtime;
use function preg_replace;
use function rawurlencode;
use function str_contains;
use function strlen;
use function substr_count;
use function Swoole\Coroutine\run;

use const SWOOLE_SOCK_TCP;

/**
 * Runs the handler behind a real (coroutine) Swoole HTTP server and talks raw HTTP to it,
 * so headers, chunked streaming, cookies and disconnects are the real thing.
 */
final class HubRequestHandlerTest extends TestCase
{
    private const string SECRET = 'a-very-long-secret-for-hmac-sha256-tokens!';

    public function testDelegatesOtherPaths(): void
    {
        $response = $this->scenario(static fn(int $port): string => self::request($port, "GET /other HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n"));

        self::assertStringContainsString('kernel', $response);
    }

    public function testPreflightOnlyGrantsConfiguredOrigin(): void
    {
        foreach (['https://client.example' => 204, 'https://other.example' => 405] as $origin => $expected) {
            $response = $this->scenario(static fn(int $port): string => self::request($port, "OPTIONS /.well-known/mercure HTTP/1.1\r\nHost: t\r\nOrigin: {$origin}\r\nConnection: close\r\n\r\n"));
            self::assertStringStartsWith("HTTP/1.1 {$expected}", $response);
            if ($expected === 204) {
                self::assertStringContainsStringIgnoringCase("Access-Control-Allow-Origin: {$origin}", $response);
            } else {
                self::assertStringNotContainsStringIgnoringCase('Access-Control-Allow-Origin:', $response);
            }
        }
    }

    public function testRejectsSubscriptionWithoutTopic(): void
    {
        $response = $this->scenario(static fn(int $port): string => self::request($port, "GET /.well-known/mercure HTTP/1.1\r\nHost: t\r\n\r\n"));

        self::assertStringStartsWith('HTTP/1.1 400', $response);
    }

    public function testRejectsInvalidToken(): void
    {
        $response = $this->scenario(static fn(int $port): string => self::request(
            $port,
            "GET /.well-known/mercure?topic=%2Fa HTTP/1.1\r\nHost: t\r\nAuthorization: Bearer nope\r\n\r\n",
        ));

        self::assertStringStartsWith('HTTP/1.1 401', $response);
    }

    public function testStreamsPublicUpdates(): void
    {
        $stream = $this->scenario(static function (int $port, SwooleHub $hub): string {
            $client = self::open($port, 'GET /.well-known/mercure?topic=' . rawurlencode('/books/{id}') . " HTTP/1.1\r\nHost: t\r\n\r\n");
            $head = self::readUntil($client, ":\n\n");
            $hub->publish(new Update('/authors/1', 'not for me'));
            $hub->publish(new Update('/books/1', "line1\nline2", false, 'id-1', 'book'));

            return $head . self::readUntil($client, 'line2');
        });

        self::assertStringStartsWith('HTTP/1.1 200', $stream);
        self::assertStringContainsString('Content-Type: text/event-stream', $stream);
        self::assertStringContainsString("id: id-1\nevent: book\ndata: line1\ndata: line2\n\n", $stream);
        self::assertStringNotContainsString('not for me', $stream);
    }

    public function testPrivateUpdatesNeedAuthorizationCookie(): void
    {
        [$owner, $anonymous] = $this->scenario(static function (int $port, SwooleHub $hub): array {
            $token = AuthorizerTest::token(['subscribe' => ['/payments/1']]);
            $owner = self::open($port, "GET /.well-known/mercure?topic=%2Fpayments%2F1 HTTP/1.1\r\nHost: t\r\nCookie: mercureAuthorization={$token}\r\n\r\n");
            $anonymous = self::open($port, "GET /.well-known/mercure?topic=%2Fpayments%2F1 HTTP/1.1\r\nHost: t\r\n\r\n");
            self::readUntil($owner, ":\n\n");
            self::readUntil($anonymous, ":\n\n");

            $hub->publish(new Update('/payments/1', 'secret', true));
            $hub->publish(new Update('/payments/1', 'public'));

            return [self::readUntil($owner, 'public'), self::readUntil($anonymous, 'public')];
        });

        self::assertStringContainsString('data: secret', $owner);
        self::assertStringNotContainsString('data: secret', $anonymous);
        self::assertStringContainsString('data: public', $anonymous);
    }

    public function testReplaysAfterLastEventId(): void
    {
        $stream = $this->scenario(static function (int $port, SwooleHub $hub): string {
            $hub->publish(new Update('/a', 'first', false, 'e1'));
            $hub->publish(new Update('/a', 'second', false, 'e2'));

            $client = self::open($port, "GET /.well-known/mercure?topic=%2Fa HTTP/1.1\r\nHost: t\r\nLast-Event-ID: e1\r\n\r\n");

            return self::readUntil($client, 'second');
        });

        self::assertStringContainsStringIgnoringCase('Last-Event-ID: e2', $stream);
        self::assertStringContainsString('data: second', $stream);
        self::assertStringNotContainsString('data: first', $stream);
    }

    public function testSendsHeartbeats(): void
    {
        $stream = $this->scenario(static function (int $port): string {
            $client = self::open($port, "GET /.well-known/mercure?topic=%2Fa HTTP/1.1\r\nHost: t\r\n\r\n");
            $first = self::readUntil($client, ":\n\n");

            return $first . self::readUntil($client, ":\n\n");
        }, heartbeat: 0.05);

        self::assertGreaterThanOrEqual(2, substr_count($stream, ":\n\n"));
    }

    public function testPublishEndpoint(): void
    {
        [$ok, $forbidden, $broker] = $this->scenario(static function (int $port, SwooleHub $hub, Broker $broker): array {
            $token = AuthorizerTest::token(['publish' => ['/books/{id}']]);
            $post = static function (string $body) use ($port, $token): string {
                return self::request($port, "POST /.well-known/mercure HTTP/1.1\r\nHost: t\r\nAuthorization: Bearer {$token}\r\n"
                    . "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
            };

            return [
                $post('topic=%2Fbooks%2F1&data=hello&id=p1&private=on'),
                $post('topic=%2Fauthors%2F1&data=hello'),
                $broker,
            ];
        }, publishEndpoint: true);

        self::assertStringStartsWith('HTTP/1.1 200', $ok);
        self::assertStringEndsWith('p1', $ok);
        self::assertStringStartsWith('HTTP/1.1 403', $forbidden);
        self::assertSame('p1', $broker->lastEventId(), 'the forbidden update was not published');
    }

    public function testPublishEndpointIsOffByDefault(): void
    {
        $response = $this->scenario(static fn(int $port): string => self::request(
            $port,
            "POST /.well-known/mercure HTTP/1.1\r\nHost: t\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        ));

        self::assertStringStartsWith('HTTP/1.1 405', $response);
    }

    /**
     * @template T
     *
     * @param Closure(int, SwooleHub, Broker): T $test
     *
     * @return T
     */
    private function scenario(Closure $test, float $heartbeat = 5, bool $publishEndpoint = false): mixed
    {
        $result = null;
        $failure = null;

        run(static function () use ($test, $heartbeat, $publishEndpoint, &$result, &$failure): void {
            $broker = new Broker();
            $broadcaster = new SwooleBroadcaster($broker);
            $handler = new HubRequestHandler(
                new class implements RequestHandler {
                    public function handle(Request $request, Response $response): void
                    {
                        $response->end('kernel');
                    }
                },
                $broker,
                $broadcaster,
                new Authorizer(self::SECRET),
                publishEndpoint: $publishEndpoint,
                heartbeatSeconds: $heartbeat,
                allowedOrigins: ['https://client.example'],
            );

            $server = new Server('127.0.0.1', 0);
            $server->handle('/', static fn(Request $request, Response $response) => $handler->handle($request, $response));
            Coroutine::create(static fn() => $server->start());

            try {
                $result = $test($server->port, new SwooleHub($broadcaster, '/.well-known/mercure'), $broker);
            } catch (Throwable $e) {
                $failure = $e;
            } finally {
                $broker->closeAll();
                $server->shutdown();
            }
        });

        if ($failure !== null) {
            throw $failure;
        }

        /** @var T $result */
        return $result;
    }

    private static function open(int $port, string $request): Client
    {
        $client = new Client(SWOOLE_SOCK_TCP);
        self::assertTrue($client->connect('127.0.0.1', $port, 1));
        $client->send($request);

        return $client;
    }

    private static function request(int $port, string $request): string
    {
        $client = self::open($port, $request);
        $response = self::readUntil($client, "\r\n\r\n");
        // Read the rest of a short, non-streamed body.
        $more = $client->recv(0.2);
        $client->close();

        return $response . ($more === false ? '' : $more);
    }

    /**
     * Reads (dechunking loosely: chunk-size lines are left in) until the needle appears.
     */
    private static function readUntil(Client $client, string $needle, float $timeout = 2): string
    {
        $buffer = '';
        $deadline = microtime(true) + $timeout;

        while (!str_contains($buffer, $needle)) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                self::fail('Timed out waiting for ' . json_encode($needle) . ', got ' . json_encode($buffer));
            }

            $chunk = $client->recv($remaining);
            if ($chunk === '' || $chunk === false) {
                self::fail('Connection closed while waiting for ' . json_encode($needle) . ', got ' . json_encode($buffer));
            }

            $buffer .= self::dechunk($chunk);
        }

        return $buffer;
    }

    /**
     * Strips HTTP chunk-size lines so assertions can look at the event stream as sent.
     */
    private static function dechunk(string $raw): string
    {
        return (string) preg_replace('/\r\n[0-9a-f]+\r\n|^[0-9a-f]+\r\n/m', '', $raw);
    }
}

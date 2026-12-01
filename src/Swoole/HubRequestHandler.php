<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\Subscriber;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Security\Claims;
use SwooleBundle\Mercure\Security\InvalidToken;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use Throwable;

use function array_values;
use function ctype_digit;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;
use function strtoupper;
use function substr;

/**
 * Serves the hub endpoint ahead of the Symfony kernel; every other request is passed on.
 *
 * Subscriptions are long-lived, so they must not run inside the kernel: a request coroutine
 * there holds its pooled services (entity managers, connections) for its whole lifetime, and
 * a handful of open tabs would starve the pools. Here a subscription costs one coroutine and
 * one bounded channel.
 */
final readonly class HubRequestHandler implements RequestHandler
{
    private LoggerInterface $logger;

    /**
     * @param list<string> $allowedOrigins exact origins allowed to read the stream with credentials
     * @param positive-int $subscriberCapacity
     */
    public function __construct(
        private RequestHandler $decorated,
        private Broker $broker,
        private Broadcaster $broadcaster,
        private Authorizer $authorizer,
        private string $path = '/.well-known/mercure',
        private bool $allowAnonymous = true,
        private bool $publishEndpoint = false,
        private string $cookieName = 'mercureAuthorization',
        private int|float $heartbeatSeconds = 15,
        private int $subscriberCapacity = 64,
        ?LoggerInterface $logger = null,
        private array $allowedOrigins = [],
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function handle(Request $request, Response $response): void
    {
        $server = is_array($request->server) ? $request->server : [];
        $uri = $server['request_uri'] ?? '/';

        if ($uri !== $this->path) {
            $this->decorated->handle($request, $response);

            return;
        }

        $origin = $request->header['origin'] ?? null;
        if ($this->allowedOrigins !== []) {
            $response->header('Vary', 'Origin');
        }
        if (is_string($origin) && in_array($origin, $this->allowedOrigins, true)) {
            $response->header('Access-Control-Allow-Origin', $origin);
            $response->header('Access-Control-Allow-Credentials', 'true');
            $response->header('Access-Control-Expose-Headers', 'Last-Event-ID');
            if (($server['request_method'] ?? '') === 'OPTIONS') {
                $response->header('Access-Control-Allow-Methods', $this->publishEndpoint ? 'GET, POST' : 'GET');
                $response->header('Access-Control-Allow-Headers', 'Authorization, Content-Type, Last-Event-ID');
                $response->status(204);
                $response->end();

                return;
            }
        }

        try {
            match (strtoupper((string) ($server['request_method'] ?? 'GET'))) {
                'GET' => $this->subscribe($request, $response, QueryString::parse((string) ($server['query_string'] ?? ''))),
                'POST' => $this->publishEndpoint
                    ? $this->publish($request, $response)
                    : $this->reply($response, 405, 'Method Not Allowed', ['Allow' => 'GET']),
                default => $this->reply($response, 405, 'Method Not Allowed', [
                    'Allow' => $this->publishEndpoint ? 'GET, POST' : 'GET',
                ]),
            };
        } catch (Throwable $e) {
            $this->logger->error('Mercure hub request failed.', ['exception' => $e]);
            if ($response->isWritable()) {
                $this->reply($response, 500, 'Internal Server Error');
            }
        }
    }

    /**
     * @param array<string, list<string>> $query
     */
    private function subscribe(Request $request, Response $response, array $query): void
    {
        $topics = array_values($query['topic'] ?? []);
        if ($topics === []) {
            $this->reply($response, 400, 'Missing "topic" parameter.');

            return;
        }

        $token = $this->token($request, $query);
        $claims = null;
        if ($token !== null) {
            try {
                $claims = $this->authorizer->authorize($token);
            } catch (InvalidToken) {
                $this->reply($response, 401, 'Unauthorized');

                return;
            }
        } elseif (!$this->allowAnonymous) {
            $this->reply($response, 401, 'Unauthorized');

            return;
        }

        $headers = is_array($request->header) ? $request->header : [];
        $lastEventId = $headers['last-event-id'] ?? $query['lastEventID'][0] ?? $query['Last-Event-ID'][0] ?? null;
        $replay = is_string($lastEventId) && $lastEventId !== '' ? $this->broker->since($lastEventId) ?? [] : [];

        $response->status(200);
        $response->header('Content-Type', 'text/event-stream');
        $response->header('Cache-Control', 'private, no-cache, no-store, must-revalidate, max-age=0');
        $response->header('X-Accel-Buffering', 'no');
        $lastKnown = $this->broker->lastEventId();
        if ($lastKnown !== null) {
            $response->header('Last-Event-ID', $lastKnown);
        }

        $subscriber = new Subscriber($topics, $claims?->subscribe, $this->subscriberCapacity);
        (new SubscriptionStream($this->broker, $this->heartbeatSeconds))
            ->run($subscriber, new ResponseEventSink($response), $replay);
    }

    private function publish(Request $request, Response $response): void
    {
        $token = $this->token($request, []);
        if ($token === null) {
            $this->reply($response, 401, 'Unauthorized');

            return;
        }

        try {
            $claims = $this->authorizer->authorize($token);
        } catch (InvalidToken) {
            $this->reply($response, 401, 'Unauthorized');

            return;
        }

        $body = $request->rawContent();
        $form = QueryString::parse(is_string($body) ? $body : '');
        $topics = array_values($form['topic'] ?? []);
        if ($topics === []) {
            $this->reply($response, 400, 'Missing "topic" parameter.');

            return;
        }

        if (!$this->mayPublish($claims, $topics)) {
            $this->reply($response, 403, 'Forbidden');

            return;
        }

        $retry = $form['retry'][0] ?? null;
        $message = new Message(
            ($form['id'][0] ?? '') !== '' ? $form['id'][0] : Message::generateId(),
            $topics,
            $form['data'][0] ?? '',
            isset($form['private'][0]),
            ($form['type'][0] ?? '') !== '' ? $form['type'][0] : null,
            $retry !== null && ctype_digit($retry) ? (int) $retry : null,
        );

        $this->broadcaster->broadcast($message);
        $this->reply($response, 200, $message->id);
    }

    /**
     * @param non-empty-list<string> $topics
     */
    private function mayPublish(Claims $claims, array $topics): bool
    {
        $matcher = $this->broker->matcher();
        foreach ($topics as $topic) {
            if (!$matcher->matchesAny([$topic], $claims->publish)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Authorization header first, then the authorization cookie, then the "authorization" query
     * parameter (for clients that can set neither, e.g. a cross-origin EventSource).
     *
     * @param array<string, list<string>> $query
     */
    private function token(Request $request, array $query): ?string
    {
        $headers = is_array($request->header) ? $request->header : [];
        $header = $headers['authorization'] ?? null;
        if (is_string($header) && str_starts_with($header, 'Bearer ')) {
            $token = substr($header, 7);

            return $token !== '' ? $token : null;
        }

        $cookies = is_array($request->cookie) ? $request->cookie : [];
        $cookie = $cookies[$this->cookieName] ?? null;
        if (is_string($cookie) && $cookie !== '') {
            return $cookie;
        }

        $param = $query['authorization'][0] ?? null;

        return $param !== null && $param !== '' ? $param : null;
    }

    /**
     * @param array<string, string> $headers
     */
    private function reply(Response $response, int $status, string $body, array $headers = []): void
    {
        $response->status($status);
        $response->header('Content-Type', 'text/plain; charset=utf-8');
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }
        $response->end($body);
    }
}

<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\ProtocolV1;
use SwooleBundle\Mercure\Hub\Subscriber;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Security\Claims;
use SwooleBundle\Mercure\Security\InvalidToken;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use Throwable;

use function array_values;
use function ctype_digit;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function preg_match;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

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
        private ?ProtocolV1 $protocolV1 = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function handle(Request $request, Response $response): void
    {
        $server = is_array($request->server) ? $request->server : [];
        $uri = $server['request_uri'] ?? '/';

        $metadata = $this->protocolV1 !== null && $uri === ProtocolV1::METADATA_PATH_PREFIX . $this->path;
        if (!$metadata && $uri !== $this->path) {
            $this->decorated->handle($request, $response);

            return;
        }

        $method = strtoupper((string) ($server['request_method'] ?? 'GET'));
        $allow = !$metadata && $this->publishEndpoint ? 'GET, POST' : 'GET';
        $origin = $request->header['origin'] ?? null;
        if ($this->allowedOrigins !== []) {
            $response->header('Vary', 'Origin');
        }
        if (is_string($origin) && in_array($origin, $this->allowedOrigins, true)) {
            $response->header('Access-Control-Allow-Origin', $origin);
            $response->header('Access-Control-Allow-Credentials', 'true');
            $response->header('Access-Control-Expose-Headers', 'Last-Event-ID, Mercure-Last-Event-ID, WWW-Authenticate');
            if ($method === 'OPTIONS') {
                $response->header('Access-Control-Allow-Methods', $allow);
                $response->header('Access-Control-Allow-Headers', 'Authorization, Content-Type, Last-Event-ID');
                $response->status(204);
                $response->end();

                return;
            }
        }

        try {
            if ($metadata) {
                if ($method === 'GET') {
                    $this->metadata($response);
                } else {
                    $this->reply($response, 405, 'Method Not Allowed', ['Allow' => $allow]);
                }

                return;
            }

            match ($method) {
                'GET' => $this->subscribe($request, $response, QueryString::parse((string) ($server['query_string'] ?? ''))),
                'POST' => $this->publishEndpoint
                    ? $this->publish($request, $response)
                    : $this->reply($response, 405, 'Method Not Allowed', ['Allow' => 'GET']),
                default => $this->reply($response, 405, 'Method Not Allowed', [
                    'Allow' => $allow,
                ]),
            };
        } catch (Throwable $e) {
            $this->logger->error('Mercure hub request failed.', ['exception' => $e]);
            if ($response->isWritable()) {
                $this->reply($response, 500, 'Internal Server Error');
            }
        }
    }

    private function metadata(Response $response): void
    {
        $response->header('Content-Type', 'application/json');
        $response->end(json_encode([
            'resource' => $this->protocolV1?->resource,
            'authorization_details_types_supported' => [ProtocolV1::AUTHORIZATION_DETAIL],
            'bearer_methods_supported' => ['header'],
            'mercure_cookie' => $this->cookieName,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<array-key, list<string>> $query
     */
    private function subscribe(Request $request, Response $response, array $query): void
    {
        try {
            $topics = $this->protocolV1?->subscription($query) ?? array_values($query['topic'] ?? []);
        } catch (InvalidArgumentException $exception) {
            $this->reply($response, 400, $exception->getMessage());

            return;
        }
        if ($topics === []) {
            $this->reply($response, 400, 'Missing "topic" parameter.');

            return;
        }

        $claims = $this->claims($request, $response, $query, $this->allowAnonymous);
        if ($claims === false) {
            return;
        }

        $headers = is_array($request->header) ? $request->header : [];
        // Symfony Mercure 0.10 still uses the two legacy spellings in its Twig helper.
        $queryCursor = ($this->protocolV1 === null ? null : ($query['last_event_id'][0] ?? null))
            ?? $query['lastEventID'][0] ?? $query['Last-Event-ID'][0] ?? null;
        $cursor = $headers['last-event-id'] ?? $queryCursor;

        $response->status(200);
        $response->header('Content-Type', 'text/event-stream');
        $response->header('Cache-Control', 'private, no-cache, no-store, must-revalidate, max-age=0');
        $response->header('X-Accel-Buffering', 'no');

        $subscriber = new Subscriber($topics, $claims?->subscribe, $this->subscriberCapacity, $claims?->expiresAt);
        (new SubscriptionStream($this->broker, $this->heartbeatSeconds))
            ->run($subscriber, new ResponseEventSink($response), function () use ($cursor, $response, $subscriber): array {
                if ($this->protocolV1 !== null && $cursor === null) {
                    return [];
                }
                [$replay, $lastKnown] = $this->broker->replay($cursor, $this->protocolV1 !== null && $cursor === 'earliest');
                if ($this->protocolV1 !== null) {
                    $previous = $replay === null ? 'earliest' : ($cursor ?? 'earliest');
                    if ($previous !== 'earliest') {
                        foreach ($replay ?? [] as $message) {
                            if ($subscriber->canReceive($message, $this->broker->matcher())) {
                                break;
                            }
                            $previous = $message->id;
                        }
                    }
                    $response->header('Mercure-Last-Event-ID', $previous);
                } elseif ($lastKnown !== null) {
                    $response->header('Last-Event-ID', $lastKnown);
                }

                return $replay ?? [];
            });
    }

    private function publish(Request $request, Response $response): void
    {
        $body = $request->rawContent();
        if ($this->protocolV1 !== null) {
            $contentType = $request->header['content-type'] ?? '';
            if (strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/x-www-form-urlencoded') {
                $this->reply($response, 415, 'Unsupported Media Type');

                return;
            }
        }

        $form = QueryString::parse(is_string($body) ? $body : '');
        $topics = array_values($form['topic'] ?? []);
        if ($topics === []) {
            $this->reply($response, 400, 'Missing "topic" parameter.');

            return;
        }

        $retry = $form['retry'][0] ?? null;
        if ($this->protocolV1 !== null && (($retry !== null && !ctype_digit($retry)) || ($form['id'][0] ?? null) === '')) {
            $this->reply($response, 400, 'Invalid Mercure publication.');

            return;
        }
        $message = new Message(
            ($form['id'][0] ?? '') !== '' ? $form['id'][0] : Message::generateId(),
            $topics,
            $form['data'][0] ?? '',
            isset($form['private'][0]),
            ($form['type'][0] ?? '') !== '' ? $form['type'][0] : null,
            $retry !== null && ctype_digit($retry) ? (int) $retry : null,
        );

        try {
            $this->protocolV1?->validatePublication($message);
        } catch (InvalidArgumentException $exception) {
            $this->reply($response, 400, $exception->getMessage());

            return;
        }

        $query = $this->protocolV1 === null ? [] : QueryString::parse($request->server['query_string'] ?? '');
        $claims = $this->claims($request, $response, $query, false);
        if (!$claims instanceof Claims) {
            return;
        }
        if (!$this->mayPublish($claims, $topics)) {
            $this->authorizationError($response, 403, 'Forbidden', 'insufficient_scope');

            return;
        }

        $this->broadcaster->broadcast($message);
        $this->reply($response, 200, $message->id);
    }

    /** @param array<array-key, list<string>> $query */
    private function claims(Request $request, Response $response, array $query, bool $anonymous): Claims|false|null
    {
        try {
            $token = $this->token($request, $query);
        } catch (InvalidArgumentException) {
            $this->authorizationError($response, 400, 'Bad Request', 'invalid_request');

            return false;
        }
        if ($token === null) {
            if ($anonymous) {
                return null;
            }
            $this->authorizationError($response, 401, 'Unauthorized');

            return false;
        }
        try {
            return $this->authorizer->authorize($token);
        } catch (InvalidToken) {
            $this->authorizationError($response, 401, 'Unauthorized', 'invalid_token');

            return false;
        }
    }

    private function authorizationError(Response $response, int $status, string $body, ?string $error = null): void
    {
        $challenge = $error === null ? 'Bearer' : 'Bearer error="' . $error . '"';
        if ($this->protocolV1 !== null) {
            $challenge .= ($error === null ? ' ' : ', ') . 'resource_metadata="' . $this->protocolV1->metadataUrl() . '"';
        }
        $this->reply($response, $status, $body, $this->protocolV1 === null ? [] : ['WWW-Authenticate' => $challenge]);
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
     * @param array<array-key, list<string>> $query
     */
    private function token(Request $request, array $query): ?string
    {
        $headers = is_array($request->header) ? $request->header : [];
        $header = $headers['authorization'] ?? null;
        if ($this->protocolV1 !== null) {
            if (isset($query['access_token']) || isset($query['authorization'])) {
                throw new InvalidArgumentException('Mercure 1.0 does not accept tokens in query parameters.');
            }
            if ($header !== null) {
                if (!is_string($header) || preg_match('/^Bearer +([^\s,]+)$/iD', $header, $parts) !== 1) {
                    throw new InvalidArgumentException('Invalid Authorization header.');
                }

                return $parts[1];
            }
        }
        if (is_string($header) && str_starts_with($header, 'Bearer ')) {
            $token = substr($header, 7);

            return $token !== '' ? $token : null;
        }

        $cookies = is_array($request->cookie) ? $request->cookie : [];
        $cookie = $cookies[$this->cookieName] ?? null;
        if (is_string($cookie) && $cookie !== '') {
            if ($this->protocolV1 !== null && ($request->server['request_method'] ?? '') === 'POST'
                && !$this->protocolV1->sameOrigin($headers['origin'] ?? $headers['referer'] ?? '')) {
                throw new InvalidArgumentException('Cookie-authenticated publication requires a same-origin request.');
            }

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

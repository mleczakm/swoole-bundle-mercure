# swoole-bundle-mercure

An embedded [Mercure](https://mercure.rocks) hub for Symfony applications served by
[swoole-bundle](https://github.com/swoole-bundle/swoole-bundle). Server-Sent Events subscribers are
held by the Swoole HTTP workers themselves, and `HubInterface::publish()` is an in-process call:
no separate hub to deploy, no HTTP round-trip and no publisher JWT for your own updates.

Requires PHP 8.3+, ext-swoole, Symfony 7.4/8.x, swoole-bundle with coroutines enabled, and
`symfony/mercure` 0.10+.

## Why not a controller returning a StreamedResponse?

In coroutine mode every request coroutine of the Symfony kernel takes its own instances of
pooled services (entity managers, DBAL connections, ...). An SSE connection lives for minutes,
so a handful of open tabs would hold the pools and starve normal requests. This bundle serves the
hub endpoint as a swoole-bundle `RequestHandler` decorator *outside* the kernel: a subscription is
one coroutine and one bounded channel, nothing else.

## Install

```bash
composer require mleczakm/swoole-bundle-mercure
```

```php
// config/bundles.php
SwooleBundle\Mercure\SwooleBundleMercureBundle::class => ['all' => true],
```

```yaml
# config/packages/swoole_bundle_mercure.yaml
swoole_bundle_mercure:
    enabled: true
    path: /.well-known/mercure          # default
    jwt:
        secret: '%env(MERCURE_JWT_SECRET)%'   # verifies subscriber (and publisher) JWTs
        algorithm: hmac.sha256           # hmac.sha256 | hmac.sha384 | hmac.sha512
    allowed_origins: []                  # exact additional browser origins allowed to use credentials
    anonymous: true                      # subscribers without a JWT get public updates only
    heartbeat: 15                        # seconds between keep-alive comments
    history_size: 100                    # per-worker replay buffer for Last-Event-ID
    subscriber_buffer: 64                # queued updates before a slow client is dropped
    publish_endpoint: false              # accept POSTed updates (publisher JWT) from other processes
```

### With symfony/mercure-bundle (recommended)

Keep your `mercure:` configuration (mercure-bundle 0.7+) with `protocol_version: '0.x'`; every hub
it registers is replaced with the embedded one, keeping its `public_url`, JWT factory and cookie name.
The Twig `mercure()` helper, the authorization cookie, `Discovery` and the Messenger `Update`
handler all keep working:

```yaml
mercure:
    hubs:
        default:
            url: 'http://localhost/.well-known/mercure'   # unused, publish() is in-process
            public_url: /.well-known/mercure                # same origin: no CORS, cookies just work
            protocol_version: '0.x'                         # the protocol the embedded hub speaks
            jwt:
                secret: '%env(MERCURE_JWT_SECRET)%'
                publish: '*'
```

For HMAC, use the same secret in both configurations. For RSA, configure the publisher with its private signing key and the embedded verifier with the PEM public key in `jwt.secret`. Both sides must select the same algorithm (`rsa.sha256`, `rsa.sha384`, or `rsa.sha512`). When HTTP publishing is disabled, keep `url` a literal: it is never called, and an
`%env()%` used only there makes Symfony fail with "Environment variables ... are never used". Without mercure-bundle, `HubInterface` is aliased to
the embedded `SwooleHub`.

## Publish and subscribe

```php
$hub->publish(new Update('/payments/'.$payment->getId(), '{"status":"paid"}', private: true));
```

```twig
<div data-hub="{{ mercure('/payments/' ~ payment.id, {subscribe: '/payments/' ~ payment.id}) }}">
```

```js
const source = new EventSource(element.dataset.hub);
source.onmessage = (event) => { /* ... */ };
```

Topic selectors may be `*`, exact topics or RFC 6570 URI templates (`/books/{id}`). Private
updates reach a subscriber only when its JWT (`Authorization: Bearer`, the `mercureAuthorization`
cookie, or the `authorization` query parameter) lists a matching selector under
`mercure.subscribe`.

## How it works

- **Workers:** the publishing HTTP worker dispatches to its own subscribers and pipes the update to
  every other HTTP worker with `Server::sendMessage()`. Updates published from task workers
  (Messenger on `swoole://task`) are piped to all HTTP workers. Each worker keeps the full history.
- **Lifecycle:** the pipe callback is registered by a server configurator before fork; on worker
  stop/exit every stream is closed so a reload never waits for `max_wait_time`.
- **Back-pressure:** each subscriber has a bounded queue; a client that cannot keep up is
  disconnected and catches up through `Last-Event-ID` when EventSource reconnects.
- **Heartbeat:** an idle stream gets a `:` comment every `heartbeat` seconds, which keeps proxies
  from timing it out and detects vanished clients. Responses carry `X-Accel-Buffering: no`.

## Protocol support

- Legacy (pre-1.0) Mercure protocol: `topic` query parameters, the `mercure` JWT claim, the
  `mercureAuthorization` cookie. The 1.0 protocol (`match` parameters, `authorization_details`)
  is not implemented yet.
- No subscriptions API or subscription events.

## Deployment

- For restart-safe replay, set `history_path` to a writable SQLite file on a persistent volume and install `pdo_sqlite`. All workers read the same bounded history. A cursor older than the retention window requires an application refresh.
- To publish from cron or CLI, enable `publish_endpoint` and set the mercure-bundle `url` to the reachable internal hub URL. The same `HubInterface::publish()` call then uses the configured publisher JWT and HTTP client outside Swoole workers.
- Updates are delivered when `publish()` is called. Publish after your transaction commits (e.g.
  from a message dispatched with `DispatchAfterCurrentBusStamp`) so subscribers that re-fetch see
  the new state.

## Running tests

Run `composer test`. The launcher unloads Xdebug for the test process automatically, including when Xdebug is installed with its mode set to off.

## License

MIT

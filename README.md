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

Use the same secret in both configurations. Keep `url` a literal: it is never called, and an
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

## Limitations

- Legacy (pre-1.0) Mercure protocol: `topic` query parameters, the `mercure` JWT claim, the
  `mercureAuthorization` cookie. The 1.0 protocol (`match` parameters, `authorization_details`)
  is not implemented yet.
- HMAC-signed JWTs only. No subscriptions API, no subscription events, no CORS handling (serve the
  hub on the application's origin).
- History lives in memory and is lost on restart. An unknown `Last-Event-ID` replays nothing.
- `publish()` outside the server process (a console command, cron) reaches no subscriber: dispatch a
  Messenger message handled inside the server, or enable `publish_endpoint` and POST to the hub.
- Updates are delivered when `publish()` is called. Publish after your transaction commits (e.g.
  from a message dispatched with `DispatchAfterCurrentBusStamp`) so subscribers that re-fetch see
  the new state.
- Swoole and Xdebug together crash coroutine servers; run the test suite with Xdebug unloaded.

## License

MIT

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
    subscriber_buffer: 64                # queued updates before a slow client is dropped
    publish_endpoint: false              # accept POSTed updates (publisher JWT) from other processes
```

### With symfony/mercure-bundle (recommended)

Set the same protocol version in the embedded hub and in mercure-bundle 0.7+. The hub keeps the
public URL and JWT factory from mercure-bundle. Set custom cookie names in both configurations.
The Twig `mercure()` helper, the authorization cookie, `Discovery` and the Messenger `Update`
handler all keep working:

```yaml
mercure:
    hubs:
        default:
            url: 'http://localhost/.well-known/mercure'   # unused, publish() is in-process
            public_url: /.well-known/mercure                # same origin: no CORS, cookies just work
            protocol_version: '0.x'                         # match swoole_bundle_mercure.protocol_version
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

Legacy topic selectors may be `*`, exact topics or RFC 6570 URI templates (`/books/{id}`). Private
updates in legacy mode reach a subscriber only when its JWT (`Authorization: Bearer`, the `mercureAuthorization`
cookie, or the `authorization` query parameter) lists a matching selector under
`mercure.subscribe`.

## How it works

- **Workers:** the publishing HTTP worker dispatches to its own subscribers and pipes the update to
  every other HTTP worker with `Server::sendMessage()`. Updates published from task workers
  (Messenger on `swoole://task`) are piped to all HTTP workers.
- **Lifecycle:** the pipe callback is registered by a server configurator before fork; on worker
  stop/exit every stream is closed so a reload never waits for `max_wait_time`.
- **Back-pressure:** each subscriber has a bounded queue; a client that cannot keep up is
  disconnected. Clients can request replay on reconnect when the application configures a history pool.
- **Heartbeat:** an idle stream gets a `:` comment every `heartbeat` seconds, which keeps proxies
  from timing it out and detects vanished clients. Responses carry `X-Accel-Buffering: no`.

## Mercure 1.0

To switch from legacy mode, set `protocol_version: '1.0'` on both the embedded hub and the
mercure-bundle hub. Use the same HTTPS URL for the embedded hub's `resource` and the Symfony
hub's `public_url`. The hub uses it as the token audience and as the base for relative URL patterns.
Serve the endpoint through HTTPS, including when a reverse proxy terminates TLS. Plain HTTP is
accepted only for `localhost`, `127.0.0.1`, `[::1]` and `*.localhost` resources, so development
servers and test suites can use 1.0 mode too (name the cookie without the `__Secure-` prefix there:
browsers drop prefixed cookies over HTTP, so set `cookie_name: mercure_access_token` on both hubs).

```yaml
swoole_bundle_mercure:
    enabled: true
    protocol_version: '1.0'
    resource: 'https://app.example/.well-known/mercure'
    jwt:
        secret: '%env(MERCURE_JWT_SECRET)%'
        issuer: 'https://app.example'
        algorithm: hmac.sha256

mercure:
    hubs:
        default:
            url: 'https://app.example/.well-known/mercure'
            public_url: 'https://app.example/.well-known/mercure'
            protocol_version: '1.0'
            jwt:
                secret: '%env(MERCURE_JWT_SECRET)%'
                claims:
                    iss: 'https://app.example'
                    sub: 'application'
                    client_id: 'application'
```

With Mercure 1.0, use `match` or `match_exact` for exact subscriptions and `match_urlpattern`
for WHATWG URL Patterns such as `/books/:id`. The hub accepts `*` for all topics and rejects
regular expression groups in URL Patterns. OAuth access tokens use a trusted key, an explicit
algorithm, the configured issuer and audience, an expiry, and `authorization_details` grants.
Clients can use a Bearer header or the `__Secure-mercure_access_token` cookie. The hub closes
authorized streams at token expiry. Cookie-authenticated POST requests require a same-origin
`Origin` or `Referer` header.

The hub serves OAuth protected resource metadata at
`/.well-known/oauth-protected-resource/.well-known/mercure` for the default path. Verify RSA and
ECDSA tokens with the PEM public key in `jwt.secret`. EdDSA verification uses a base64-encoded
Ed25519 public key and `jwt.algorithm: eddsa`.

This implementation covers subscriptions, publication, authorization, metadata and replay.
The optional active-subscriptions API and its lifecycle events are outside the current feature set.

## Optional replay through a Symfony cache pool

Live delivery works by default with no stored event history. To enable replay, supply a dedicated
PSR-6 pool and a Symfony Lock factory owned by the application.

```yaml
swoole_bundle_mercure:
    history_pool: cache.mercure_history
    history_lock_factory: lock.factory
    history_size: 100
```

Configure `cache.mercure_history` as a Symfony cache pool and use a lock backend shared by all
processes that write to it. A Redis pool and a Redis-backed lock are suitable when several hosts
share history. Replay across restarts depends on the configured pool's persistence and expiry.
Set `history_size: 0` to disable replay.

In Mercure 1.0, clients send `Last-Event-ID` or `last_event_id` and can read the replay position
from `Mercure-Last-Event-ID`. A missing cursor in the cache yields `earliest`, which lets clients
detect that they need to fetch their current resource state.

## Deployment

- To publish from cron or CLI, enable `publish_endpoint` and set the mercure-bundle `url` to the reachable internal hub URL. The same `HubInterface::publish()` call then uses the configured publisher JWT and HTTP client outside Swoole workers.
- Updates are delivered when `publish()` is called. Publish after your transaction commits (e.g.
  from a message dispatched with `DispatchAfterCurrentBusStamp`) so subscribers that re-fetch see
  the new state.

## Running tests

Run `composer test`. The launcher unloads Xdebug for the test process automatically, including when Xdebug is installed with its mode set to off.

## License

MIT

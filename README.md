# Swoole Bundle Mercure

Serve real-time updates from your Symfony application with an embedded
[Mercure](https://mercure.rocks) hub. Publish an order status change from PHP and
a browser receives it over Server-Sent Events (SSE). The hub runs in
[swoole-bundle](https://github.com/symfony-swoole/swoole-bundle)'s HTTP workers,
so you can deploy the app and hub together.

Requires PHP 8.3 or newer, `ext-swoole`, Symfony 7.4 or 8.x,
`swoole-bundle/swoole-bundle` with coroutines enabled, and `symfony/mercure` 0.10+.

## Quick start with a public update

In a Symfony app already running on swoole-bundle, install the integration.

```bash
composer require mleczakm/swoole-bundle-mercure
```

Add the bundle to the array in `config/bundles.php`.

```php
SwooleBundle\Mercure\SwooleBundleMercureBundle::class => ['all' => true],
```

Add `config/packages/swoole_bundle_mercure.yaml`. Keep the coroutine setting in
your existing Swoole configuration if it is already set there.

```yaml
swoole:
    platform:
        coroutines:
            enabled: true

swoole_bundle_mercure:
    enabled: true
```

The embedded hub serves `/.well-known/mercure` and accepts public subscriptions
by default. If your app already uses Symfony MercureBundle, also follow the
[hub configuration below](#private-updates-and-symfony-mercurebundle).

Add this controller in `src/Controller/MercureDemoController.php`
with attribute routes enabled. The demo route is available only in the `dev`
environment and publishes a fixed sample payload.

```php
<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;

final class MercureDemoController extends AbstractController
{
    #[Route('/mercure-demo', methods: ['POST'], env: 'dev')]
    public function __invoke(HubInterface $hub): JsonResponse
    {
        $id = $hub->publish(new Update('/demo/orders/42', '{"status":"shipped"}'));

        return new JsonResponse(['id' => $id]);
    }
}
```

Start the server with `APP_ENV=dev php bin/console swoole:server:run --host=127.0.0.1 --port=9501`.
Open a subscription in one terminal and leave it running.

```bash
curl -N --get --data-urlencode 'topic=/demo/orders/42' \
  http://127.0.0.1:9501/.well-known/mercure
```

Publish from another terminal. The subscription should print
`data: {"status":"shipped"}`.

```bash
curl -X POST http://127.0.0.1:9501/mercure-demo
```

A page on the same origin can subscribe to that topic with the browser's
`EventSource` API.

```js
const url = new URL('/.well-known/mercure', window.location.origin);
url.searchParams.set('topic', '/demo/orders/42');

const source = new EventSource(url);
source.onmessage = ({ data }) => console.log(JSON.parse(data).status);
```

## Private updates and Symfony MercureBundle

Install `symfony/mercure-bundle` 0.7+ for its Twig `mercure()` helper,
authorization cookies, discovery links, and Messenger update handler. The embedded
hub reuses the configured public URL and JWT factory. The example uses Mercure
legacy mode (`0.x`) with a shared HMAC signing secret.

```yaml
swoole_bundle_mercure:
    enabled: true
    protocol_version: '0.x'
    jwt:
        secret: '%env(MERCURE_JWT_SECRET)%'

mercure:
    hubs:
        default:
            url: 'http://localhost:9501/.well-known/mercure'
            public_url: '/.well-known/mercure'
            protocol_version: '0.x'
            jwt:
                secret: '%env(MERCURE_JWT_SECRET)%'
                publish: '*'
```

Set `MERCURE_JWT_SECRET` to a random secret of at least 32 bytes. Keep `url`
literal when HTTP publishing is disabled (the default). Symfony can report an
unused environment variable if its only reference is in that setting. If you
use a custom cookie name, set it in both configurations.

In a controller or handler, publish with `private: true`.

```php
$hub->publish(new Update('/orders/42', '{"status":"shipped"}', private: true));
```

After checking that the current user can view the order, render the subscription
URL and authorize that topic with the Twig helper.

```twig
<div id="order-status"
     data-hub="{{ mercure('/orders/42', {subscribe: '/orders/42'}) }}"></div>
```

```js
const status = document.querySelector('#order-status');
const source = new EventSource(status.dataset.hub);
source.onmessage = ({ data }) => {
    status.textContent = JSON.parse(data).status;
};
```

In legacy mode, private updates require a JWT with a matching `mercure.subscribe`
selector. Selectors can be exact topics, URI templates such as `/orders/{id}`,
or `*`. Clients can send the JWT in a Bearer header, the `mercureAuthorization`
cookie, or the `authorization` query parameter. For legacy RSA signing, configure
Symfony with the private signing key and set the embedded hub's `jwt.secret` to
the PEM public key. Both use the same algorithm (`rsa.sha256`, `rsa.sha384`, or
`rsa.sha512`).

## How it runs

- `HubInterface::publish()` inside a Swoole worker uses the embedded hub in-process.
  Updates are forwarded to subscribers in other HTTP workers, including when a
  task worker publishes.
- The subscription endpoint runs outside the Symfony kernel so idle streams
  avoid occupying pooled application services. Worker shutdown closes streams.
- The default heartbeat sends an SSE comment every 15 seconds. Each subscriber
  gets a 64-update queue and is disconnected if it falls behind. Configure a
  history pool below to let clients request replay after reconnecting.
- Use `path` to change the endpoint, `anonymous: false` to require credentials,
  and `allowed_origins` to allow exact additional browser origins. Cross-origin
  browser subscriptions using cookies need `EventSource` with
  `{ withCredentials: true }`.

## Mercure 1.0

To switch from legacy mode, set `protocol_version: '1.0'` on both the embedded hub and the
mercure-bundle hub. Use the same HTTPS URL for the embedded hub's `resource` and the Symfony
hub's `public_url`. The hub uses it as the token audience and as the base for relative URL patterns.
Use HTTPS in production, including when a reverse proxy terminates TLS. For local
development, the resource may use plain HTTP on `localhost`, `127.0.0.1`, `[::1]`
or `*.localhost`. For HTTP development with cookies, set
`cookie_name: mercure_access_token` on both hubs.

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
- Publish after your database transaction commits so subscribers that fetch the resource see its new state.

## Running tests

Run `composer test`. The launcher unloads Xdebug for the test process automatically, including when Xdebug is installed with its mode set to off.

## License

MIT

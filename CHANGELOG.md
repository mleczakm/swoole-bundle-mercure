# Changelog

## 0.2.0

**Breaking:** replay no longer uses a per-worker in-memory buffer. `Last-Event-ID` replay now needs
`history_pool` and `history_lock_factory` (see the README); without them nothing is replayed.
`symfony/mercure` ^0.10 is required, and `symfony/lock`, `psr/cache` are new dependencies.

- Accept a plain-HTTP `resource` for loopback hosts (`localhost`, `127.0.0.1`, `[::1]`,
  `*.localhost`) so development servers and test suites can run Mercure 1.0 mode.
- Add Mercure 1.0 mode with OAuth access tokens, exact and URL Pattern matchers, protected resource metadata and replay cursors.
- Retain event history only when the application provides a PSR-6 pool and a Symfony Lock factory.
- Support credentialed CORS, asymmetric JWT verification, and HTTP publishing from CLI processes.
- Run integration tests with Xdebug unloaded through `composer test`.

## 0.1.1

- symfony/mercure-bundle integration targets 0.7+: hubs are recognised by their definition shape,
  keep their cookie name, and must be configured with `protocol_version: '0.x'` (compile-time
  error otherwise) instead of having their JWT factory rewritten.

## 0.1.0

First release: embedded Mercure hub (legacy protocol) served by the swoole-bundle HTTP workers.

- SSE subscriptions handled ahead of the Symfony kernel, with heartbeats, `Last-Event-ID` replay
  and per-subscriber back-pressure.
- Public and private updates; HMAC JWT authorization from header, cookie or query parameter.
- Exact, `*` and RFC 6570 URI template topic selectors.
- In-process `HubInterface` (`SwooleHub`); updates fanned out to every HTTP worker over the
  Swoole worker pipe, including updates published from task workers.
- symfony/mercure-bundle integration: its hubs are replaced and their JWT factories switched to
  the legacy protocol.
- Optional POST publish endpoint guarded by a publisher JWT.

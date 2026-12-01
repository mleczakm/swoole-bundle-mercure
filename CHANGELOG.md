# Changelog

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

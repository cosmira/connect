# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-12-27

Initial public release of the Connect SMTP receiver library.

### Added

- STARTTLS with TLS 1.2 and TLS 1.3, implicit TLS (SMTPS, RFC 8314), and
  certificate/key validation at construction time, including expiry and
  soon-expiry warnings through PSR-3 logging.
- SASL PLAIN and LOGIN over TLS with a shared, bounded `AuthLimiter`,
  injectable `AuthLimiterInterface`, per-peer and per-username throttling,
  and mandatory authentication when `authenticate` is configured on `Listener`.
- ESMTP extensions: `PIPELINING`, `SIZE`, `8BITMIME`, `SMTPUTF8`, and
  `ENHANCEDSTATUSCODES`, with strict parameter validation and UTF-8 envelope paths.
- Complete enhanced status codes on every reply, multiline `Reply` formatting,
  `HELP [topic]`, `EXPN` rejection, and HELO/EHLO hostname or address-literal
  validation.
- Graceful shutdown through `Listener::stop()`, SIGTERM/SIGINT handling when
  the `pcntl` extension is available, `421 4.3.2 Server shutting down` for
  active sessions, and bounded final-reply flushing.
- Optional PROXY protocol v1/v2 support restricted to configured
  `trustedProxies` CIDR ranges, with trusted client addresses used for peer
  limits, authentication keys, logging, and the `Received` trace.
- PSR-3 logging with structured context, lifecycle events through `onEvent`,
  and an in-memory `Metrics` snapshot covering connections, messages,
  recipients, authentication, and timeouts.
- `IncomingMessage` exposes `isTls()`, `authenticated()`, `authIdentity()`,
  normalized `clientHostname`, `protocol` (`SMTP`, `ESMTP`, `ESMTPS`,
  `ESMTPSA`, `UTF8SMTP`, `UTF8SMTPS`, or `UTF8SMTPSA`), `peerAddress`, and
  `receivedAt`.
- Deterministic seeded fuzz/property tests, PCOV/Xdebug coverage reporting,
  and integration tests using Postfix `smtp-source`, `swaks`, and Python
  `smtplib`.
- Cosmira Soda (`^3.0`) quality gates configured by `soda.php` and run as
  `vendor/bin/soda --no-ansi` locally and in CI for both the root library and
  the Laravel adapter.
- Optional `cosmira/connect-laravel` package in `packages/laravel` with
  publishable `config/connect.php`, `ConnectServiceProvider`, the
  `Cosmira\Connect\Laravel\Server\ConnectManager` configuration bridge,
  container-resolved message, recipient, and authentication handlers, a PSR-3
  logger bridge, and the `connect:serve` Artisan command with graceful shutdown.
- Scenario benchmark harness for `tls`, `auth`, `mime`, `soak`, and
  `multiprocess` workloads in `benchmarks/scenarios.py`, with Python harness
  tests.

### Changed

- Oversized messages now fail with `552 5.3.4` and close the connection
  instead of `421`; sending servers treat this as a permanent rejection rather
  than a retryable temporary failure.
- Commands buffered after the DATA terminator are processed with normal
  pipelining semantics; a pipelined `QUIT` after `.` receives its own `221`
  reply. Excess pipelined input is still closed with `421 4.7.0`.
- Public classes are organized into `Cosmira\Connect`,
  `Cosmira\Connect\Protocol`, `Cosmira\Connect\Commands`, and
  `Cosmira\Connect\Connections` namespaces.
- `IncomingMessage` renames `authenticatedIdentity` to `authIdentity` and adds
  the `protocol` and TLS/authentication accessors described above.
- `Configuration` option names are consistent and validated once at
  construction: `bufferBytes`, `maxPendingBytes`, `maxPerIp`, `tlsTimeout`,
  and `sessionTimeout`.
- `Configuration` accepts a PSR-3 logger, a custom `AuthLimiterInterface`,
  `trustedProxies`, `implicitTls`, and `onEvent` alongside existing settings.
- CI runs Pint as a hard gate, tests PHP 8.2 through 8.5, runs `composer
  audit`, `vendor/bin/soda --no-ansi` for the root library and Laravel adapter,
  coverage, benchmark harness tests, and optional interoperability checks.

### Fixed

- Strict CRLF line endings, dot transparency, data-line and command-line
  limits, and pre-terminator buffering prevent raw DATA from injecting commands
  or changing an already accepted delivery.
- DATA body lines sent in one write do not count toward the pipelined command
  limit, so large messages are accepted; excessive pipelined commands are still
  closed with `421 4.7.0`.
- STARTTLS discards buffered plaintext, rejects pipelined commands after the
  upgrade command, and requires a fresh EHLO before AUTH or mail submission.
- Callback and transport errors are logged without leaking credentials,
  exception messages, or stack traces that could contain AUTH input.
- Authentication limits are shared across reconnects, abandoned challenges,
  and usernames.
- `SMTPUTF8` sessions over TLS include the transport-security suffix in the
  protocol tag (`UTF8SMTPS`/`UTF8SMTPSA`) used by `IncomingMessage` and the
  `Received` trace.

[Unreleased]: https://github.com/cosmira/connect/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/cosmira/connect/releases/tag/v1.0.0

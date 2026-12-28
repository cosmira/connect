# Connect

A small, RFC-correct SMTP receiver library for PHP 8.2+. Connect owns the SMTP conversation, TLS, authentication, rate limits, and message buffering; your application owns users, storage, and MIME parsing. It runs on ReactPHP and fits any event-driven PHP process, with an optional Laravel adapter.

- ESMTP extensions: `PIPELINING`, `SIZE`, `8BITMIME`, `SMTPUTF8`, `ENHANCEDSTATUSCODES`.
- Transport security: STARTTLS and implicit TLS (SMTPS, RFC 8314) with TLS 1.2/1.3, certificate/key validation, and expiry checks.
- Authentication: SASL `PLAIN` and `LOGIN` over TLS, per-IP and per-username throttling, pluggable shared limiter.
- Operations: graceful shutdown on `SIGTERM`/`SIGINT`, PROXY protocol v1/v2 for trusted load balancers, PSR-3 logging, lifecycle events, and in-process metrics.
- Quality: PHPUnit suite with deterministic fuzz tests, optional Postfix/swaks/Python interop tests, Psalm, Pint, and Soda gates.

Documentation:

- [Security and authentication](docs/security.md)
- [Protocol compatibility](docs/protocol-compatibility.md)
- [Operations guide](docs/operations.md)
- [Tests and line coverage](docs/test-coverage.md)
- [Changelog](CHANGELOG.md) and [security policy](SECURITY.md)

## Requirements

PHP 8.2 or newer, `ext-openssl` for TLS, and Composer. `ext-pcntl` enables `SIGTERM`/`SIGINT` graceful shutdown in `Listener::run()`; without it the listener still runs and can be stopped programmatically with `Listener::stop()`. No PHP extensions are required for plaintext delivery without TLS.

```shell
composer install
```

## Quick start

Edit the `$config` array in `server.php`. The array is unpacked into `new Configuration(...$config)`, so PHP validates unknown options and argument types. The default `onMessage` callback throws; replace it before accepting mail.

```php
use Cosmira\Connect\Protocol\IncomingMessage;

$config['onMessage'] = function (IncomingMessage $message): void {
    // Persist the message durably before returning; throw on failure.
    file_put_contents('/srv/mail/'.bin2hex(random_bytes(16)).'.eml', $message->content, LOCK_EX);
};
```

Run the receiver and send a message:

```shell
php server.php
swaks --server 127.0.0.1 --port 2525 \
    --from sender@example.com --to recipient@example.com \
    --header 'Subject: Hello' --body 'Hello from Connect'
```

The receiver prints its listening address. `server.php` binds to `127.0.0.1:2525` by default. The callback runs synchronously on the event loop; commit the envelope and raw message before returning. An exception returns `451 4.3.0` so the sending server can retry.

## Message contract

`onMessage` receives an immutable `Cosmira\Connect\Protocol\IncomingMessage`:

| Property | Type | Meaning |
| --- | --- | --- |
| `sender` | `string` | Envelope sender, or `''` for a bounce |
| `recipients` | `string[]` | Distinct accepted envelope recipients |
| `content` | `string` | One prepended `Received` trace followed by the original unstuffed DATA bytes |
| `clientHostname` | `string` | Validated HELO/EHLO hostname, or `unknown` if normalized input is invalid |
| `authIdentity` | `?string` | Verified AUTH username, or `null`; `authIdentity()` returns the same value |
| `authenticated()` | `bool` | True when AUTH succeeded on this connection |
| `isTls()` / `secure` | `bool` | True when the message arrived over TLS |
| `protocol` | `string` | `SMTP`, `ESMTP`, `ESMTPS`, `ESMTPSA`, `UTF8SMTP`, `UTF8SMTPS`, or `UTF8SMTPSA` |
| `peerAddress` | `?string` | Transport peer IP or trusted PROXY client IP; `null` for in-memory sessions |
| `receivedAt` | `?DateTimeImmutable` | UTC acceptance timestamp |

The trace uses the normalized client hostname, resolved peer address, protocol tag, configured server hostname, and UTC time. Existing headers, MIME boundaries, attachments, whitespace, and blank lines keep their exact bytes. Connect does not parse MIME, resolve reverse DNS, or authorize sender addresses.

`MAIL FROM:<>` has an empty sender. Bcc recipients appear in the envelope and not necessarily in headers. SMTP can retry after an ambiguous disconnect, so make storage idempotent; never treat an untrusted `Message-ID` as a unique key.

## Configuration

```php
use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\Session;

$config = new Configuration(
    onMessage: fn (IncomingMessage $message) => $store->save($message),
    acceptRecipient: fn (string $address, Session $session): bool => $mailboxes->exists($address),
    authenticate: fn (string $username, string $password): bool => $users->verify($username, $password),
    tls: new Tls('/etc/connect/fullchain.pem', '/etc/connect/privkey.pem'),
    hostname: 'smtp.example.com',
    address: '127.0.0.1',
    port: 2525,
    maxMessageBytes: 25_000_000,
);

(new Listener($config))->run();
```

`Configuration` is immutable and shared across connections. Named callbacks and objects come first, followed by the settings below; unknown settings throw `InvalidArgumentException`.

| Setting | Default | Meaning |
| --- | --- | --- |
| `onMessage` | required | `callable(IncomingMessage): void`; throw to return `451` |
| `acceptRecipient` | `null` | `callable(string, Session): bool`; only `true` accepts, `false` returns `550`, other results or exceptions return `451` |
| `authenticate` | `null` | `callable(string, string): bool`; only `true` accepts. `Listener` requires TLS and mandatory AUTH when set |
| `tls` | `null` | `Tls` certificate and private key; required for STARTTLS, implicit TLS, and AUTH |
| `logger` | `null` | PSR-3 `LoggerInterface`; without it only errors go to `error_log()` |
| `limiter` | `null` | `AuthLimiterInterface` shared across connections; defaults to an in-memory `AuthLimiter` |
| `hostname` | `localhost` | FQDN or address literal used in greeting, EHLO, and `Received` |
| `address` | `127.0.0.1` | Bind IP address |
| `port` | `2525` | Bind port; `0` selects a free port |
| `maxConnections` | `100` | Concurrent connections and temporary DATA files |
| `maxPerIp` | `10` | Concurrent connections per resolved client IP |
| `maxMessageBytes` | `10485760` | Maximum message size advertised via `SIZE` and enforced on MAIL and DATA |
| `maxRecipients` | `100` | Distinct recipients per transaction; further recipients return `452` |
| `bufferBytes` | `65536` | DATA retained in RAM before spooling to a temporary file |
| `maxPendingBytes` | `65536` | Input buffered while output is backpressured; excess aborts the connection |
| `idleTimeout` | `300` | Seconds without input before `421 4.4.2` |
| `sessionTimeout` | `600` | Maximum lifetime of one connection in seconds |
| `tlsTimeout` | `30` | TLS handshake and PROXY header timeout in seconds |
| `closeTimeout` | `5` | Seconds to flush the final reply before closing |
| `maxAuthAttempts` | `10` | AUTH attempts allowed per limiter key within `authWindow` |
| `authWindow` | `60` | AUTH rate-limit window in seconds |
| `implicitTls` | `false` | Serve SMTPS directly from connect; requires `tls`, hides STARTTLS, advertises AUTH immediately |
| `trustedProxies` | `[]` | IP addresses or CIDR ranges allowed to send a PROXY v1/v2 header |
| `onEvent` | `null` | `callable(string $event, array $context): void` lifecycle hook |

Limits and timeouts are positive integers. `Listener::listen()` returns the ReactPHP server without running the loop; `Listener::run()` binds, installs signal handlers when available, and runs the loop. `Listener::isRunning()` and `Listener::stop()` support programmatic lifecycle control. `Server` and `ReactSession` remain available for custom transport wiring; pass the same limiter instance and configure timers there yourself.

## ESMTP protocol

EHLO advertises the supported extensions. Plaintext EHLO lists `PIPELINING`, `SIZE <limit>`, `STARTTLS`, `ENHANCEDSTATUSCODES`, `8BITMIME`, and `SMTPUTF8`. After TLS, `STARTTLS` disappears and `AUTH PLAIN LOGIN` appears when `authenticate` is configured. Implicit TLS advertises AUTH from the first EHLO.

| Extension | RFC | Behavior |
| --- | --- | --- |
| `PIPELINING` | 2920 | Commands can be sent in groups; replies stay in order. Commands after a DATA terminator are processed after the delivery reply, so pipelined `QUIT` receives `221`. More than 100 pipelined commands in one drain returns `421 4.7.0` and closes |
| `SIZE` | 1870 | `MAIL FROM:<...> SIZE=n` rejects values above `maxMessageBytes` with `552 5.3.4`, invalid values with `501 5.5.4`, duplicates with `501`. DATA overflow returns `552 5.3.4` and closes |
| `8BITMIME` | 6152 | `MAIL FROM:<...> BODY=7BIT` or `BODY=8BITMIME`; other values return `555 5.5.4`. Parameters require EHLO |
| `SMTPUTF8` | 6531 | `MAIL FROM:<...> SMTPUTF8` enables UTF-8 local parts and domains; non-ASCII addresses without it return `553 5.1.3` |
| `ENHANCEDSTATUSCODES` | 2034 | Every reply carries the RFC 3463 enhanced code matching Postfix conventions |

`HELO` and `EHLO` require a valid hostname or address literal; malformed arguments return `501 5.5.4`. Any unsupported MAIL parameter returns `555 5.5.4`. `AUTH=` xtext is parsed and discarded as an untrusted submitter assertion; it never changes the session identity.

DATA recognizes only CRLF endings and a single dot terminator. Dot-stuffed lines lose one leading dot. A bare CR, bare LF, or NUL returns `554 5.5.2` and closes. Command lines are limited to 512 bytes; DATA lines to 1000 bytes; AUTH responses to 12,288 bytes. Overlong commands return `500 5.5.2`, overlong DATA lines return `552 5.3.4`, and both close the connection.

| Command | Behavior |
| --- | --- |
| `HELO`, `EHLO` | Validate and record client hostname; reset transaction |
| `MAIL FROM` | Start transaction; validate path, encoding, and parameters |
| `RCPT TO` | Validate path, normalize Postmaster, apply `acceptRecipient` |
| `DATA` | Start message input after sender and at least one recipient |
| `RSET` | Clear transaction, preserve greeting and authentication |
| `NOOP` | Return `250 2.0.0 OK` without changing state |
| `VRFY` | Return `252 2.5.2`; validate address and optional `SMTPUTF8` |
| `EXPN` | `502 5.5.1 Command not implemented` |
| `HELP [topic]` | List commands (`214 2.0.0`) or show syntax for a known topic; unknown topic `501 5.5.4` |
| `STARTTLS` | Upgrade transport and require a fresh EHLO; not permitted in implicit TLS or active sessions |
| `AUTH PLAIN\|LOGIN` | Authenticate over TLS using EHLO; see [security guide](docs/security.md) |
| `QUIT` | `221 2.0.0 Bye` and close |

The command registry is map-driven in `Cosmira\Connect\Commands\Registry`; each action implements `Cosmira\Connect\Protocol\Action::handle(Session $session, string $argument, Configuration $config): Reply`. `Status` owns reply codes and enhanced status codes; `Reply` formats single and multiline replies. Internal dispatcher and tests compare `Reply::$status` instead of parsing text.

## AUTH, TLS, and rate limiting

See [docs/security.md](docs/security.md) for TLS setup, implicit TLS, AUTH exchange rules, certificate expiry warnings, PROXY trust boundaries, and threat model. Key defaults:

- Failed or canceled AUTH exchanges close the connection after five per connection.
- The default in-memory limiter allows `maxAuthAttempts` attempts per `authWindow` seconds for each peer IP and for each `user:<name>` key. It holds at most 10,000 keys and shares state across connections of one listener.
- For multi-worker deployments implement `Cosmira\Connect\Protocol\AuthLimiterInterface::attempt(string $key): bool` against Redis or a database and pass it as `limiter`.

## Logging, events, and metrics

Pass a PSR-3 logger as `logger` to receive structured entries. Messages never contain credentials, raw input, or exception text. The context contains `peer`, `sessionId`, `authIdentity`, plus an event-specific payload such as `reason`, `username`, `sender`, or recipient counts.

`onEvent` receives the same context for:

| Event constant | Value | Context extras |
| --- | --- | --- |
| `Configuration::EVENT_CONNECT` | `connect` | `reason` |
| `Configuration::EVENT_CLOSE` | `close` | `reason` (`connection closed` or `server shutdown`) |
| `Configuration::EVENT_AUTH` | `auth` | `success`, optional `username`, optional `reason` |
| `Configuration::EVENT_MESSAGE` | `message` | `sender`, `recipients` count |
| `Configuration::EVENT_RECIPIENT_REJECTED` | `recipient.rejected` | `recipient` and reason |
| `Configuration::EVENT_TIMEOUT` | `timeout` | `reason` |
| `Configuration::EVENT_ERROR` | `error` | `reason` |

`$config->metrics()->snapshot()` returns integer counters: `connectionsAccepted`, `connectionsClosed`, `activeConnections`, `messagesAccepted`, `recipientsRejected`, `authSuccesses`, `authFailures`, `timeouts`. Metrics cover one `Configuration`/listener process; aggregate them in your telemetry system.

## PROXY protocol

Set `trustedProxies` to the IP addresses or CIDR ranges of your load balancers to accept HAProxy PROXY v1 or v2 headers before the SMTP greeting. Trusted proxy headers supply the real client IP for `maxPerIp`, AUTH limiter keys, logs, and the `Received` trace. Invalid or oversized headers close the connection without a greeting. `PROXY UNKNOWN` and v2 `LOCAL` keep the socket peer. Leave `trustedProxies` empty unless a proxy strips or overwrites client-supplied PROXY headers; an untrusted client can otherwise spoof its address.

## Deployment and graceful shutdown

`Listener::run()` handles `SIGTERM` and `SIGINT` when `pcntl` is available: it stops accepting connections, sends active sessions `421 4.3.2 Server shutting down`, stops reading, flushes final replies within `closeTimeout`, and exits the loop when sessions close. Process manager examples, systemd units, certificate rotation, and observability guidance live in [docs/operations.md](docs/operations.md).

## Laravel adapter

The optional `packages/laravel` package is `cosmira/connect-laravel` for Laravel 11 and 12. It publishes `config/connect.php`, registers `Cosmira\Connect\Laravel\Server\ConnectManager` to build the core `Configuration` and `Listener`, resolves container-backed `MessageHandler`, `RecipientHandler`, and `AuthenticationHandler` contracts, passes Laravel's PSR-3 logger into core logging, and provides `php artisan connect:serve` with graceful shutdown. The root library has no Laravel dependency.

Run the package checks from `packages/laravel`:

```shell
composer update --prefer-dist --no-interaction
composer test
composer lint
vendor/bin/soda --no-ansi
```

See [the Laravel adapter guide](packages/laravel/README.md) for configuration, handler examples, and deployment.

## Development and quality gates

All checks must pass locally and in CI:

```shell
composer validate --strict
composer audit --no-interaction
vendor/bin/pint --test
vendor/bin/psalm --no-cache --threads=1 --no-progress
vendor/bin/soda --no-ansi
vendor/bin/phpunit --no-coverage
```

Coverage, fuzzing, and interoperability details are in [docs/test-coverage.md](docs/test-coverage.md):

```shell
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text
vendor/bin/phpunit --no-coverage --group integration
```

`Soda` scans `src/` using `soda.php` and fails on any finding. CI runs PHPUnit on PHP 8.2–8.5 with lowest and stable dependencies, code style, static analysis, Soda, dependency audit, coverage, and optional Postfix/swaks/SMTP interop against a real listener.

## Limitations

Connect is an SMTP receiver library, not a mail server. It does not provide queues, durable storage, MIME parsing, DKIM/SPF/DMARC, spam filtering, IMAP/POP3, outbound delivery, sender authorization, reverse DNS, `BDAT`/`CHUNKING`, SASL mechanisms beyond `PLAIN` and `LOGIN`, client-certificate authentication, or certificate hot reload. Application callbacks block the event loop; benchmark them under your expected concurrency. Each listener process keeps its own limits and metrics, so multi-worker deployments need shared storage, shared `AuthLimiterInterface`, and external metrics aggregation.

Protocol behavior is checked against [RFC 5321](https://www.rfc-editor.org/rfc/rfc5321) and selected behaviors of Postfix `smtpd`; the mapping and intentional differences are documented in [docs/protocol-compatibility.md](docs/protocol-compatibility.md).

### Load testing

The scenario harness in `benchmarks/scenarios.py` covers `tls`, `auth`, `mime`, `soak`, and `multiprocess` workloads. Every run needs a fresh output directory outside the repository; `--quick` scales the workload down for smoke runs:

```shell
python3 -m unittest discover -s benchmarks -p 'test_*.py'
python3 benchmarks/scenarios.py all --quick --output /tmp/connect-bench-all
```

The legacy `benchmarks/smtp.py` suites use Postfix `smtp-source` for `repeat`, `attachments`, `soak`, `explore`, and `profile` loads. See the [SMTP benchmark guide](benchmarks/README.md) for workload definitions, telemetry, recovery waves, and probes that hold real concurrent connections. Requested client counts alone do not establish capacity.

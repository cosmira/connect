# Security and authentication

Connect provides the SMTP, TLS, and authentication transport. Credential verification, recipient authorization, sender policy, and durable storage belong to your application.

## Start a secured receiver

Configure `server.php` or construct the objects directly. TLS is required for STARTTLS, implicit TLS, and AUTH. `Listener` also requires TLS and makes login mandatory whenever an `authenticate` callback is configured.

```php
use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\Session;

$config = new Configuration(
    onMessage: fn (IncomingMessage $message) => $mailboxes->store($message),
    acceptRecipient: fn (string $email, Session $session): bool => $mailboxes->exists($email),
    authenticate: fn (string $username, string $password): bool => $users->verify($username, $password),
    tls: new Tls('/etc/connect/fullchain.pem', '/etc/connect/privkey.pem', logger: $logger),
    logger: $logger,
    hostname: 'smtp.example.com',
    idleTimeout: 300,
    tlsTimeout: 30,
    closeTimeout: 5,
);

(new Listener($config))->run();
```

The `authenticate` callback receives a username and password and returns a boolean. Only `true` authenticates. Return `false` for invalid credentials; throw if the identity provider is unavailable. `onMessage` must commit the message before returning. `acceptRecipient` must return a boolean: only `true` accepts, `false` returns `550 5.1.1`, and an exception or other return type returns `451 4.3.0` while preserving earlier recipients.

`Configuration` validates bind address, port, limits, timeouts, hostname, and trusted proxy ranges at construction. PHP rejects unknown named options. The configuration is immutable and shared across connections.

### Certificates

`Tls` verifies that the certificate and private key are readable, parse correctly, and form a valid pair before the listener starts. It rejects expired certificates with an exception and emits a warning through the configured PSR-3 logger when the certificate expires within 30 days. Use the full chain for your hostname and keep the private key readable only by the service account. An encrypted key takes a passphrase as the third constructor argument.

Restart the receiver after certificate renewal; certificates are loaded at construction and are not hot-reloaded. Clients must verify both the certificate chain and the hostname.

### Implicit TLS (SMTPS)

Set `implicitTls: true` with a `tls` configuration to serve SMTPS directly, as used on port 465 per [RFC 8314](https://www.rfc-editor.org/rfc/rfc8314). The listener completes the TLS handshake before the SMTP greeting, advertises AUTH immediately in EHLO, does not advertise STARTTLS, and ignores pipelined plaintext. A `STARTTLS` command returns `503 5.5.1` because the session is already secure. Failed handshakes close without a plaintext reply. Without a `tls` object, `implicitTls: true` throws `LogicException` at listener construction.

## Authentication and throttling

Connect supports SASL PLAIN and LOGIN over TLS only. It never accepts AUTH over plaintext. Both mechanisms require EHLO. PLAIN accepts an initial response or an empty `334` challenge; LOGIN accepts an initial username or separate username and password challenges. Passwords and usernames are validated as strict UTF-8. PLAIN rejects delegation to an authorization identity different from the login name.

During a challenge `*` cancels authentication. Other input is treated as a SASL response, never as an SMTP command. Invalid base64 or malformed responses fail without invoking the credential callback. AUTH lines may be up to 12,288 bytes including CRLF; ordinary commands are limited to 512 bytes. After five failed or canceled exchanges the connection closes after the final reply. The credential callback is synchronous; do not return a promise.

| Result | SMTP reply |
| --- | --- |
| Successful credentials | `235 2.7.0` |
| Invalid credentials | `535 5.7.8` |
| Credential provider exception | `454 4.7.0` and generic log entry |
| Shared AUTH budget exhausted | `454 4.7.0` |
| AUTH over plaintext | `530 5.7.0` |
| MAIL before required authentication | `530 5.7.0` |
| Missing EHLO, repeated AUTH, or AUTH during transaction | `503 5.5.1` |
| Unsupported mechanism | `504 5.5.4` |
| Malformed response or cancellation | `501 5.5.4` |

The shared limiter consumes a slot for each supported AUTH exchange before the first challenge, including successful, malformed, canceled, and abandoned exchanges. It applies two keys in the default `AuthLimiter`: the resolved peer IP (or trusted PROXY client IP) and, once credentials are decoded for PLAIN or LOGIN, `user:<username>`. Both use `maxAuthAttempts` per `authWindow` seconds (defaults: 10 per 60). Per-username throttling slows distributed guessing against one account; per-IP throttling slows guessing against many accounts from one host. A limiter rejection returns `454 4.7.0` before calling the credential provider; exhausting the per-IP budget also closes the connection. Successful login, reconnecting, or changing username never resets budgets, and denied attempts do not extend a window.

The default limiter keeps at most 10,000 keys in memory. When full it rejects new keys until entries expire rather than evicting active budgets. State belongs to one `Listener` and resets when the listener is recreated. For multi-worker or multi-host deployments implement `Cosmira\Connect\Protocol\AuthLimiterInterface::attempt(string $key): bool` against Redis or a database and pass it as `limiter`. Choose key namespacing carefully if several instances share a store. Limits use a monotonic clock. Clients behind the same NAT or trusted proxy share a peer-IP budget; size it for the deployment.

Accepted authentication survives RSET, HELO, EHLO, and completed transactions on the same connection, and clears after STARTTLS. Each connection has its own `authIdentity`. `MAIL FROM AUTH=` assertions are parsed as xtext when AUTH is available and discarded; they never change the session identity or grant permission to use a sender address.

## Protocol behavior and hardening

Before TLS, EHLO advertises `STARTTLS` when the transport supports it and omits AUTH. After STARTTLS and a fresh EHLO, STARTTLS disappears and `AUTH PLAIN LOGIN` appears when a credential callback exists. In implicit TLS mode AUTH is advertised from the first EHLO.

STARTTLS requires EHLO and no active mail transaction. Connect discards buffered plaintext, suspends SMTP command handling during the handshake, and resets greeting, authentication, and envelope after success. A failed or timed-out handshake closes without falling back to plaintext. The handshake uses `tlsTimeout` (default 30 seconds). During TLS negotiation the idle timer does not send a plaintext reply.

### Pipelining and command ordering

Connect advertises `PIPELINING` (RFC 2920) and processes complete pipelined command groups in order. Commands arriving after a DATA terminator are held until the delivery reply and then executed normally: a pipelined `QUIT` after `.` receives `221 2.0.0 Bye`, and `RSET` clears the next transaction. Buffered input cannot turn message content into commands because DATA consumes lines until the single-dot terminator before returning to command parsing.

Abuse limits apply per connection: at most 100 pipelined commands in one input drain (`421 4.7.0 Too many pipelined commands`, then close), at most 20 error replies (`421 4.7.0 Too many errors`, then close), and more than 100 junk commands (`NOOP`, `VRFY`, `RSET`, `EXPN`, `HELO`, `EHLO`) count an additional error. When output is backpressured, reading pauses and at most `maxPendingBytes` of further input is retained before the connection aborts.

DATA accepts CRLF line endings and a single dot terminator only. Dot-stuffed lines lose one leading dot. Bare LF, bare CR, and NUL bytes return `554 5.5.2` and close. Command lines are limited to 512 bytes (`500 5.5.2` and close); DATA lines to 1000 bytes (`552 5.3.4` and close); AUTH responses to 12,288 bytes. `HELO`/`EHLO` validate the argument as a hostname or address literal and return `501 5.5.4` on invalid syntax. `HELP [topic]` exposes syntax help without leaking policy details; `EXPN` returns `502 5.5.1` and never expands lists.

### Size limits

Connect advertises `SIZE <maxMessageBytes>` (RFC 1870). `MAIL FROM:<...> SIZE=n` rejects a declared value above the limit with `552 5.3.4` before DATA; malformed or duplicate values return `501 5.5.4`. During DATA, exceeding `maxMessageBytes` discards the spool, stops reading, sends `552 5.3.4 Message size limit exceeded; closing connection`, and closes without waiting for the terminator. `552` is a permanent error, so a well-behaved sender does not retry an oversized message forever. `sessionTimeout` still bounds slow uploads under the limit.

### UTF-8 mail and 8BITMIME

Connect advertises `8BITMIME` (RFC 6152) and accepts `BODY=7BIT` and `BODY=8BITMIME` on MAIL FROM when EHLO was used; other BODY values or parameters without EHLO return `555 5.5.4`. Message content is stored byte-for-byte regardless of BODY.

`SMTPUTF8` (RFC 6531) is advertised and accepted as a MAIL FROM parameter. Without it, non-ASCII addresses return `553 5.1.3`. With it, `EnvelopePath` permits valid UTF-8 local parts and domains, rejects invalid UTF-8 sequences, control characters, format controls, and line/paragraph separators, and keeps ASCII parsing unchanged. The 254-byte path and 64-byte local-part limits still apply to incoming bytes. `Received` trace headers use only the validated `clientHostname` or `unknown`, ASCII server hostname, numeric peer address, and protocol tag; untrusted HELO/EHLO text cannot inject trace fields. Application code that displays UTF-8 addresses should normalize them for its own UI and authorization rules.

### DATA buffers and storage

DATA uses `php://temp` with the configured `bufferBytes` threshold before spilling to temporary disk. Spool files are closed and removed on reset, acceptance, failure, or disconnect. A write failure drains DATA to the terminator and returns `451` without invoking storage. At acceptance `IncomingMessage::content` exists as a complete string. Each connection owns at most one temporary DATA file; reserve temporary space for `maxConnections` times `maxMessageBytes`.

### Logging, events, and metrics

Pass a PSR-3 `logger` to receive structured entries for accepted and closed connections, authentication success and failure, accepted messages, recipient rejections, timeouts, and transport or callback errors. Without a logger, only errors are sent to PHP's `error_log()`. Event contexts contain `peer`, `sessionId`, `authIdentity`, and event-specific fields such as `username`, `reason`, `sender`, `recipient`, or recipient count. Those fields may be personal data under your retention policy; passwords, raw SMTP input, and exception messages or traces are never logged.

`onEvent` receives the same events and context for local integration. `$config->metrics()->snapshot()` exposes counters for accepted and closed connections, active connections, accepted messages, rejected recipients, AUTH successes and failures, and timeouts. Counters belong to one configuration/process and are not a security control.

Credential, recipient, storage, and transport exceptions produce generic messages. Connect deliberately omits exception text and stack traces because outer callback frames can contain AUTH credentials from the same input chunk. Do not add raw SMTP input logging in the listener: AUTH lines contain base64-encoded credentials.

## PROXY protocol trust

PROXY protocol v1 and v2 are enabled only when `trustedProxies` is non-empty. Only a socket peer matching one of those IP addresses or CIDR ranges may send a PROXY header; all other peers start the SMTP greeting directly and any bytes they send are parsed as SMTP, never as PROXY. Headers are limited to 536 bytes and malformed or oversized headers close the connection without a greeting. `PROXY UNKNOWN` and v2 `LOCAL` keep the socket peer; valid `TCP4`/`TCP6` entries and v2 TLV extensions use the supplied source address as the client IP for `maxPerIp`, limiter keys, logging, and `Received`. TLVs are skipped, not interpreted.

The parsed client IP is an assertion by your proxy. Connect cannot verify it. Configure `trustedProxies` only for networks where a trusted proxy receives connections and overwrites or strips client-supplied PROXY headers. If a trusted proxy forwards untrusted PROXY headers, clients can spoof their IP and bypass per-IP limits. Keep `trustedProxies` empty for direct internet exposure, and use network policy to restrict who can reach the listener port.

## Handle slow, failed, and shutting-down clients

`maxConnections` bounds concurrent connections and `maxPerIp` bounds connections per resolved client IP before greeting or TLS. Excess connections close without a rejection reply. A slot is released only when transport closes, including QUIT, disconnect, TLS failure, auth lockout, DATA rejection, timeout, or shutdown.

`idleTimeout` limits inactivity and `sessionTimeout` caps total connection lifetime from accept. Incoming bytes, AUTH, and completed messages never extend the absolute deadline. On expiry Connect deletes any spool, stops reading, sends `421 4.4.2 Idle timeout` or `421 4.3.2 Connection time limit exceeded`, and closes within `closeTimeout`. During TLS negotiation it closes without an SMTP reply. Event-loop timers cannot interrupt blocking application callbacks.

`Listener::stop()` closes the listening socket, sends active sessions `421 4.3.2 Server shutting down`, stops reading, and gives final replies at most `closeTimeout` to flush before closing. `Listener::run()` calls it on `SIGTERM` and `SIGINT` when `pcntl` is available. A normal `QUIT` flushes its `221` reply within `closeTimeout`. See [operations](operations.md) for process manager examples.

Before storage, Connect prepends one `Received` field with configured server hostname, normalized client hostname, resolved peer address, protocol tag, and UTC time. A public receiver should provide Postmaster delivery for served domains and `postmaster@{hostname}` (or the special `postmaster` address when the alias exceeds 254 bytes), resolving it through normal recipient policy.

## Verify the deployment

```shell
composer validate --strict
composer audit --no-interaction
vendor/bin/pint --test
vendor/bin/psalm --no-cache --threads=1 --no-progress
vendor/bin/soda --no-ansi
vendor/bin/phpunit --no-coverage
```

The integration tests generate temporary certificates, start a real listener, and verify STARTTLS, implicit TLS, AUTH, delivery, timeouts, connection limits, PROXY handling, and graceful shutdown. No certificate or private key is committed.

Run protocol and configuration tests without opening sockets:

```shell
vendor/bin/phpunit --no-coverage --exclude-group integration
```

See [tests and line coverage](test-coverage.md) and [protocol compatibility](protocol-compatibility.md).

## References

- [RFC 3207](https://www.rfc-editor.org/rfc/rfc3207) STARTTLS, [RFC 8314](https://www.rfc-editor.org/rfc/rfc8314) implicit TLS, [RFC 4954](https://www.rfc-editor.org/rfc/rfc4954) AUTH, [RFC 4616](https://www.rfc-editor.org/rfc/rfc4616) PLAIN
- [RFC 5321](https://www.rfc-editor.org/rfc/rfc5321) SMTP, [RFC 5322](https://www.rfc-editor.org/rfc/rfc5322) message format, [RFC 1870](https://www.rfc-editor.org/rfc/rfc1870) SIZE, [RFC 6152](https://www.rfc-editor.org/rfc/rfc6152) 8BITMIME, [RFC 6531](https://www.rfc-editor.org/rfc/rfc6531) SMTPUTF8, [RFC 2920](https://www.rfc-editor.org/rfc/rfc2920) PIPELINING, [RFC 2034](https://www.rfc-editor.org/rfc/rfc2034) ENHANCEDSTATUSCODES, [RFC 3463](https://www.rfc-editor.org/rfc/rfc3463) enhanced status codes
- [HAProxy PROXY protocol specification](https://www.haproxy.org/download/2.9/doc/proxy-protocol.txt)

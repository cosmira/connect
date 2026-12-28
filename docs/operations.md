# Operations

This guide covers running Connect as a long-lived SMTP receiver: TLS, proxies, process supervision, graceful shutdown, and observability.

## Process model

One `Listener` owns one event loop, one listening socket, and an in-memory pool of connections, limits, metrics, and the default `AuthLimiter`. A process can still serve many concurrent connections, but PHP workers do not share state by default. To scale beyond one process, start one listener per worker on separate ports (or with `SO_REUSEPORT` provided by the proxy layer), route traffic through a load balancer or proxy, and move shared throttling into an `AuthLimiterInterface` implementation backed by Redis or a database.

`maxConnections` bounds concurrent sessions and, together with `maxMessageBytes`, the number of temporary DATA files. Each accepted message becomes a single PHP string in `IncomingMessage::content`, so keep `maxMessageBytes` sized for your memory limits; for large volumes prefer multiple workers with smaller per-process limits over one very large process.

## TLS

Connect terminates TLS in-process. Two modes are available:

- **STARTTLS** (port 587 or 25): set `tls` and leave `implicitTls` disabled. The listener greets in plaintext, advertises STARTTLS in EHLO when the transport supports it, then upgrades on request. Certificates are loaded once at startup; restart the worker to pick up a renewed certificate. `Tls` warns through the logger when the certificate expires within 30 days and refuses to construct after expiry.
- **Implicit TLS** (port 465, RFC 8314): set `implicitTls: true` together with `tls`. TLS is negotiated before the greeting. STARTTLS is not advertised and the command returns `503 5.5.1`; AUTH is advertised in the first EHLO.

Do not run both modes on the same port. Use separate listeners or a port-aware proxy. If you terminate TLS at a reverse proxy, the library cannot advertise STARTTLS or enforce `530` for plaintext AUTH on the hop between proxy and Connect; only use that topology when the proxy guarantees encryption and you accept that authentication policy is enforced at the proxy. `IncomingMessage::isTls()` reflects Connect's own transport, not an upstream proxy's TLS.

The private key must be readable by the service user and no one else. The collector account or application storage should have its own least-privilege access. An encrypted key takes a passphrase as the third `Tls` argument; inject it from a secret store rather than committing it.

## Reverse proxy and PROXY protocol

When Connect is behind HAProxy, nginx, Envoy, or a cloud TCP load balancer that supports the PROXY protocol, pass the public client address to the listener:

```php
$config = new Configuration(
    onMessage: $store,
    trustedProxies: ['10.0.0.0/8', '192.0.2.10'],
    // ...
);
```

Only peers matching `trustedProxies` may send a PROXY v1 or v2 header; all other peers start SMTP directly. The header is parsed before the SMTP greeting and its source address drives per-IP connection limits, AUTH limiter keys, logs, events, and `Received`. Version 1 `TCP4`, `TCP6`, and `UNKNOWN` and version 2 `PROXY`/`LOCAL` headers are supported; TLVs are skipped. Malformed, unsupported, or oversized headers (over 536 bytes) close the connection before a greeting. A parse or read timeout also closes without a reply.

`trustedProxies` defaults to an empty list. Never enable it for direct internet clients. Ensure the proxy strips any client-supplied PROXY header and sets its own, and restrict the listener port so only the proxy can reach it. `PROXY UNKNOWN` and `LOCAL` fall back to the TCP peer, which is the proxy address.

## Graceful shutdown and process managers

On `SIGTERM` or `SIGINT`, when `pcntl` is available, `Listener::run()` stops accepting new connections, sends every active session `421 4.3.2 Server shutting down`, stops reading further commands, flushes the final replies for at most `closeTimeout` seconds, and then closes those sessions and exits the loop. Pending PROXY header reads are closed as well. The same shutdown sequence is available programmatically via `Listener::stop()`. Without `pcntl`, the signal handlers are not installed; call `stop()` from your own supervision loop or let the process manager terminate it.

Keep the process manager's stop timeout above `closeTimeout` plus a small margin. A typical systemd unit:

```ini
[Unit]
Description=Connect SMTP receiver
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=connect
Group=connect
WorkingDirectory=/srv/connect
ExecStart=/usr/bin/php /srv/connect/server.php
Restart=on-failure
KillSignal=SIGTERM
TimeoutStopSec=15

[Install]
WantedBy=multi-user.target
```

A supervisor program:

```ini
[program:connect]
command=php /srv/connect/server.php
directory=/srv/connect
user=connect
autostart=true
autorestart=unexpected
stopsignal=TERM
stopwaitsecs=15
```

`server.php` in the repository is a starting point that binds `127.0.0.1:2525`; replace its `onMessage`, TLS, and logging settings, and prefer a queue or durable write in `onMessage` before returning so an acknowledgement is not sent for data that was only held in memory.

Shutdown does not cancel blocking user callbacks. If `onMessage`, `acceptRecipient`, or `authenticate` blocks for longer than `closeTimeout`, the process cannot flush or exit until the callback returns; keep callbacks fast or perform heavy work in a separate worker.

## Logging, events, and metrics

Inject any PSR-3 logger:

```php
$listenerConfig = new Configuration(
    onMessage: $store,
    logger: $psr3Logger,
    onEvent: function (string $event, array $context): void {
        $probe->record($event, $context);
    },
);
```

Events are `connect`, `close`, `auth`, `message`, `recipient.rejected`, `timeout`, and `error`. Log entries use structured context: `peer`, `sessionId`, `authIdentity`, and a `reason`, plus safe fields such as `username`, `sender`, or `recipient` where applicable. Passwords, raw SMTP transcripts, and callback exception messages are never logged. Depending on your compliance regime, IP addresses, usernames, sender, and recipient addresses are personal data; configure log retention and access accordingly.

`$config->metrics()->snapshot()` returns counters for the current process:

```php
[
    'connectionsAccepted' => 0,
    'connectionsClosed'   => 0,
    'activeConnections'   => 0,
    'messagesAccepted'    => 0,
    'recipientsRejected'  => 0,
    'authSuccesses'       => 0,
    'authFailures'        => 0,
    'timeouts'            => 0,
]
```

The snapshot is a cheap copy of integer counters. Scrape it from a timer or a health endpoint in the same process (for example via ReactPHP's loop) and export it to your metrics system; the library does not bundle a Prometheus or StatsD exporter. Counters are per process and reset on restart; use your monitoring system to sum across workers and to persist totals. Metrics are not a security boundary, and a rejected recipient count alone does not distinguish policy rejection from a full mailbox at your provider.

Use `onEvent` sparingly and never throw from it: Connect does not catch exceptions raised by event callbacks or by the PSR-3 logger, so a throwing probe or logger can interrupt connection handling. Use a logger that follows the PSR-3 expectation of not throwing on logging failures.

## Capacity and failure behavior

Slow or malicious clients are bounded by `idleTimeout`, `sessionTimeout`, `maxConnections`, `maxPerIp`, `bufferBytes`, `maxPendingBytes`, and message size checks. `idleTimeout` measures inactivity and `sessionTimeout` caps the whole connection lifetime; DATA writes count as activity, so a slow upload is stopped by the absolute limit. During TLS negotiation, use `tlsTimeout` to bound stalled handshakes.

Timeouts send `421 4.4.2 Idle timeout`, `421 4.3.2 Connection time limit exceeded`, or `421 4.3.2 Server shutting down` and close within `closeTimeout`; a stalled TLS handshake or a client that stops reading may be closed directly after the flush window. On shutdown, active sessions are not drained beyond `closeTimeout`; accepted messages are acknowledged before shutdown and unacknowledged transactions are aborted with `421`, so clients retry them. Ensure your SMTP clients and inbound relays support retrying `421` responses.

For memory and spool sizing, assume each connection can hold `bufferBytes` of memory plus up to `maxMessageBytes` of spooled DATA, spilled to disk above `bufferBytes` via `php://temp` (which uses `/tmp` unless `sys_get_temp_dir()` is overridden). Make sure the spool directory has space for `maxConnections × maxMessageBytes` in the worst case and is cleaned on crash by your temp-file policy.

Monitor listener errors through the logger: TLS handshake failures, malformed PROXY headers, callback failures, timeouts, and rejected recipients are reported with context. A sustained spike in `authFailures`, timeouts, or listener errors is an operational signal; the library does not include alerting or automatic IP blocking beyond the configured limits.

See [security](security.md) for the threat model and [protocol compatibility](protocol-compatibility.md) for reply-code details.

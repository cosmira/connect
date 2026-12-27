# Connect

An SMTP receiver for PHP 8.2+. Connect handles the protocol and hands each complete message to your application. Your application owns users, storage, MIME parsing, and message display.

The `onMessage` callback is required. Connect sends `250` after the callback returns normally. An exception produces `451`, so the sending server can retry.

## Start a receiver

Install dependencies, then edit the `$config` array at the top of `server.php`:

```shell
composer install
```

The array contains the bind address, port, server hostname, TLS certificate configuration, resource limits, timeouts, and application callbacks. The launcher takes no command-line configuration file.

The default `onMessage` callback throws, so an unconfigured receiver returns `451` instead of acknowledging mail it cannot store. Replace that callback with your application's storage operation before sending mail.

For development, put this callback after the array and before the listener starts. It writes one JSON record per message to a private directory:

```php
$config['onMessage'] = function (IncomingMessage $message): void {
	$directory = __DIR__.'/messages';

	if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
		throw new RuntimeException('Cannot create the message directory.');
	}

	$record = json_encode([
		'sender' => $message->sender,
		'recipients' => $message->recipients,
		'client_hostname' => $message->clientHostname,
		'content_base64' => base64_encode($message->content),
	], JSON_THROW_ON_ERROR);

	$path = $directory.'/'.bin2hex(random_bytes(16)).'.json';

	if (file_put_contents($path, $record, LOCK_EX) !== strlen($record)) {
		throw new RuntimeException('Cannot save the message.');
	}
};
```

Run the receiver and send a message:

```shell
php server.php
swaks --server 127.0.0.1 --port 2525 \
  --from sender@example.com --to recipient@example.com \
  --header 'Subject: Hello' --body 'Hello from Connect'
```

The receiver prints its listening address. Decode `content_base64` in the stored record to read the EML, including MIME parts and attachments. Change `address` and `port` in the array to bind another interface.

## Enable STARTTLS and AUTH

Follow [Configure STARTTLS and authentication](docs/security.md) to configure certificates, validate Laravel users, and require login before accepting mail. Password authentication is available only over TLS. The guide covers protocol states, errors, limits, and deployment checks.

## Connect a Laravel application

Run the receiver as a long-lived Artisan command under your process manager. Bootstrap Laravel through Artisan, create the configuration, and run the listener.

The following example assumes that your application provides `Mailbox` and `StoreIncomingMessage`. `StoreIncomingMessage::handle()` must commit the raw message and its envelope before returning.

```php
use App\Actions\StoreIncomingMessage;
use App\Models\Mailbox;
use Cosmira\Connect\Configuration;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Listener;

$config = new Configuration(
	onMessage: fn (IncomingMessage $message) => app(StoreIncomingMessage::class)->handle($message),
	acceptRecipient: fn (string $email): bool => Mailbox::where('address', $email)->exists(),
	hostname: 'smtp.example.com',
	address: '127.0.0.1',
	port: 2525,
);

(new Listener($config))->run();
```

`Listener` applies the connection limit, idle timer, error handlers, and configured transport timeouts. The same listener runs in `server.php`, Artisan, and integration tests.

Store the envelope sender and recipients separately from the message headers. `MAIL FROM:<>` has an empty-string sender. Bcc recipients can appear in the envelope without appearing in a `To` or `Cc` header.

`IncomingMessage` is an immutable snapshot. The callback can retain the object after Connect resets the session. Queue MIME parsing and indexing after durable storage succeeds. Returning a promise or starting an asynchronous write does not delay the SMTP reply: callbacks run synchronously.

Recipient validation must return exactly `true` to accept a mailbox or `false` to return `550`. An exception or any other return type produces `451` and leaves previously accepted recipients intact. Strings, integers, objects, and promises cannot authorize a recipient. Without a validator, Connect accepts every syntactically valid recipient. Configure the validator before accepting mail for application users.

MAIL and RCPT share the same SMTP address grammar. ASCII dot-string and quoted local parts, quoted escapes, and IPv4/IPv6 address literals are supported. Control bytes and non-ASCII mailbox names are rejected; SMTPUTF8 is not advertised. Domains are normalized to lowercase, local-part case is preserved, and redundant quotes and escapes are removed. For example, `"User"@EXAMPLE.COM` becomes `User@example.com`, while `"a<b"@example.com` remains quoted. Obsolete source routes are validated and discarded. Limits apply to the incoming path before normalization.

SMTP can retry a message after an ambiguous disconnect, including a disconnect after storage succeeds. Make application processing idempotent. Do not treat an untrusted `Message-ID` header as a unique database key.

## Protocol and API reference

### Message contract

| Property | Type | Meaning |
| --- | --- | --- |
| `sender` | `string` | SMTP envelope sender, or `''` for a bounce |
| `recipients` | `string[]` | Distinct accepted envelope recipients |
| `content` | `string` | EML with one new Received trace, followed by the original unstuffed DATA |
| `clientHostname` | `string` | Untrusted hostname supplied by HELO or EHLO |
| `authenticatedIdentity` | `?string` | Verified login username, or `null` |
| `peerAddress` | `?string` | IP address from the transport, or `null` for an in-memory session |
| `receivedAt` | `?DateTimeImmutable` | UTC acceptance timestamp; populated by the receiver |

Connect prepends one `Received` field before invoking storage. Existing headers, MIME boundaries, encoded attachments, whitespace, and blank lines retain their original bytes. The trace uses the transport peer IP, configured server hostname, protocol, and UTC acceptance time. Connect does not parse MIME or authorize sender addresses.

### Configuration and server

```php
$config = new Configuration(
	onMessage: $storeMessage,
	acceptRecipient: $mailboxExists, // Optional callable(string, Session): bool.
	maxMessageBytes: 10_485_760,
	hostname: 'smtp.example.com',
	authenticate: $verifyCredentials, // Optional callable(string, string): bool.
	tls: $tls, // Optional Tls certificate configuration.
);

$server = new Server($session, $config);
```

`Configuration` is immutable and shared across connections. PHP checks its constructor arguments. It validates hostnames, bind settings, positive limits, and timeouts once, before the listener starts. Authentication challenges belong to each connection's Auth action. Greeting mode, authentication policy, and the envelope belong to its Session. Buffers belong to the connection.

`server.php` defines a plain array and passes it to `new Configuration(...$config)`. Unknown options are PHP errors, not entries in a separate configuration schema. `Listener` requires TLS when an authentication callback is configured and makes login mandatory in that mode.

| Setting | Default | Meaning |
| --- | --- | --- |
| `address` | `127.0.0.1` | IPv4 or IPv6 bind address |
| `port` | `2525` | TCP port; `0` asks the OS for an available port |
| `maxConnections` | `100` | Simultaneous connections and upper bound on temporary DATA files |
| `maxConnectionsPerIp` | `10` | Simultaneous connections per transport peer IP within one listener |
| `maxMessageBytes` | `10485760` | Maximum incoming DATA size |
| `maxRecipients` | `100` | Distinct recipients per transaction |
| `bufferMemoryBytes` | `65536` | DATA bytes retained in RAM before temporary disk |
| `maxPendingBytes` | `65536` | Pending input allowed while output is blocked |
| `idleTimeout` | `300` | Seconds without SMTP input |
| `connectionTimeout` | `600` | Maximum connection lifetime in seconds, including TLS, AUTH, and DATA; incoming bytes never extend it |
| `maxAuthAttempts` | `10` | AUTH exchanges allowed per peer IP within one listener's window |
| `authWindow` | `60` | Seconds in the AUTH rate-limit window |
| `tlsHandshakeTimeout` | `30` | Seconds allowed for a TLS handshake |
| `closeTimeout` | `5` | Seconds allowed to flush a final reply |

Limits and timeouts are positive integers. One connection holds at most one temporary DATA buffer. Attachment count, saved-file retention, and application storage quotas belong to the MIME and storage callbacks.

`Listener::run()` binds and runs the event loop. `Listener::listen()` returns a ReactPHP server without running the loop. Low-level adapters can still construct `Server` and `ReactSession` directly. Pass `tls`, `closeTimeout`, and `tlsHandshakeTimeout` to `ReactSession` when using custom transport wiring.

`Listener` shares a bounded AUTH limiter across connections. For custom transport wiring, pass the same `AuthLimiter` as the third argument to each `Server`; the default limiter belongs only to that server. Custom adapters must also install connection and idle timers.

The listener closes excess per-IP connections before the SMTP greeting and TLS handshake. Every transport close releases its slot, including failed handshakes and timed-out transactions. The global connection limit still applies. IP counters use the socket peer address and are removed when its last connection closes. Clients behind one NAT or TCP proxy share a limit; tune `maxConnectionsPerIp` for that deployment. Each listener process has its own counters.

`receive(string $chunk): void` accepts TCP chunks and buffers incomplete lines. Network adapters use this method. The receiver stops parsing when the transport reports backpressure and resumes after `drain`. Pending input is limited to 64 KiB while blocked; excess input aborts the connection.

Wait for the final DATA reply before sending another command. Connect does not advertise PIPELINING. If bytes remain buffered after the DATA terminator, it preserves the delivery result, sends `421`, and closes without executing that tail. Ordinary TCP fragmentation within a message is supported.

`handle(string $line): string` accepts one logical line, optionally ending in CRLF. It returns the SMTP reply and writes the reply through the session. Intermediate DATA lines return `''` and produce no wire reply. Network adapters must not call `handle()` with TCP chunks or write its returned response again.

`LocalSession::$responses` contains replies for tests. `ReactSession` writes replies to the connection and ends the connection after QUIT. `Session::reset()` clears the transaction while preserving the greeting and connection state. `Session::export()` returns the current raw DATA content.

### Actions and replies

Command actions implement `Action::handle(Session $session, string $argument, Configuration $config): Reply`. They return protocol results without writing to the connection. `Server` writes each reply once. The internal DATA processor returns `null` while receiving content, which produces no wire reply.

```php
use Cosmira\Connect\Status;

$reply = Status::SUCCESS->reply('Message received');

$reply->status; // Status::SUCCESS
(string) $reply; // "250 Message received"

(string) Status::SUCCESS->reply('smtp.example.com', 'AUTH PLAIN LOGIN');
// "250-smtp.example.com\r\n250 AUTH PLAIN LOGIN"
```

`Status` owns the codes and default messages. Custom text replaces the default message. `Reply` formats single-line and multiline results. The dispatcher checks the status enum instead of parsing a response string. The command registry is a map of command names to action classes, including STARTTLS, AUTH, and HELP. HELP uses the same registry. Actions receive the session, argument, and shared configuration directly.

### Commands

| Command | Behavior |
| --- | --- |
| HELO, EHLO | Record the client hostname and reset the transaction |
| MAIL FROM | Begin a transaction after a greeting, including `FROM:<>` |
| RCPT TO | Validate and add a recipient after MAIL; normalize Postmaster aliases before application policy |
| DATA | Begin message input after at least one accepted recipient |
| RSET | Clear the transaction, preserving the greeting |
| NOOP | Return `250` without changing state |
| VRFY | Return `252` without claiming a mailbox exists |
| STARTTLS | Upgrade the transport and require a fresh greeting |
| AUTH | Authenticate with PLAIN or LOGIN over TLS |
| HELP | List supported commands |
| QUIT | Return `221` and close the connection |

Commands are case-insensitive. DATA ends only on a line containing a single dot. Connect removes one leading dot from each dot-stuffed line. A line ending in a dot is ordinary message content. Multiple transactions can share a connection.

EHLO advertises STARTTLS and AUTH according to the transport and configured callbacks. `MAIL FROM AUTH=` is supported when AUTH has been advertised. Valid xtext is parsed and discarded as an untrusted submitter assertion. SMTPUTF8, SIZE parameters, and other ESMTP extensions are not implemented. Envelope paths have a 254-byte content limit and local parts a 64-byte limit. Quoted local parts and IP literals are supported; obsolete source routes are validated and ignored.

### Limits and failures

| Limit or failure | Behavior |
| --- | --- |
| Message size | 10 MiB by default, configured with `maxMessageBytes` |
| Size accounting | Decoded DATA bytes, including CRLF, excluding transparency dots and the terminator |
| Oversized message | Discard the spool, stop reading, send `421`, and close without waiting for the terminating dot |
| Recipients | `maxRecipients` distinct addresses per transaction; additional addresses return `452` |
| Command line | 512 bytes including CRLF; AUTH responses permit 12,288 bytes; advertised MAIL AUTH adds 500 bytes to MAIL |
| Pending input under backpressure | `maxPendingBytes`, then abort |
| Graceful close | `closeTimeout` seconds to flush the final reply, then abort |
| DATA buffer | First `bufferMemoryBytes` in RAM, then an automatically removed temporary file |
| TLS handshake | `tlsHandshakeTimeout` seconds, then close without plaintext fallback |
| AUTH failures | Five failed or canceled exchanges per connection, then close |
| DATA line | 1000 bytes including CRLF, excluding an extra transparency dot |
| Overlong line | Return `500` for commands or `552` for DATA, then close |
| Bare LF, embedded CR, or NUL | Reject the line with `554`, then close |
| Storage callback exception | Log a generic failure, return `451`, reset the transaction |
| Recipient callback exception | Log a generic failure, return `451`, preserve the envelope |
| CLI connections | At most `maxConnections` simultaneous connections |
| CLI idle timeout | `idleTimeout` seconds without incoming data, then `421` and close |

Incomplete messages spill to the system temporary directory instead of retaining the full DATA in RAM. Buffer failures are drained to the terminating dot and return `451` without invoking storage. At acceptance, `IncomingMessage::content` materializes the complete message as a string. Synchronous application callbacks block the event loop until they return. The listener enforces both inactivity and absolute connection deadlines. A connection cannot outlive `connectionTimeout` by trickling bytes or repeatedly completing commands and messages; reconnect to continue sending mail.

Connect is an application-facing SMTP receiver. Internet delivery, mailbox access through IMAP or POP3, spam filtering, DKIM, SPF, and DMARC belong to the surrounding mail infrastructure. The CLI defaults to loopback. Configure TLS, authentication policy, and application authorization before exposing a submission endpoint. See the [security guide](docs/security.md).

Protocol behavior follows the relevant command, DATA, and line-limit rules in [RFC 5321](https://www.rfc-editor.org/rfc/rfc5321). This package does not claim complete RFC conformance.

## Upgrade existing integrations

Set `hostname` to your public FQDN or address literal and use `Server::greeting()` for the initial reply. The default `localhost` is for development. Accepted `content` now includes a new `Received` trace. Avoid adding a second trace for the same SMTP hop in the Laravel storage callback.

Domainless `Postmaster` maps to `postmaster@{hostname}` when that address fits the 254-byte mailbox limit. Otherwise, the recipient callback receives the special address `postmaster` for application resolution. Postmaster local parts and domains are normalized to lowercase before the recipient callback. Provision these aliases and Postmaster for your served domains in the application. The normal recipient policy still applies.

Edit the inline array in `server.php` and launch it with `php server.php`. External configuration filenames and address arguments are no longer accepted. For an application entry point, pass the same settings to `new Configuration(...)` and run `Listener`, or use `new Server($session, $config)` for custom transport wiring. Automatic writes to the package's `tmp` directory have been removed.

Command actions have no constructor dependencies. Direct calls use `handle($session, $argument, $config)` and return `Reply` rather than strings. Compare `$reply->status` with `Status` and cast to string at the transport boundary. Replace `Status::response()` with `Status::reply()`. Custom reply text replaces the default text instead of being appended. `Server::handle()` continues to return the wire reply as a string.

Replace the socket data handler's `handle($chunk)` call with `receive($chunk)`. Remove any second write of the returned reply.

Replace `setAwaitingData(true)` with `beginData()`. Use `reset()` to abort a transaction. Custom `Session` implementations must implement the greeting mode, authentication policy, buffering, backpressure, peer address, TLS, authentication, restart, and abort methods declared by `Session`. `beginData()` accepts the memory threshold as an optional integer argument. `SessionData` supplies defaults for transports without TLS. `reset()` preserves authentication; `restart()` clears it.

Read accepted messages from `IncomingMessage` inside the callback. The session is empty after acceptance or a storage failure. `addMessageLine()` now appends CRLF to each line, including the final content line.

`MESSAGE` is no longer a wire command. Use DATA followed by content lines and a terminating dot.

## Verify changes

```shell
vendor/bin/phpunit
vendor/bin/pint --test
composer validate --strict
vendor/bin/psalm --no-cache --threads=1
```

### Load testing

See the [SMTP benchmark guide](benchmarks/README.md) for MIME attachment workloads, repeated runs, CPU/RSS time series, recovery waves, and probes that hold real concurrent connections. Requested client counts alone do not establish capacity.

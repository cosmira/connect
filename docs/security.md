# Configure STARTTLS and authentication

Connect supports STARTTLS with TLS 1.2 and TLS 1.3, SASL PLAIN, and AUTH LOGIN. Credential verification belongs to your application. Connect never accepts AUTH over plaintext.

## Start an authenticated receiver

Edit the `$config` array in `server.php`. Set `hostname`, `tls`, `onMessage`, `authenticate`, and `acceptRecipient` for your deployment. For example, the TLS entry uses a certificate and private key:

```php
$config['tls'] = new \Cosmira\Connect\Tls(
	certificate: '/etc/connect/fullchain.pem',
	privateKey: '/etc/connect/privkey.pem',
);
```

The `authenticate` callback accepts a username and password and returns a boolean. Connect accepts only `true`. Return `false` for invalid credentials. Throw if the identity provider is unavailable. The `onMessage` callback must persist the message before returning.

Run the receiver:

```shell
php server.php
```

The inline array is passed to `Configuration` using named argument unpacking. There is no configuration-file argument or loader. PHP rejects unknown arguments and invalid types. Semantic checks run once when the immutable configuration is created. `Listener` requires TLS and mandatory login whenever an authentication callback is configured.

`Tls` checks that the certificate and key are readable, parse correctly, and match before the listener starts. Supply the full certificate chain for your hostname. For an encrypted key, pass the passphrase as the third constructor argument. TLS configuration is immutable and can be shared across connections.

Use a trusted certificate in production. A client must verify both the certificate chain and the hostname. Restart the receiver after certificate renewal to reload its validated configuration. Keep private keys outside the repository and readable only by the service account.

## Authenticate Laravel users

In an Artisan command, create one configuration and run `Listener`. The callbacks below assume that `Mailbox` and `StoreIncomingMessage` are application classes.

```php
use App\Actions\StoreIncomingMessage;
use App\Models\Mailbox;
use Cosmira\Connect\Configuration;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Tls;
use Illuminate\Support\Facades\Auth;

$config = new Configuration(
	hostname: 'smtp.example.com',
	tls: new Tls('/etc/connect/fullchain.pem', '/etc/connect/privkey.pem'),
	onMessage: fn (IncomingMessage $message) => app(StoreIncomingMessage::class)->handle($message),
	acceptRecipient: fn (string $email): bool => Mailbox::where('address', $email)->exists(),
	authenticate: fn (string $username, string $password): bool => Auth::validate([
		'email' => $username,
		'password' => $password,
	]),
	idleTimeout: 300,
	tlsHandshakeTimeout: 30,
	closeTimeout: 5,
);

(new Listener($config))->run();
```

The low-level `Server` permits unauthenticated mail by default for incoming MX use. Call `requireAuthentication()` for submission. This method requires a configured authentication callback. `Listener` makes login mandatory when that callback is present.

Recipient authorization is strict: only boolean `true` accepts a mailbox. Boolean `false` returns `550`. An exception or unexpected return type returns `451` and logs a generic callback failure without changing accepted recipients. Declare a `bool` return type in the application callback; do not return a model, query builder, string, or promise.

Use credential validation without logging into an HTTP session. Long-lived workers handle unrelated SMTP clients in one process. Do not store the current user in a shared service or guard through `Auth::login()` or `Auth::attempt()`.

`IncomingMessage::$authenticatedIdentity` and `Session::getAuthenticatedIdentity()` contain the verified login username, or `null`. This identity is independent of the envelope sender and message headers. Enforce permitted sender addresses in your application policy. The recipient callback receives the session as its second argument when it needs the identity or envelope sender.

The credential callback is synchronous. Do not return a promise. Perform password hashing and account policy through the application's authentication service. Connect limits failed exchanges to five per connection and applies a shared per-IP budget through `Listener`.

The shared budget permits `maxAuthAttempts` exchanges per `authWindow` seconds (defaults: 10 per 60 seconds). A supported AUTH exchange consumes a slot before the first challenge, including successful, malformed, canceled, and abandoned exchanges. Reconnecting, changing usernames, or logging in successfully does not reset the budget. Exceeding it returns `454` and closes the connection before calling the credential provider. Denied attempts do not extend the window. The peer IP comes from the socket, never from HELO or a client-supplied header.

The limiter retains at most 10,000 peer addresses. When full, it rejects new addresses until entries expire instead of evicting active budgets. State belongs to one `Listener` and resets when that listener is recreated. Multiple workers or hosts require a shared application or infrastructure limit; this in-memory protection does not replace account-level or distributed throttling. Clients behind the same NAT share a budget, so size it for the deployment. Limit windows use a monotonic clock.

## Protocol behavior

Before TLS, EHLO advertises STARTTLS when the transport supports it. AUTH is omitted. After successful TLS and a fresh EHLO, STARTTLS disappears and AUTH advertises PLAIN and LOGIN when a credential callback exists.

STARTTLS requires EHLO and no active mail transaction. Connect discards buffered plaintext, suspends SMTP command processing during the handshake, and resets the greeting, authentication, and envelope after success. A failed handshake closes the connection without falling back to plaintext. A handshake has the configured `tlsHandshakeTimeout` deadline. If the idle timer expires during negotiation, Connect aborts without sending a plaintext reply.

DATA recognizes only CRLF line endings and a complete dot line as its terminator. Bare CR, bare LF, and NUL are rejected without delivery. If more bytes are already buffered after the terminator, Connect keeps the original delivery reply (`250` or `451`), then sends `421` and closes. That tail is never interpreted as a new transaction, even when it contains RSET, QUIT, or a partial command. This checks bytes already buffered before the reply; it cannot identify the intent of commands received later. Clients must wait for the DATA reply before continuing.

PLAIN accepts an initial response or a `334` challenge followed by the response. LOGIN accepts a username in the initial response or separate username and password challenges. Both mechanisms require TLS and EHLO. Passwords are validated as UTF-8. PLAIN permits an empty authorization identity or one matching the login username. Delegation to a different authorization identity is rejected.

During an AUTH challenge, `*` cancels authentication. Other input is interpreted as a SASL response, never as an SMTP command. Invalid base64 and malformed responses fail without calling the credential callback. The AUTH line limit is 12,288 bytes including CRLF. Ordinary command lines retain their 512-byte limit.

| Result | SMTP reply |
| --- | --- |
| Successful credentials | `235 2.7.0` |
| Invalid credentials | `535 5.7.8` |
| Credential provider exception | `454 4.7.0` |
| Shared AUTH budget exhausted | `454 4.7.0`, then close |
| AUTH over plaintext | `530 5.7.0` |
| MAIL before required authentication | `530 5.7.0` |
| Missing EHLO, repeated AUTH, or AUTH during a transaction | `503 5.5.1` |
| Unsupported mechanism | `504 5.5.4` |
| Malformed response or cancellation | `501` |

After five failed or canceled exchanges, Connect closes the connection after its final failure reply. Authentication survives RSET, HELO, EHLO, and completed message transactions. Each connection has its own identity. The credential callback receives no authorization identity to impersonate another account. `MAIL FROM AUTH=` assertions are parsed as xtext and discarded, including `AUTH=<>`; they do not change the connection identity or grant permission to use a sender address.

Credential, recipient, storage, and transport exceptions produce generic server log entries. Connect omits exception text and stack traces because an outer TCP callback frame can contain AUTH credentials from the same input chunk. Passwords are never included in `IncomingMessage`. Do not add raw SMTP input logging in the listener: AUTH contains credentials even when base64-encoded.

The implementation follows the STARTTLS state rules in [RFC 3207](https://www.rfc-editor.org/rfc/rfc3207), the AUTH exchange rules in [RFC 4954](https://www.rfc-editor.org/rfc/rfc4954), and PLAIN framing in [RFC 4616](https://www.rfc-editor.org/rfc/rfc4616). It does not implement SASL security layers, delegated identities, or SASLprep.

## Verify the deployment

Run the complete test suite on a host that permits local TCP connections:

```shell
vendor/bin/phpunit
vendor/bin/pint --test
composer validate --strict
vendor/bin/psalm --no-cache --threads=1
```

The integration group generates temporary certificates, starts the listener, and verifies real TLS, AUTH, delivery, timeout recovery, connection limits, and graceful-close deadlines. It verifies configurable deadlines using short test intervals. OpenSSL and `proc_open` are required. No certificate or private key is committed.

See [SMTP test comparison with Haraka](test-coverage.md) for the upstream scenarios used to expand these checks and the boundaries of the comparison.

Run protocol and configuration tests without opening sockets:

```shell
vendor/bin/phpunit --exclude-group integration
```

Production deployment also depends on durable application storage, recipient and sender authorization, certificate renewal, network access policy, cross-connection throttling, and process supervision. Benchmark the storage and authentication callbacks under your expected connection count: they block the event loop while running. Each incomplete DATA buffer retains at most `bufferMemoryBytes` before spilling to temporary disk. Reserve temporary disk space for `maxConnections` multiplied by `maxMessageBytes`. One connection owns at most one temporary DATA file. Full message strings exist during synchronous storage and may be retained by application code. Size the PHP memory limit for that callback and the bounded input and output queues.

## Handle slow and failed clients

`maxConnections` bounds all concurrent connections. `maxConnectionsPerIp` separately bounds each socket peer IP (10 by default) before sending the greeting or starting TLS. Excess connections close immediately, without reserving resources to flush a rejection reply. A slot is retained until the transport actually closes and is released on QUIT, peer disconnect, TLS failure, authentication lockout, DATA rejection, or timeout. Counter entries disappear when their count reaches zero. Limits belong to one listener process; NAT and proxy clients share the observed peer IP. No HELO, mail header, or asserted client address can change that IP.

`idleTimeout` limits inactivity. `connectionTimeout` separately caps the entire connection lifetime (600 seconds by default), starting when TCP is accepted. Incoming bytes, successful AUTH, and completed messages never extend this deadline. It covers slow greetings, SASL challenges, and incomplete DATA. At expiry, Connect deletes any DATA spool, stops reading, sends `421`, and closes within `closeTimeout`. During TLS negotiation it aborts without a plaintext reply. Legitimate clients must reconnect after the deadline; set the value high enough for the largest permitted message. These timers run on the event loop and cannot interrupt a blocking application callback.

A transport `write(false)` pauses incoming reads and command parsing. `drain` resumes the buffered command stream without duplicating or losing commands. Connect aborts if more than `maxPendingBytes` of pending input accumulates while output is blocked. It lets the final reply flush for at most `closeTimeout` seconds after QUIT, an authentication lockout, or another closing reply.

DATA uses `php://temp` with the configured `bufferMemoryBytes` threshold. The spool is temporary transport buffering, not durable application storage. Buffer files are closed and removed on reset, acceptance, failure, or disconnect. A write failure never produces a success acknowledgement: the receiver drains DATA and returns `451`.

If DATA exceeds `maxMessageBytes`, Connect discards the spool, stops reading, and sends `421` before closing. It does not wait for the terminating dot. The closing reply has the same `closeTimeout` deadline. This protects the receiver from an unbounded rejected upload, but `421` is a temporary failure: sending servers may retry delivery.

Before storage, Connect prepends one `Received` field with the configured server name, transport peer address, protocol, and UTC time. Hostile HELO text cannot insert trace fields. Use `Server::greeting()` so the initial identity agrees with EHLO and the trace. A public receiver's application must provide Postmaster delivery for its served domains and the normalized default alias `postmaster@{hostname}`. If that alias exceeds 254 bytes, the callback receives the special address `postmaster` instead. Resolve it to the application's Postmaster mailbox through the normal recipient policy.

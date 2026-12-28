# Tests, fuzzing, interoperability and coverage

Connect's test suite exercises the SMTP protocol surface, real TCP/TLS transport, process lifecycle, and compatibility with independent SMTP clients. Unit and protocol tests run without external services; socket and interoperability tests start real listeners on ephemeral ports.

## Test layout

| Area | Main test files | What is verified |
| --- | --- | --- |
| ESMTP protocol and replies | `SmtpProtocolTest`, `SmtpCompatibilityTest`, `ReplyTest`, `SmtpSessionTest` | Begin with `tests/SmtpProtocolTest.php`. Covers EHLO capabilities, SIZE/8BITMIME/SMTPUTF8/PIPELINING/ENHANCEDSTATUSCODES, HELO/EHLO hostname validation, HELP/VRFY/EXPN/NOOP/QUIT, reply formatting, and UTF8SMTP transport tags |
| Envelope and handlers | `SmtpEnvelopeTest`, `SmtpHandlersTest`, `SmtpFullCycleTest` | Strict path parsing, quoted local parts, source routes, address literals, UTF-8 validation, recipient limits and callback outcomes, DATA sequencing and dot transparency |
| Stream safety and backpressure | `SmtpStreamSafetyTest`, `ProductionSafetyTest`, `SlowConnection` | Fragmentation at every split, post-DATA pipelined tails, bare line endings and NUL rejection, dot-stuffing, spool spill and cleanup, pending input limits, graceful close deadlines, no credential leakage in error logs |
| AUTH and rate limiting | `SmtpSecurityTest`, `AuthLimiterTest` | PLAIN/LOGIN variants, strict base64, cancellation, five-failure lockout, per-IP and per-username budgets, replacement limiter injection, TLS-only verification, callback type/exception handling |
| Listener and transport | `ListenerTest`, `TlsTest`, `ProxyProtocolTest`, `ReactSessionTest`, `ConfigurationTest` | Connection limits, graceful shutdown, signature-driven stop, PROXY v1/v2 parsing and trust boundaries, certificate expiry and warnings, implicit TLS handshake, pending proxy handshake cleanup |
| Observability | `ObservabilityTest`, `RecordingLogger`, `AssertsErrorLogs` | PSR-3 structure, event ordering, metrics snapshots, no credentials/raw input in context, error_log fallback |
| Deterministic fuzzing | `FuzzTest` | Seeded property tests for parsers, sessions, AUTH decoding, and PROXY protocol |
| Real client interoperability | `InteropTest`, `tests/fixtures/interop-config.php` | Postfix `smtp-source`, `swaks`, and Python `smtplib` against a spawned listener |

All tests are PHPUnit 11 (`vendor/bin/phpunit --no-coverage`). Tests that open sockets or spawn processes carry `#[Group('integration')]`; run `vendor/bin/phpunit --no-coverage --exclude-group integration` for a pure in-process run. Integration tests skip cleanly when a required binary, extension, or `proc_open` is unavailable.

## Run the checks

```shell
composer validate --strict --no-interaction
composer audit --no-interaction
vendor/bin/pint --test
vendor/bin/psalm --no-cache --threads=1 --no-progress
vendor/bin/soda --no-ansi
vendor/bin/phpunit --no-coverage
```

The Laravel adapter has a separate suite in `packages/laravel`:

```shell
cd packages/laravel
composer update --prefer-dist --no-interaction
composer test
composer lint
vendor/bin/soda --no-ansi
```

For checks without local TCP connections:

```shell
vendor/bin/phpunit --no-coverage --exclude-group integration
```

Generate a local coverage report (PCOV or Xdebug must be installed; PCOV is assumed in this project's environment):

```shell
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-clover coverage/clover.xml
```

## Line coverage

`phpunit.xml` configures PCOV/Xdebug coverage for `src/`, with Clover output at `coverage/clover.xml` and text output to stdout. Coverage artifacts are ignored by git (`/coverage`). In CI the `coverage` job in `.github/workflows/phpunit.yml` runs the suite on PHP 8.4 with PCOV, prints the text report, and uploads `coverage/clover.xml`; the matrix jobs use `--no-coverage` so they do not require a coverage driver.

Measured locally on 2026-12-28 with PHP 8.5.11, PCOV 1.0.12, full suite including integration tests (410 tests, 9213 assertions):

| Metric | Coverage |
| --- | --- |
| Lines | 94.10% (1371/1457) |
| Methods | 83.56% (188/225) |
| Classes | 56.25% (18/32) |

The lower method and class percentages come from long-lived listener and socket integration paths that depend on live ReactPHP connections, handshakes, and OS signals: `Listener` (82.39% lines), `Connections\StartTlsAdapter` (78.57%), and `Connections\Tls` (93.02%). Those paths are exercised end-to-end in `SmtpTlsIntegrationTest`, `ListenerTest`, and `InteropTest`, but not every branch is executed in the single PHPUnit process that PCOV instruments. Protocol commands and parsers are near or at 100% line coverage (`Server` 98.32%, `Mail` 100%, `EnvelopePath` 94.20%, `ProxyProtocol` 95.49%).

Coverage numbers are from this repository state only; no external baseline is implied. Update this table with a fresh local or CI measurement when behavior changes.

## Deterministic fuzz and property tests

`tests/FuzzTest.php` uses fixed seed loops (`mt_srand` with `MT_RAND_MT19937`) and no random wall-clock budget, so failures reproduce exactly and runtime stays bounded in the ordinary suite. The tests assert invariants rather than exact output:

- **Envelope paths:** 300 seeded inputs mixing ASCII, control bytes, valid UTF-8, lone continuation bytes, overlong/surrogate/out-of-range sequences, quotes, and malformed brackets. `EnvelopePath::parse()` must never throw; accepted paths satisfy that ASCII results are printable, UTF-8 results are valid UTF-8 without control/format/line/paragraph separators, and enabling UTF-8 never changes an ASCII-only result (`test_envelope_path_fuzz_keeps_ascii_and_utf8_results_safe`).
- **SMTPUTF8 extraction:** targeted Unicode cases verify non-ASCII paths are rejected without `SMTPUTF8`, accepted with it, invalid UTF-8 sequences rejected, and quoted local parts normalized without altering ASCII behavior (`test_smtp_utf8_paths_require_the_extension_and_reject_invalid_sequences`).
- **SMTP sessions:** 80 seeds, up to 30 commands per session from a command alphabet mixed with random printable/control bytes, with whole or split chunks. The server must never throw; every emitted reply is a well-formed SMTP line set with plausible enhanced status codes; closed sessions accept no further input or produce more replies (`test_random_smtp_sessions_never_throw_and_reply_well_formed`).
- **AUTH base64 responses:** 120 seeds over base64 characters plus invalid bytes. AUTH must fail closed without authenticating; any callback invocation must receive non-empty strict-UTF-8 username and password; replies remain well-formed (`test_random_auth_responses_fail_closed_without_invalid_identities`).
- **PROXY protocol parser:** every byte split of v1 TCP4/TCP6/UNKNOWN and v2 PROXY IPv4/IPv6/LOCAL/TLV headers must produce identical completion and remainder. Separately, 250 seeded random byte streams fed in random chunk sizes must either complete with a valid IP (or `null` for UNKNOWN/LOCAL) or throw only `InvalidArgumentException` for malformed input; completion is idempotent (`test_proxy_protocol_parser_is_chunking_invariant_and_fails_only_with_invalid_argument`).

## Interoperability tests

`tests/InteropTest.php` starts a real Connect listener in a child PHP process using a temporary self-signed certificate generated at runtime and exercises it with three independent SMTP implementations. The child process writes accepted messages to JSON lines; tests clean up processes, temp files, and certificates in `tearDown`.

| Client | Tests and coverage |
| --- | --- |
| Postfix `/usr/libexec/postfix/smtp-source` (or `/usr/sbin/smtp-source`) | Multiple messages in one session, 8-bit content forwarding, and permanent `552` rejection when `maxMessageBytes` is exceeded |
| `swaks` | STARTTLS with PLAIN and LOGIN authentication over a verified TLS connection sending 8-bit text, and implicit TLS on a separate port with immediate AUTH |
| Python `smtplib` | EHLO feature parsing (`pipelining`, `size`, `8bitmime`, `enhancedstatuscodes`, `smtputf8`, `starttls`), 8-bit `sendmail`, STARTTLS/implicit TLS authentication modes, and pipelining `QUIT` after the DATA terminator |

The suite skips an individual test (or the whole class for missing OpenSSL/proc_open) when the corresponding binary is not installed, so `vendor/bin/phpunit` works without any optional tools. In CI, `.github/workflows/interop.yml` installs `postfix` and `swaks` on Ubuntu and runs `vendor/bin/phpunit --no-coverage tests/InteropTest.php` with PHP 8.4. Locally, `swaks` and Postfix tools were available and all interoperability cases passed.

## CI workflows

| Workflow | Scope |
| --- | --- |
| `phpunit.yml` | PHP 8.2, 8.3, 8.4, 8.5 × prefer-lowest/prefer-stable matrix, plus PCOV coverage job with Clover artifact |
| `quality.yml` | PHP 8.2–8.5 matrix: `composer validate --strict`, `composer audit`, benchmark Python tests, `pint --test`, `psalm` |
| `code-style.yml` | `pint --test` gate on push and pull request |
| `soda.yml` | Soda quality gate (`vendor/bin/soda --no-ansi`) on PHP 8.2–8.5 matrix |
| `interop.yml` | Postfix `smtp-source`, `swaks`, and Python `smtplib` integration tests |
| `laravel.yml` | Laravel adapter on PHP 8.2–8.5: PHPUnit, Pint, and Soda (`vendor/bin/soda --no-ansi`) |

## Haraka comparison (historical and current status)

An earlier review compared Connect's receiver, STARTTLS, AUTH, and cleanup scenarios against Haraka commit [`aaa425c31f31c2bf767e2179c72722bf84856f37`](https://github.com/haraka/Haraka/tree/aaa425c31f31c2bf767e2179c72722bf84856f37) (2026-11-05). Haraka's Node.js suite was inspected, not executed, and Haraka is not a dependency of Connect. The findings below are retained with their current resolution; they are scenario comparisons, not a feature-parity claim or measured coverage.

| Haraka source and scenario | Current Connect coverage and outcome |
| --- | --- |
| [connection.js: post-DATA command groups](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L1000) | Connect advertises PIPELINING (RFC 2920) and processes complete post-DATA commands after the delivery reply. `SmtpStreamSafetyTest::test_commands_buffered_after_data_follow_pipelined_semantics` covers another transaction, RSET, QUIT, partial commands, and overlong commands; `SmtpTlsIntegrationTest::test_pipelined_commands_after_the_data_terminator_deliver_a_second_message` verifies a second message over TLS. Storage failures remain failures with their `451` reply preserved. |
| [connection.js: bare LF in DATA](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L941) | `SmtpStreamSafetyTest::test_ambiguous_data_endings_cannot_inject_commands_at_any_tcp_split` checks LF-dot-CRLF, CR-dot-CRLF, LF-dot-LF, and CR-dot-CR at every split; NUL and command-line checks remain. Connect rejects ambiguous endings rather than normalizing them. |
| [transaction.js: raw byte preservation](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/transaction.js#L265) | `test_raw_content_survives_fragmentation_and_spilling_to_disk` checks non-UTF-8 content, absent header/body separator, folded headers, MIME boundaries, variably folded base64 attachments, dot transparency, and an empty message across chunk sizes 1, 7, 64, and 4096 with a 16-byte spool threshold; envelope metadata stays independent of headers. |
| [connection.js: repeated QUIT](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L440) | `SmtpStreamSafetyTest::test_two_quit_commands_produce_only_one_closing_reply` ensures only one closing reply is emitted and later input is ignored. |
| [connection.js: pause/resume and command scheduling](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L360) | `ProductionSafetyTest` checks stopped parsing, repeated backpressure, order-preserving drain, pending input caps, and preservation of an accepted DATA reply when a closing reply follows under backpressure. Connect uses an iterative command parser. |
| [connection.js: disconnect cleanup](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L420) | `ProductionSafetyTest::test_disconnect_discards_incomplete_data_without_delivery` verifies cleanup after DATA spilled to disk, no delivery, and ignored input after close. Connect now also bounds PROXY header reads with `tlsTimeout`, cancels pending PROXY handshakes on shutdown, and cleans per-IP slots on every close path (`ListenerTest`, `SmtpTlsIntegrationTest`). |
| [tls_socket.js: upgrade failures and cleanup](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/tls_socket.js) | Real-socket tests cover failed/timed-out TLS, certificate hostname verification, concurrent clients, no plaintext fallback, repeated disconnects during pending STARTTLS, TLS 1.2 support, idle/absolute deadlines during TLS, and implicit TLS from connect (`SmtpTlsIntegrationTest`). |
| [plugins/tls.js: STARTTLS injection](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/plugins/tls.js#L62) | `SmtpSecurityTest` and `SmtpTlsIntegrationTest`: buffered plaintext is discarded before TLS, a fresh EHLO is required, and previous envelope and identity are cleared; pipelined plaintext cannot authenticate after the upgrade. |
| [plugins/auth/auth_base.js: PLAIN, LOGIN, credentials, and reauthentication](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/plugins/auth/auth_base.js) | Covered: challenge variants, malformed base64, cancellation, provider failure, identity isolation, repeated AUTH rejection, no plaintext verification, delegated authorization identity rejection, and no password retention. Shared per-IP and per-username budgets cover reconnects, abandoned challenges, and attempts across peers (`SmtpSecurityTest`, `AuthLimiterTest`, `SmtpTlsIntegrationTest`). |
| [connection.js: Received/header injection](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L588) | `SmtpCompatibilityTest` checks trusted peer metadata, hostile HELO rejection, configured hostname, and untouched original headers. Connect does not perform reverse DNS or copy client-controlled Message-ID into logs. SMTPUTF8 trace headers use only normalized hostname/peer and protocol tags. |
| [record_envelope_addresses.js](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/plugins/record_envelope_addresses.js) | Connect exposes the envelope in `IncomingMessage` rather than injecting X-Envelope headers. Raw-content tests verify message headers do not replace the SMTP envelope. |

### Scope boundaries

Connect now implements the receiver transport pieces that earlier reviews noted as missing: PIPELINING with pipelined-tail execution, PROXY protocol v1/v2 behind `trustedProxies`, implicit TLS/SMTPS, graceful shutdown with `421 4.3.2`, certificate expiry checks, PSR-3 logging with lifecycle events and metrics, pluggable per-IP/per-username auth limiting, and SMTPUTF8/8BITMIME with hardened trace headers.

Haraka also covers outgoing queues and bounces, a plugin system, MIME transformations, antivirus and credential-leak scanning, HTTP administration, XCLIENT, client certificates, CRAM-MD5/SCRAM/XOAUTH2 authentication, and clustered restarts. Those are intentionally outside Connect's scope as a lean inbound SMTP receiver library. Recipient and sender authorization, durable storage, TLS termination at an upstream proxy, and distributed account limits belong to the integrating application or companion packages.

This review does not prove resistance to every SMTP-smuggling technique. The post-DATA handling covers pipelined tails as required by RFC 2920, while strict line-ending, dot-transparency, malformed-path, and fuzz tests cover the separate parsing boundaries.

# SMTP test comparison with Haraka

Reviewed Haraka commit [`aaa425c31f31c2bf767e2179c72722bf84856f37`](https://github.com/haraka/Haraka/tree/aaa425c31f31c2bf767e2179c72722bf84856f37), dated 2026-11-05. The repository was cloned separately into `/tmp/connect-haraka-review`; it is not a dependency of Connect. Haraka's Node.js suite was inspected, not executed.

The comparison concerns Connect's SMTP receiver, STARTTLS, AUTH, and transport cleanup. It is a scenario review, not a measured line-coverage percentage or a claim of feature parity. Tests added to Connect exercise its public protocol and message callback; they do not copy Haraka's plugin architecture.

## Finding and fix

Commands already buffered after the DATA terminator could execute as a second transaction. A regression test reproduced delivery of a second message from one input block.

Connect now preserves the first transaction's actual reply, then sends `421` and closes if a tail remains buffered. The tail cannot start a transaction or change the first delivery result. Haraka rejects such commands with individual `503` replies; Connect uses a bounded closing reply because it does not advertise PIPELINING. Tests cover accepted and failed storage, partial and overlong tails, backpressure, and a real authenticated TLS connection.

Normal clients can reuse the connection by waiting for the DATA reply. The existing all-split TCP test now sends QUIT after that reply rather than assuming post-DATA pipelining is supported.

## Scenario map

| Haraka source and scenario | Connect coverage and outcome |
| --- | --- |
| [connection.js: post-DATA command groups](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L1000) | **Fixed.** `SmtpStreamSafetyTest::test_commands_buffered_after_data_cannot_start_another_transaction` covers another message, RSET/MAIL, QUIT, an incomplete command, and an overlong command. A separate test preserves `451` on storage failure. |
| [connection.js: bare LF in DATA](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L941) | **Expanded.** `SmtpStreamSafetyTest::test_ambiguous_data_endings_cannot_inject_commands_at_any_tcp_split` checks LF-dot-CRLF, CR-dot-CRLF, LF-dot-LF, and CR-dot-CR at every two-chunk split. Existing NUL and command-line checks remain. |
| [transaction.js: raw byte preservation](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/transaction.js#L265) | **Expanded.** `test_raw_content_survives_fragmentation_and_spilling_to_disk` checks non-UTF-8 content, absent header/body separator, folded headers, MIME boundaries, variably folded base64 attachments, dot transparency, and an empty message. It uses chunk sizes 1, 7, 64, and 4096 and a 16-byte spool threshold; envelope metadata stays independent of headers. |
| [connection.js: repeated QUIT](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L440) | **Added.** `test_two_quit_commands_produce_only_one_closing_reply` checks that subsequent commands cannot produce another reply. |
| [connection.js: pause/resume and command scheduling](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L360) | Existing `ProductionSafetyTest` checks stopped parsing, repeated backpressure, resumed command order, and the input cap. **Added:** preservation of an accepted DATA reply when the post-DATA closing reply follows under backpressure. Connect uses an iterative command parser. |
| [connection.js: disconnect cleanup](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L420) | **Added.** `ProductionSafetyTest::test_disconnect_discards_incomplete_data_without_delivery` verifies cleanup after DATA has spilled to disk, no delivery, and ignored input after close. Connect has no PROXY timer. |
| [tls_socket.js: upgrade failures and cleanup](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/tls_socket.js) | Existing real-socket tests cover failed and timed-out TLS, certificate hostname verification, concurrent clients, and no plaintext fallback. **Added:** repeated peer disconnects during pending STARTTLS followed by a successful authenticated connection. |
| [plugins/tls.js: STARTTLS injection](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/plugins/tls.js#L62) | Already covered by `SmtpSecurityTest` and `SmtpTlsIntegrationTest`: buffered plaintext is discarded before TLS, a new EHLO is required, and the previous envelope and identity are cleared. |
| [plugins/auth/auth_base.js: PLAIN, LOGIN, credentials, and reauthentication](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/plugins/auth/auth_base.js) | Already covered: challenge variants, malformed base64, cancellation, provider failure, identity isolation, repeat AUTH rejection, and no plaintext verification. Connect rejects delegated authorization identities and never retains passwords. Shared per-IP budgets additionally cover reconnects and abandoned LOGIN challenges. |
| [connection.js: Received/header injection](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/connection.js#L588) | Existing `SmtpCompatibilityTest` checks trusted peer metadata, hostile HELO, configured hostname, and untouched original headers. Connect does not perform reverse DNS or copy client-controlled Message-ID into logs. |
| [record_envelope_addresses.js](https://github.com/haraka/Haraka/blob/aaa425c31f31c2bf767e2179c72722bf84856f37/test/plugins/record_envelope_addresses.js) | Connect exposes the envelope in `IncomingMessage` rather than injecting X-Envelope headers. Raw-content tests verify that message headers do not replace the SMTP envelope. |

## Scope boundaries

The follow-up envelope and listener audit added `SmtpEnvelopeTest` for quoted paths and escapes, source routes, length boundaries, invalid literals, all ASCII control bytes in quoted local parts and domains, VT/FF path separators, and strict recipient-callback results. The shared parser replaces `FILTER_VALIDATE_EMAIL`; malformed addresses never reach recipient authorization. Unexpected callback return types produce `451` and preserve accepted recipients.

`ListenerTest` checks independent IPv4/IPv6 peer budgets and repeated close events through the listener's connection event. Real TCP/TLS tests additionally verify per-IP rejection before greeting and slot recovery after QUIT, abrupt disconnect, failed and abandoned handshakes, idle and absolute deadlines, oversized DATA, and AUTH lockout. The existing global connection-limit test remains in place.

Haraka also tests outgoing queues and bounces, plugins, MIME transformations, antivirus and credential-leak scanning, HTTP administration, PROXY/XCLIENT, implicit SMTPS, client certificates, CRAM-MD5, and clustered restarts. Those are not implemented or advertised by Connect and were not added as speculative features. Recipient and sender authorization, durable storage, and distributed account limits belong to the integrating application.

This review does not prove resistance to every SMTP-smuggling technique. The new post-DATA check covers an already-buffered command tail; later input cannot reliably be classified by sender intent. The strict line-ending and dot-transparency tests cover the separate parsing boundary.

## Run the checks

```shell
vendor/bin/phpunit
vendor/bin/pint --test
vendor/bin/psalm --no-cache --threads=1
```

For checks without local TCP connections:

```shell
vendor/bin/phpunit --exclude-group integration
```

## Line coverage

`phpunit.xml` enables PCOV/Xdebug collection for `src/` and writes Clover XML plus a text summary. The `coverage` job in `.github/workflows/phpunit.yml` runs the full suite with PCOV and uploads `coverage/clover.xml` as an artifact. Regular matrix jobs pass `--no-coverage` so they do not require a coverage driver.

Measured locally on 2026-12-28 with PHP 8.5.11 and PCOV, full suite (393 tests, 5408 assertions):

| Metric | Coverage |
| --- | --- |
| Lines | 93.95% (1366/1454) |
| Methods | 82.51% (184/223) |
| Classes | 56.25% (18/32) |

The lower percentage classes are listener and socket integration paths that depend on live ReactPHP connections and signal handling; their behaviour is exercised by the `integration` test group rather than every branch being instrumented in-process.

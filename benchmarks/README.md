# SMTP load experiments

These tools measure Connect on loopback. They are not part of the SMTP runtime and require no additional Python packages. Run them from the repository root with PHP dependencies installed (`composer install`), PHP 8.2+ with `openssl`, `pcntl` and `posix`, Python 3.10+, and the `openssl` CLI. Postfix `smtp-source` is only required by the legacy `smtp.py` suites.

Process resource sampling uses macOS libproc or Linux `/proc`. On Apple Silicon, CPU counters are converted from Mach ticks using the host timebase. Every legacy suite calibrates that conversion against Python's process CPU clock before starting.

## Scenario benchmarks

`scenarios.py` covers STARTTLS, AUTH, large MIME, mixed soak and multi-process scaling. Every command needs a **fresh** `--output` directory; results, telemetry and ephemeral self-signed TLS certificates are written there and are never committed. `--quick` and `BENCH_QUICK=1` scale workload sizes and durations down for smoke runs.

```shell
python3 benchmarks/scenarios.py tls --output /tmp/connect-bench-tls
python3 benchmarks/scenarios.py auth --output /tmp/connect-bench-auth
python3 benchmarks/scenarios.py mime --size 2 --output /tmp/connect-bench-mime
python3 benchmarks/scenarios.py soak --duration 30 --output /tmp/connect-bench-soak
python3 benchmarks/scenarios.py multiprocess --output /tmp/connect-bench-multi
python3 benchmarks/scenarios.py all --quick --output /tmp/connect-bench-all
BENCH_QUICK=1 python3 benchmarks/scenarios.py all --output /tmp/connect-bench-quick
```

| Scenario | Defaults (normal / `--quick`) | What it measures and checks |
| --- | --- | --- |
| `tls` | 4 / 2 clients, 200 / 40 messages per client, 16 KiB body | STARTTLS handshake stages (`connect_ms`, `ehlo_ms`, `tls_ms`, post-TLS `ehlo_ms`, total setup) and post-TLS delivery throughput and latency. Trace protocol must be `ESMTPS`; exact stored-body SHA-256 and byte count are verified. |
| `auth` | 4 / 2 clients, 50 / 20 messages per login, PLAIN and LOGIN, `--auth-limit 10` | TLS + AUTH PLAIN/LOGIN delivery against the `authenticate` callback (trace `ESMTPSA`, authenticated identity, `auth_calls`/`auth_successes`/`auth_failures`, auth-handshake latency). Then a rate-limit probe: failed logins receive `535` until the limiter's threshold (quick `max(1, limit // 2)` = 5, normal `limit * 2` = 20), after which valid rechecks (2 / 5) must receive `454` and the connection must close. Measures `535` failure and `454` throttle response latency. AUTH is only advertised after STARTTLS. |
| `mime` | 2 / 1 clients, 20 / 2 messages per client, 1.0 / 0.1 MiB attachment (`--size`, >0 and <=256 MiB) | Delivery of a multipart/mixed message with UTF-8 `8bit` text and a base64 binary attachment. Reports msg/s, MiB/s and p50/p95 latency; server `maxMessageBytes` is set to `max(10 MiB, payload + 1 MiB)`. The full stored body SHA-256 and byte count are checked against the fixture. |
| `soak` | 30 / 2 seconds (`--duration`), 6 / 3 clients total split evenly across plain, TLS and AUTH (LOGIN) | Sustained mixed load. Plain/TLS workers use `server-open` (TLS only) and AUTH workers use `server-auth` (TLS + `authenticate`), because an auth-enabled receiver requires AUTH for all mail. Reports delivered messages, msg/s, MiB/s, error rate, delivery p50/p95/p99, and RSS sampled every 0.2 s as the sum of both PHP processes (min/max/last/samples, bound 768 MiB). Verifies per-server acceptance, zero auth failures, checksums and zero mismatches. Each worker starts a fresh connection per cycle: EHLO, optional STARTTLS and AUTH, MAIL/RCPT/DATA, then QUIT; a failed cycle is recorded and the next cycle starts fresh. |
| `multiprocess` | `--mode servers\|clients\|both`; instances `[1,2,4]` / `[1,2]`; client processes `[1,2,4]` / `[1,2]`; 4 / 2 clients; 1000 / 100 messages | Server scaling starts N separate PHP receivers on dynamically allocated free ports and sends the same workload to each. Client scaling starts one receiver and N synchronized local worker processes. Reports aggregate msg/s, speedup relative to 1, and scaling efficiency (`100 * speedup / N`); `1` must be in every list. Children run in their own process groups and are terminated in `finally`; workers have a bounded timeout. |

Each scenario directory contains `result.json`, `environment.json`, an ephemeral `tls/` keypair (key mode `0600`), and per-server `server-config.json`, `php.csv`, `summary.json` and `server.stderr`. `all` runs every scenario into subdirectories and writes a combined `results.md` (summary table, plus errors for failed scenarios). Scenario servers use `scenario_server.php`, which records protocol, auth, byte counts, checksums and telemetry.

Quick runs are smoke checks, not performance measurements: their small samples are noisy and can show poor multi-process efficiency. Self-signed certificates are generated with `openssl req` for each run and validated by the Python client using that run's certificate. All load is loopback/CPU/disk-cache dependent.

## Legacy load suites

Use a fresh output directory for each command. Run suites sequentially so they do not compete for CPU and disk.

```shell
python3 benchmarks/smtp.py --suite smoke --output /tmp/connect-load-smoke
python3 benchmarks/smtp.py --suite repeat --output /tmp/connect-load-text
python3 benchmarks/smtp.py --suite attachments --output /tmp/connect-load-attachments
python3 benchmarks/smtp.py --suite soak --output /tmp/connect-load-soak
python3 benchmarks/capacity.py --mode idle --output /tmp/connect-capacity-idle
python3 benchmarks/capacity.py --mode data --output /tmp/connect-capacity-data
```

Pass `--source /path/to/smtp-source` when the binary is not at macOS's `/usr/libexec/postfix/smtp-source`. `smtp.py` also accepts `--quick` (or `BENCH_QUICK=1`) to scale counts and durations down for smoke runs; `smoke` stays a single small 2-client, 4-message check.

The smoke suite checks the installed generator's wire format and MIME integrity. This host's `smtp-source -F` adds one extra CRLF before its DATA terminator. The expected checksum includes that byte sequence. A different generator version can fail this check; inspect `first-mismatch.eml` before interpreting a mismatch as a server defect.

## Workloads

| Suite | Work |
| --- | --- |
| `repeat` | Five interleaved repetitions at 20, 100, and 250 clients. Each sends 10,000 messages with a 64-KiB text body. |
| `attachments` | Five interleaved repetitions of 500 messages with a 1-MiB binary attachment and 100 messages with a 5-MiB attachment, at 100 clients. Then five runs of 100 messages with 1-MiB attachments at 20 clients using `fsync`. |
| `soak` | Five waves of 100 messages with 1-MiB attachments in the same receiver process, with five seconds of idle recovery after each wave. No forced GC or process restart between waves. |
| `explore` | One exploratory run at each requested concurrency from 1 through 1500. This does not establish a capacity limit: check the observed connection peak. |
| `profile` | Separate native CPU profile of MIME reception on macOS. Exclude its timings from unprofiled performance results. |

The capacity tool holds real connections open instead of relying on the generator's requested concurrency. `idle` keeps them idle and checks NOOP responsiveness. `data` starts DATA and sends about 97 KiB per connection without the terminating dot, forcing temporary-file spooling; it checks responsiveness through a separate control connection. It stops at the first failing step and records that failure rather than counting stalled sessions as capacity. Short capacity probes are not long-duration stability tests or delivery throughput measurements.

## Measurement

- Receiver: PHP memory limit 512 MiB, PCOV disabled, CLI OPcache enabled. The selected event-loop backend is unchanged.
- Test connection limits: 4096 total and per IP. The production launcher's defaults are unchanged. This allows the experiment to reach the environment's actual limit.
- Native process samples every 50 ms: receiver and generator RSS, macOS physical footprint, and CPU deltas. `100%` CPU means one logical core. Sampled peaks can miss shorter spikes; `wait4` additionally records kernel high-water RSS for completed child processes.
- PHP telemetry every 100 ms: accepted messages, stored bytes, active/peak connections, heap bytes in use, allocated heap pages, and allocator peak.
- Each delivery run has one second of idle baseline and five seconds of recovery in the same process. The report distinguishes live PHP heap from allocated heap and OS RSS; a freed PHP object does not imply that RSS returns to baseline.
- Timing starts before the generator starts and ends when it exits after SMTP replies. File and attachment verification runs afterwards and is excluded from throughput time.
- Every stored EML is verified against the exact input checksum after removing Connect's own Received field. An attachment is also decoded and checked against its original binary length and SHA-256. File count and server acceptance count must match the requested message count. Failed generator exit or receiver errors invalidate the result.
- Ordinary storage writes one EML per message without `fsync`. The separate `fsync` workload calls both `fflush` and `fsync` before acknowledging a message. This is a different workload, not a directly controlled speed comparison with the 100-client run.

`resources.csv` and `php.csv` are the raw time series. `result.json` contains per-run metrics, commands, counts, checksums, errors, CPU averages, and memory recovery. The suite's `results.json` contains all completed stages. Generated message files are removed only after the stage finishes; telemetry and a first mismatching message are retained.

## Bounds and interpretation

These scripts only bind loopback and use generated temporary mail. They stop a load stage after 180 seconds, stop sampling at 768 MiB RSS per measured process, and require at least 4 GiB of free disk before a stage. A failing stage stops escalation. Capacity probes also stop a receiver that floods its error log.

Loopback, filesystem cache, background machine activity, synchronous storage, and one event-loop thread affect the numbers. The legacy `smtp.py` and `capacity.py` suites do not exercise TLS or AUTH; the `scenarios.py` suite covers those paths separately. The receiver performs no MIME parsing, antivirus scanning or database writes in any of these experiments. These paths need separate experiments before making production sizing claims. A requested `-s 1500` is not evidence of 1500 live connections; use the observed peak and capacity probes.

With StreamSelectLoop, the limit is the highest file descriptor number passed to `stream_select`, not just the number of sockets. Temporary DATA files contribute to that number. ReactPHP documents this [backend limitation and alternative loops](https://reactphp.org/event-loop/#streamselectloop). Report a failure at that boundary instead of treating unresponsive connections as successful capacity.

## Reports and harness checks

```shell
python3 -m unittest discover -s benchmarks -p 'test_*.py'
python3 benchmarks/report.py --runs /tmp/connect-load-text /tmp/connect-load-attachments /tmp/connect-load-soak --evidence /tmp/connect-capacity-idle /tmp/connect-capacity-data --output /tmp/connect-report
```

The report excludes failed runs from throughput and resource aggregates, retains their errors, and never substitutes partial deliveries for a successful workload. Suites record source checksums and the PHP/event-loop version at startup. Older evidence without a startup manifest cannot prove that its source matches a later run. `test_bench.py` adds deterministic tests for the scenario helpers (reply/EHLO parsing, dot-stuffing, MIME fixture integrity, TLS key permissions, config validation, summaries and metrics) without starting a receiver.

Capacity probes verify every idle client's NOOP reply and compare client counts with receiver telemetry. DATA probes check held connections and a separate control connection. Both include idle baseline and recovery resource samples. Use `--targets 2 4` for a small harness check; normal runs continue to the first failing step. A successful step and a failed step bracket capacity for that workload; they do not establish a universal safe production maximum.

The [11–12 November 2026 results](results/2026-11-12/README.md) include throughput, CPU/RSS recovery, held-connection limits, and archived raw evidence.

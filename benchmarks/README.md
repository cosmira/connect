# SMTP load experiments

These tools measure one Connect receiver on loopback. They are not part of the SMTP runtime and require no additional Python packages. Run them from the repository root with PHP dependencies installed, Python 3.10+, and Postfix `smtp-source`.

Process resource sampling uses macOS libproc or Linux `/proc`. On Apple Silicon, CPU counters are converted from Mach ticks using the host timebase. Every suite calibrates that conversion against Python's process CPU clock before starting.

## Run

Use a fresh output directory for each command. Run suites sequentially so they do not compete for CPU and disk.

```shell
python3 benchmarks/smtp.py --suite smoke --output /tmp/connect-load-smoke
python3 benchmarks/smtp.py --suite repeat --output /tmp/connect-load-text
python3 benchmarks/smtp.py --suite attachments --output /tmp/connect-load-attachments
python3 benchmarks/smtp.py --suite soak --output /tmp/connect-load-soak
python3 benchmarks/capacity.py --mode idle --output /tmp/connect-capacity-idle
python3 benchmarks/capacity.py --mode data --output /tmp/connect-capacity-data
```

Pass `--source /path/to/smtp-source` when the binary is not at macOS's `/usr/libexec/postfix/smtp-source`.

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

Loopback, filesystem cache, background machine activity, synchronous storage, and one event-loop thread affect the numbers. The receiver performs no MIME parsing, antivirus scanning, database writes, TLS, or AUTH in these load experiments. Those paths need separate experiments before making production sizing claims. A requested `-s 1500` is not evidence of 1500 live connections; use the observed peak and capacity probes.

With StreamSelectLoop, the limit is the highest file descriptor number passed to `stream_select`, not just the number of sockets. Temporary DATA files contribute to that number. ReactPHP documents this [backend limitation and alternative loops](https://reactphp.org/event-loop/#streamselectloop). Report a failure at that boundary instead of treating unresponsive connections as successful capacity.

## Reports and harness checks

```shell
python3 -m unittest discover -s benchmarks -p 'test_*.py'
python3 benchmarks/report.py --runs /tmp/connect-load-text /tmp/connect-load-attachments /tmp/connect-load-soak --evidence /tmp/connect-capacity-idle /tmp/connect-capacity-data --output /tmp/connect-report
```

The report excludes failed runs from throughput and resource aggregates, retains their errors, and never substitutes partial deliveries for a successful workload. Suites record source checksums and the PHP/event-loop version at startup. Older evidence without a startup manifest cannot prove that its source matches a later run.

Capacity probes verify every idle client's NOOP reply and compare client counts with receiver telemetry. DATA probes check held connections and a separate control connection. Both include idle baseline and recovery resource samples. Use `--targets 2 4` for a small harness check; normal runs continue to the first failing step. A successful step and a failed step bracket capacity for that workload; they do not establish a universal safe production maximum.

The [11–12 November 2026 results](results/2026-11-12/README.md) include throughput, CPU/RSS recovery, held-connection limits, and archived raw evidence.

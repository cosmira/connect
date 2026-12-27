# SMTP benchmark results

154,000 verified deliveries; 17.23 GiB written as EML files. Throughput excludes post-run checksum verification.

Loopback, one PHP process, cached filesystem writes unless marked fsync. CPU 100% means one logical core. These results do not include TLS, AUTH, MIME parsing, or application/database work.

| Workload | Clients requested / observed | Runs | Delivered | Median seconds | Messages/s median [range] | Payload MiB/s median |
| --- | --- | --- | --- | --- | --- | --- |
| text64k / files / 1 waves | 20 / 20 | 5/5 | 50000 | 11.65 | 858.5 [837.2–882.2] | 53.90 |
| text64k / files / 1 waves | 100 / 100 | 5/5 | 50000 | 12.40 | 806.4 [640.0–850.0] | 50.63 |
| text64k / files / 1 waves | 250 / 250 | 5/5 | 50000 | 12.88 | 776.2 [699.6–787.4] | 48.73 |
| attachment1m / files / 1 waves | 100 / 100 | 5/5 | 2500 | 58.19 | 8.6 [7.9–8.7] | 11.76 |
| attachment5m / files / 1 waves | 100 / 75 | 5/5 | 500 | 60.21 | 1.7 [1.6–1.7] | 11.36 |
| attachment1m / fsync / 1 waves | 20 / 20 | 5/5 | 500 | 11.44 | 8.7 [8.7–8.9] | 11.97 |
| attachment1m / files / 5 waves | 100 / 52 | 1/1 | 500 | 58.30 | 8.6 [8.6–8.6] | 11.74 |

## Receiver memory and CPU

RSS is in MiB. Load averages are sample means. CPU mean uses exact process CPU time / wall time; 100% is one logical core. Kernel peak includes the process lifetime, while load min/mean are 50-ms samples.

| Workload / clients | Baseline RSS mean | Load RSS min / mean | Kernel peak RSS | Recovery RSS mean | Load CPU min / mean / max % | Recovery CPU mean % | Final PHP heap used / allocated MiB |
| --- | --- | --- | --- | --- | --- | --- | --- |
| text64k / files / 20 / 1 waves | 31.6 | 31.5 / 32.4 | 32.5 | 32.4 | 4.9 / 92.7 / 100.2 | 0.19 | 0.73 / 4.0 |
| text64k / files / 100 / 1 waves | 31.7 | 31.7 / 35.1 | 36.3 | 35.3 | 3.3 / 90.7 / 100.3 | 0.21 | 0.81 / 6.0 |
| text64k / files / 250 / 1 waves | 31.6 | 31.5 / 39.2 | 40.0 | 39.9 | 2.3 / 91.6 / 100.1 | 0.19 | 0.98 / 10.0 |
| attachment1m / files / 100 / 1 waves | 31.6 | 25.3 / 33.6 | 39.2 | 32.4 | 0.2 / 96.8 / 103.2 | 0.20 | 0.81 / 6.0 |
| attachment5m / files / 100 / 1 waves | 31.7 | 31.7 / 32.8 | 46.8 | 32.9 | 0.0 / 97.3 / 102.7 | 0.17 | 0.79 / 4.0 |
| attachment1m / fsync / 20 / 1 waves | 31.7 | 31.6 / 33.4 | 34.9 | 33.4 | 34.1 / 97.7 / 100.3 | 0.21 | 0.73 / 4.0 |
| attachment1m / files / 100 / 5 waves | 31.7 | 31.7 / 34.9 | 36.5 | 35.1 | 47.6 / 98.2 / 101.1 | 0.23 | 0.76 / 6.0 |

## Generator resources

| Workload / clients | Load RSS min / mean / kernel peak MiB | CPU min / mean / max % |
| --- | --- | --- |
| text64k / files / 20 / 1 waves | 0.1 / 4.2 / 4.3 | 0.4 / 20.6 / 35.8 |
| text64k / files / 100 / 1 waves | 0.6 / 9.2 / 9.3 | 0.0 / 19.1 / 50.1 |
| text64k / files / 250 / 1 waves | 0.6 / 17.7 / 18.9 | 0.0 / 18.8 / 56.0 |
| attachment1m / files / 100 / 1 waves | 0.6 / 10.0 / 10.8 | 0.0 / 1.6 / 99.6 |
| attachment5m / files / 100 / 1 waves | 0.6 / 20.6 / 21.8 | 0.0 / 1.1 / 86.0 |
| attachment1m / fsync / 20 / 1 waves | 0.6 / 5.7 / 5.8 | 0.0 / 1.8 / 50.1 |
| attachment1m / files / 100 / 5 waves | 0.6 / 7.2 / 7.8 | 0.0 / 1.7 / 51.1 |

## Recovery waves in one receiver

| Wave | Seconds | RSS before / at completion / after 5 s MiB |
| --- | --- | --- |
| 1 | 11.63 | 31.7 / 34.9 / 34.9 |
| 2 | 11.35 | 34.9 / 35.1 / 35.1 |
| 3 | 11.61 | 35.1 / 35.2 / 35.2 |
| 4 | 11.88 | 35.2 / 35.2 / 35.2 |
| 5 | 11.83 | 35.2 / 35.2 / 35.2 |

## Measurement limits

CPU intervals crossing a phase boundary are excluded from phase sample statistics. Exact load CPU means use process CPU counters across the timed run. Kernel RSS peaks can exceed sampled peaks; CPU maxima are sampled.

An RSS plateau is not proof against long-duration leaks. Heap usage, allocated pages, and OS RSS measure different things. A report-time source manifest cannot prove historical source identity for runs without a startup manifest.

## Held connection capacity

These are workload-specific brackets on this host/backend, not safe production limits. DATA connections hold spooled messages open; idle clients must answer NOOP.

| Mode | Last passing connection count | First failing requested count |
| --- | --- | --- |
| idle | 1010 | 1020 |
| data | 500 | 510 |

## Failed or interrupted runs (excluded from throughput)

- 06-attachment1m-c100-files: Execution interrupted before generator completion; no throughput or delivery verdict.; stored 419 messages.

[Full summary](summary.json) · [Raw resource/heap time series, errors and profiles](raw-evidence.zip)

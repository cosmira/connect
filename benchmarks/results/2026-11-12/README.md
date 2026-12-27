# SMTP load results — 11–12 November 2026

The original 1,000-message / 20-client check was insufficient for sizing. The completed workloads now contain **154,000 verified deliveries and 17.23 GiB of EML writes**. See the [full tables](results.md), [machine-readable results](summary.json), and [raw time series, logs and profile](raw-evidence.zip).

## Environment and scope

macOS 26.5.2, ARM64, eight logical cores; PHP 8.5.11 with CLI OPcache enabled and PCOV disabled; ReactPHP StreamSelectLoop; loopback networking. Test-only connection limits were raised to 4,096. Runtime defaults were unchanged. Stored MIME files were verified by checksum, including binary attachment content. MIME parsing, application/database callbacks, TLS and AUTH were outside the timed workloads.

The text suite interleaves five repetitions at each concurrency. Attachment repeats were interrupted and completed in a later session; the interrupted stage remains visible and is excluded from successful metrics. Background activity was not isolated. Older runs lack startup source checksums; the report-time source manifest cannot prove historical source identity. These measurements describe this working tree and host, not an immutable release certification or a controlled comparison between implementations.

## Findings

- Text with a 64-KiB body: median **858.5 messages/s** at 20 clients, **806.4** at 100, and **776.2** at 250. Ranges are in the full tables; more clients did not increase throughput.
- A 1-MiB binary attachment: median **8.6 messages/s**. A 5-MiB attachment: **1.7 messages/s**. Base64 expands the transmitted message; these are attachment sizes, not total wire sizes.
- Attachment reception uses about **97% of one core**; the generator averages about **1–2%**. A separate native profile shows substantial time in temporary-file writes and string copying during DATA parsing. Timings from that profiled run are excluded from throughput results.
- **1,010 idle connections** all answered NOOP; the attempt at 1,020 failed. **500 simultaneous spooled DATA transactions** passed; the attempt at 510 lost control-connection responsiveness. Logs confirm `FD_SETSIZE=1024`. Temporary files consume descriptors alongside sockets. These are observed brackets, not exact or safe production maxima. Raising configuration limits cannot remove this backend constraint.
- Across five waves in one process, recovery RSS went **31.7 → 34.9 → 35.1 → 35.2 → 35.2 → 35.2 MiB**. Final live PHP heap was **0.76 MiB**, with **6 MiB** allocated. RSS reached a plateau rather than returning to baseline. Recovery CPU averaged about **0.23%** after excluding phase-crossing samples. Five short waves cannot establish absence of leaks over hours.

The `fsync` series also passed five times. It used 20 clients, so it is a separate durability workload rather than a controlled comparison with the 100-client cached-write runs.

## Verification

PHPUnit: **288 tests, 4,714 assertions**. Benchmark harness: **three tests** covering evidence preservation, failed-run exclusion/capacity reporting, and CPU attribution at phase boundaries. Pint passed; Psalm reported no errors (21 informational diagnostics).

Before production sizing, repeat on the deployment host and selected event-loop backend, with real storage/application callbacks and TLS/AUTH. Long-duration stability and power-loss durability were not established here.

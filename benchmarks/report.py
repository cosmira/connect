#!/usr/bin/env python3
"""Summarize completed, verified load runs and retain their raw evidence."""

import argparse
import csv
import hashlib
import json
import pathlib
import statistics
import zipfile

from smtp import MIB, ROOT


def metrics(values):
    return {'min': min(values), 'mean': statistics.mean(values), 'max': max(values)} if values else None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--runs', nargs='+', type=pathlib.Path, required=True)
    parser.add_argument('--evidence', nargs='*', type=pathlib.Path, default=[])
    parser.add_argument('--output', type=pathlib.Path, required=True)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    groups = {}
    all_runs = []
    for directory in args.runs:
        for run in json.loads((directory/'results.json').read_text()):
            run['directory'] = str(directory/run['label'])
            all_runs.append(run)
            key = (pathlib.Path(run['fixture']['path']).stem, run['clients_requested'], run['storage'], len(run['waves']))
            groups.setdefault(key, []).append(run)

    summaries = []
    for key, runs in groups.items():
        attempted = runs
        passed = [r for r in runs if r['status'] == 'passed']
        if not passed:
            continue
        runs = passed
        entry = {'fixture': key[0], 'clients': key[1], 'storage': key[2], 'waves': key[3],
                 'runs': len(attempted), 'passed': len(passed), 'delivered': sum(r.get('stored_files', 0) for r in runs),
                 'corrupt': sum(r.get('corrupt_files', 0) for r in runs),
                 'observed_connections': metrics([r['peak_connections_observed'] for r in runs]),
                 'seconds': metrics([r['elapsed_seconds'] for r in passed]),
                 'messages_per_second': metrics([r['messages_per_second'] for r in passed]),
                 'payload_mib_per_second': metrics([r['payload_mib_per_second'] for r in passed]),
                 'median_seconds': statistics.median(r['elapsed_seconds'] for r in passed) if passed else None,
                 'median_messages_per_second': statistics.median(r['messages_per_second'] for r in passed) if passed else None,
                 'median_mib_per_second': statistics.median(r['payload_mib_per_second'] for r in passed) if passed else None,
                 'resources': {}}
        for role in ['receiver', 'generator']:
            entry['resources'][role] = {}
            for phase in ['baseline', 'load', 'recovery']:
                rows = []
                for run in runs:
                    previous_phase = None
                    with (pathlib.Path(run['directory'])/'resources.csv').open() as file:
                        for row in csv.DictReader(file):
                            if row['process'] != role:
                                continue
                            if row['phase'] != previous_phase:
                                row['cpu_percent'] = ''
                            previous_phase = row['phase']
                            if row['phase'] == phase:
                                rows.append(row)
                if rows:
                    entry['resources'][role][phase] = {
                        'rss_mib': metrics([float(r['rss_bytes'])/MIB for r in rows]),
                        'cpu_sample_percent': metrics([float(r['cpu_percent']) for r in rows if r['cpu_percent']]),
                    }
            entry['resources'][role]['cpu_load_exact_percent'] = sum(
                r[f'{role}_cpu_mean_percent'] * r['elapsed_seconds'] for r in runs) / sum(r['elapsed_seconds'] for r in runs)
            entry['resources'][role]['kernel_peak_rss_mib'] = max(
                [r.get('receiver_peak_rss_kernel_bytes', 0)/MIB for r in runs] if role == 'receiver'
                else [w.get('generator_peak_rss_kernel_bytes', 0)/MIB for r in runs for w in r['waves']])
        entry['heap_after_mib'] = metrics([int(r['php_final']['heap_used'])/MIB for r in runs])
        entry['allocated_after_mib'] = metrics([int(r['php_final']['heap_allocated'])/MIB for r in runs])
        entry['allocated_peak_mib'] = max(int(r['php_final']['heap_peak'])/MIB for r in runs)
        summaries.append(entry)

    manifest = {str(path.relative_to(ROOT)): {'sha256': hashlib.sha256(path.read_bytes()).hexdigest(), 'modified': path.stat().st_mtime}
                for path in sorted((ROOT/'src').rglob('*.php'))}
    capacity = []
    for directory in args.evidence:
        path = directory/'results.json'
        if not path.exists():
            continue
        records = json.loads(path.read_text())
        if not isinstance(records, list) or not records or 'target' not in records[0]:
            continue
        successful = [r for r in records if r['responsive'] and not r['new_failures']]
        unsuccessful = [r for r in records if not r['responsive'] or r['new_failures']]
        capacity.append({'mode': records[0]['mode'], 'last_successful_target': successful[-1]['target'] if successful else None,
                         'first_failed_target': unsuccessful[0]['target'] if unsuccessful else None, 'steps': records})
    failures = [r for r in all_runs if r['status'] != 'passed']
    result = {'capacity_probes': capacity, 'failed_runs': failures, 'groups': summaries, 'runs': all_runs, 'core_source_manifest_at_report_time': manifest}
    (args.output/'summary.json').write_text(json.dumps(result, indent=2)+'\n')
    with zipfile.ZipFile(args.output/'raw-evidence.zip', 'w', compression=zipfile.ZIP_DEFLATED) as archive:
        for directory in args.runs + args.evidence:
            for path in sorted(directory.rglob('*')):
                if path.is_file() and path.suffix in ['.json', '.csv', '.txt', '.stderr', '.stdout']:
                    archive.write(path, str(pathlib.Path(directory.name)/path.relative_to(directory)))

    verified = [run for run in all_runs if run['status'] == 'passed']
    delivered = sum(run['stored_files'] for run in verified)
    stored_gib = sum(run.get('total_stored_bytes', 0) for run in verified) / 1024**3
    lines = ['# SMTP benchmark results', '',
             f'{delivered:,} verified deliveries; {stored_gib:.2f} GiB written as EML files. Throughput excludes post-run checksum verification.', '',
             'Loopback, one PHP process, cached filesystem writes unless marked fsync. CPU 100% means one logical core. These results do not include TLS, AUTH, MIME parsing, or application/database work.', '',
             '| Workload | Clients requested / observed | Runs | Delivered | Median seconds | Messages/s median [range] | Payload MiB/s median |',
             '| --- | --- | --- | --- | --- | --- | --- |']
    for g in summaries:
        rate = g['messages_per_second']
        lines.append(f"| {g['fixture']} / {g['storage']} / {g['waves']} waves | {g['clients']} / {g['observed_connections']['max']} | {g['passed']}/{g['runs']} | {g['delivered']} | {g['median_seconds']:.2f} | {g['median_messages_per_second']:.1f} [{rate['min']:.1f}–{rate['max']:.1f}] | {g['median_mib_per_second']:.2f} |")
    lines += ['', '## Receiver memory and CPU', '',
              'RSS is in MiB. Load averages are sample means. CPU mean uses exact process CPU time / wall time; 100% is one logical core. Kernel peak includes the process lifetime, while load min/mean are 50-ms samples.', '',
              '| Workload / clients | Baseline RSS mean | Load RSS min / mean | Kernel peak RSS | Recovery RSS mean | Load CPU min / mean / max % | Recovery CPU mean % | Final PHP heap used / allocated MiB |',
              '| --- | --- | --- | --- | --- | --- | --- | --- |']
    for g in summaries:
        r = g['resources']['receiver']; b=r['baseline']; l=r['load']; a=r['recovery']
        lines.append(f"| {g['fixture']} / {g['storage']} / {g['clients']} / {g['waves']} waves | {b['rss_mib']['mean']:.1f} | {l['rss_mib']['min']:.1f} / {l['rss_mib']['mean']:.1f} | {r['kernel_peak_rss_mib']:.1f} | {a['rss_mib']['mean']:.1f} | {l['cpu_sample_percent']['min']:.1f} / {r['cpu_load_exact_percent']:.1f} / {l['cpu_sample_percent']['max']:.1f} | {a['cpu_sample_percent']['mean']:.2f} | {g['heap_after_mib']['mean']:.2f} / {g['allocated_after_mib']['mean']:.1f} |")
    lines += ['', '## Generator resources', '',
              '| Workload / clients | Load RSS min / mean / kernel peak MiB | CPU min / mean / max % |',
              '| --- | --- | --- |']
    for g in summaries:
        r=g['resources']['generator']; l=r['load']
        lines.append(f"| {g['fixture']} / {g['storage']} / {g['clients']} / {g['waves']} waves | {l['rss_mib']['min']:.1f} / {l['rss_mib']['mean']:.1f} / {r['kernel_peak_rss_mib']:.1f} | {l['cpu_sample_percent']['min']:.1f} / {r['cpu_load_exact_percent']:.1f} / {l['cpu_sample_percent']['max']:.1f} |")
    lines += ['', '## Recovery waves in one receiver', '',
              '| Wave | Seconds | RSS before / at completion / after 5 s MiB |', '| --- | --- | --- |']
    for run in all_runs:
        if len(run['waves']) > 1:
            for index, wave in enumerate(run['waves'], 1):
                lines.append(f"| {index} | {wave['elapsed_seconds']:.2f} | {wave['receiver_rss_before_bytes']/MIB:.1f} / {wave['receiver_rss_at_completion_bytes']/MIB:.1f} / {wave['receiver_rss_after_5s_bytes']/MIB:.1f} |")
    lines += ['', '## Measurement limits', '',
              'CPU intervals crossing a phase boundary are excluded from phase sample statistics. Exact load CPU means use process CPU counters across the timed run. Kernel RSS peaks can exceed sampled peaks; CPU maxima are sampled.', '',
              'An RSS plateau is not proof against long-duration leaks. Heap usage, allocated pages, and OS RSS measure different things. A report-time source manifest cannot prove historical source identity for runs without a startup manifest.']
    if capacity:
        lines += ['', '## Held connection capacity', '',
                  'These are workload-specific brackets on this host/backend, not safe production limits. DATA connections hold spooled messages open; idle clients must answer NOOP.', '',
                  '| Mode | Last passing connection count | First failing requested count |', '| --- | --- | --- |']
        for probe in capacity:
            lines.append(f"| {probe['mode']} | {probe['last_successful_target']} | {probe['first_failed_target']} |")
    if failures:
        lines += ['', '## Failed or interrupted runs (excluded from throughput)', '']
        for run in failures:
            lines.append(f"- {run['label']}: {run.get('error', run['status'])}; stored {run.get('stored_files', 0)} messages.")
    lines += ['', '[Full summary](summary.json) · [Raw resource/heap time series, errors and profiles](raw-evidence.zip)', '']
    (args.output/'results.md').write_text('\n'.join(lines))
    print(json.dumps({'groups': len(summaries), 'deliveries': sum(g['delivered'] for g in summaries),
                      'failed_runs': len(failures)}))


if __name__ == '__main__':
    main()

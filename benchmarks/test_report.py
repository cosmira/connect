"""A failed benchmark must never become a fast throughput result."""
import csv
import json
import pathlib
import subprocess
import sys
import tempfile
import unittest


class ReportTest(unittest.TestCase):
    def test_failed_runs_are_retained_and_excluded_from_metrics(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary)
            runs = root/'runs'
            runs.mkdir()
            good = runs/'good'
            good.mkdir()
            with (good/'resources.csv').open('w') as file:
                writer = csv.DictWriter(file, fieldnames=['process', 'phase', 'rss_bytes', 'cpu_percent'])
                writer.writeheader()
                for role in ['receiver', 'generator']:
                    for phase in ['baseline', 'load', 'recovery']:
                        for _ in range(2):
                            writer.writerow(dict(process=role, phase=phase, rss_bytes=10485760, cpu_percent=50))
            base = dict(fixture={'path': '/tmp/text64k.eml'}, clients_requested=20, storage='files', waves=[{}])
            passed = dict(base, label='good', status='passed', stored_files=100, corrupt_files=0,
                          peak_connections_observed=20, elapsed_seconds=2, messages_per_second=50,
                          payload_mib_per_second=3, receiver_cpu_mean_percent=70, generator_cpu_mean_percent=5,
                          php_final={'heap_used': 1048576, 'heap_allocated': 2097152, 'heap_peak': 4194304})
            failed = dict(base, label='bad', status='error', stored_files=5, error='Receiver exited')
            failed_only = dict(failed, label='bad-only', clients_requested=100)
            (runs/'results.json').write_text(json.dumps([passed, failed, failed_only]))
            capacity = root/'capacity'
            capacity.mkdir()
            (capacity/'results.json').write_text(json.dumps([
                dict(mode='data', target=500, responsive=True, new_failures=0),
                dict(mode='data', target=514, responsive=False, new_failures=1),
            ]))
            output = root/'report'
            subprocess.run([sys.executable, str(pathlib.Path(__file__).with_name('report.py')),
                            '--runs', str(runs), '--evidence', str(capacity), '--output', str(output)], check=True, capture_output=True)
            summary = json.loads((output/'summary.json').read_text())
            self.assertEqual(summary['capacity_probes'][0]['last_successful_target'], 500)
            self.assertEqual(summary['capacity_probes'][0]['first_failed_target'], 514)
            self.assertEqual(len(summary['failed_runs']), 2)
            self.assertEqual(len(summary['groups']), 1)
            group = summary['groups'][0]
            self.assertEqual((group['passed'], group['runs']), (1, 2))
            self.assertEqual(group['median_messages_per_second'], 50)
            self.assertEqual(group['delivered'], 100)
            self.assertIn('bad-only: Receiver exited', (output/'results.md').read_text())


if __name__ == '__main__':
    unittest.main()

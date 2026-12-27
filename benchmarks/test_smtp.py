import pathlib
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch

import smtp


class OutputSafetyTest(unittest.TestCase):
    def test_reusing_an_output_directory_preserves_previous_evidence(self):
        with tempfile.TemporaryDirectory() as temporary:
            output = pathlib.Path(temporary)
            evidence = output/'environment.json'
            evidence.write_text('previous evidence')
            with patch('sys.argv', ['smtp.py', '--suite', 'smoke', '--output', str(output)]):
                with self.assertRaises(FileExistsError):
                    smtp.main()
            self.assertEqual(evidence.read_text(), 'previous evidence')


class ResourceSamplingTest(unittest.TestCase):
    def test_cpu_during_load_is_not_attributed_to_recovery(self):
        with tempfile.TemporaryDirectory() as temporary:
            monitor = smtp.Monitor(pathlib.Path(temporary)/'resources.csv', SimpleNamespace(pid=123))
            try:
                with patch('smtp.process_usage', side_effect=[(0, 100, 100), (1, 100, 100), (2, 100, 100), (2, 100, 100)]), patch('smtp.time.monotonic', side_effect=[0, 1, 2, 3]):
                    monitor.sample('load')
                    monitor.sample('load')
                    monitor.sample('recovery')
                    monitor.sample('recovery')
                self.assertEqual(monitor.rows[1]['cpu_percent'], 100)
                self.assertIsNone(monitor.rows[2]['cpu_percent'])
                self.assertEqual(monitor.rows[3]['cpu_percent'], 0)
            finally:
                monitor.file.close()


if __name__ == '__main__':
    unittest.main()

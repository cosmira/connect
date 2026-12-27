import csv
import email.parser
import email.policy
import hashlib
import json
import os
import pathlib
import shutil
import stat
import subprocess
import sys
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))

import harness as h
import scenarios
import smtp


class UtilityTest(unittest.TestCase):
    def test_quick_flag_and_environment(self):
        with patch.dict(os.environ, {}, clear=False):
            os.environ.pop('BENCH_QUICK', None)
            self.assertFalse(h.quick_enabled())
            self.assertTrue(h.quick_enabled(True))
            for value in ('1', 'true', 'YES', 'on'):
                os.environ['BENCH_QUICK'] = value
                self.assertTrue(h.quick_enabled())
            os.environ['BENCH_QUICK'] = '0'
            self.assertFalse(h.quick_enabled())
            os.environ['BENCH_QUICK'] = '1'
            self.assertTrue(smtp.quick_enabled())

    def test_json_and_free_ports(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = pathlib.Path(temporary) / 'nested' / 'value.json'
            h.write_json(path, {'a': [1, 2], 'b': 'x'})
            self.assertEqual(h.read_json(path), {'a': [1, 2], 'b': 'x'})
        ports = h.allocate_free_ports(3)
        self.assertEqual(len(ports), 3)
        self.assertEqual(len(set(ports)), 3)
        self.assertTrue(all(port > 0 for port in ports))

    def test_max_message_bytes_has_floor_and_headroom(self):
        self.assertEqual(h.max_message_bytes(1), 10_485_760)
        self.assertEqual(h.max_message_bytes(10_485_760), 11_534_336)
        self.assertEqual(h.max_message_bytes(20 * h.MIB), 20 * h.MIB + h.MIB)

    def test_positive_cli_types(self):
        self.assertEqual(scenarios.positive_int('3'), 3)
        self.assertEqual(scenarios.positive_float('0.25'), 0.25)
        with self.assertRaises(Exception):
            scenarios.positive_int('0')
        with self.assertRaises(Exception):
            scenarios.positive_float('-1')


class TlsCredentialTest(unittest.TestCase):
    @unittest.skipUnless(shutil.which('openssl'), 'openssl is required')
    def test_ephemeral_credentials_are_private_and_valid(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = pathlib.Path(temporary) / 'tls'
            certificate, key = h.generate_tls_credentials(directory)
            self.assertTrue(certificate.is_file())
            self.assertTrue(key.is_file())
            self.assertEqual(stat.S_IMODE(key.stat().st_mode), 0o600)
            self.assertEqual(stat.S_IMODE(certificate.stat().st_mode), 0o644)
            self.assertIn(b'BEGIN CERTIFICATE', certificate.read_bytes())
            context = h.ssl_client_context(certificate)
            self.assertEqual(context.minimum_version, h.ssl.TLSVersion.TLSv1_2)


class ServerConfigTest(unittest.TestCase):
    def test_defaults_and_overrides(self):
        with tempfile.TemporaryDirectory() as temporary:
            config = h.build_server_config(pathlib.Path(temporary), 0)
            self.assertEqual(config['directory'], str(pathlib.Path(temporary).resolve()))
            self.assertEqual(config['address'], '127.0.0.1')
            self.assertEqual(config['port'], 0)
            self.assertGreaterEqual(config['maxConnectionsPerIp'], config['maxConnections'])
            self.assertIsNone(config['tls'])
            self.assertIsNone(config['authenticate'])
            config = h.build_server_config(pathlib.Path(temporary), 1234, maxConnections=20, maxConnectionsPerIp=5)
            self.assertEqual(config['maxConnections'], 20)
            self.assertEqual(config['maxConnectionsPerIp'], 20)
            config = h.build_server_config(pathlib.Path(temporary), 1234, maxConnections=20, maxConnectionsPerIp=25)
            self.assertEqual(config['maxConnectionsPerIp'], 25)

    def test_auth_without_tls_is_rejected(self):
        with tempfile.TemporaryDirectory() as temporary:
            with self.assertRaises(ValueError):
                h.build_server_config(pathlib.Path(temporary), 0, authenticate={'username': 'u', 'password': 'p'})
            config = h.build_server_config(
                pathlib.Path(temporary), 0,
                tls={'certificate': '/tmp/cert.pem', 'privateKey': '/tmp/key.pem'},
                authenticate={'username': 'u', 'password': 'p'},
            )
            self.assertIsNotNone(config['authenticate'])


class FixtureTest(unittest.TestCase):
    def test_dot_stuffing_roundtrip(self):
        content = b'Subject: x\r\n\r\n.leading\r\n..double\r\nnormal\r\n'
        wire = h.dot_stuff(content)
        self.assertEqual(wire, b'Subject: x\r\n\r\n..leading\r\n...double\r\nnormal\r\n')
        self.assertEqual(h.dot_unstuff(wire), content)
        self.assertEqual(h.dot_unstuff(h.dot_stuff(b'Subject: x\r\n\r\n..x\r\n')), b'Subject: x\r\n\r\n..x\r\n')
        with self.assertRaises(ValueError):
            h.dot_stuff(b'no trailing newline')

    def test_text_fixture_contains_dot_line_and_valid_hash(self):
        fixture = h.text_fixture(16_384)
        self.assertGreaterEqual(fixture.size, 16_384)
        self.assertTrue(fixture.content.endswith(b'\r\n'))
        self.assertIn(b'\r\n.dot-stuffed line in the text body\r\n', fixture.content)
        self.assertEqual(h.dot_unstuff(fixture.wire), fixture.content)
        self.assertIn(b'\r\n..dot-stuffed line in the text body\r\n', fixture.wire)
        self.assertEqual(fixture.sha256, hashlib.sha256(fixture.content).hexdigest())
        self.assertEqual(fixture.metadata()['size_bytes'], fixture.size)
        self.assertEqual(fixture.metadata()['wire_bytes'], len(fixture.wire))
        self.assertGreater(len(fixture.wire), fixture.size)

    def test_small_text_fixture_still_has_headers_and_body(self):
        fixture = h.text_fixture(1)
        self.assertTrue(fixture.content.startswith(b'From: '))
        self.assertIn(b'\r\n\r\n', fixture.content)
        self.assertGreater(fixture.size, 20)

    def test_mime_fixture_parses_attachment_and_8bit_text(self):
        fixture = h.mime_fixture(128 * 1024)
        message = email.parser.BytesParser(policy=email.policy.default).parsebytes(fixture.content)
        self.assertTrue(message.is_multipart())
        attachments = list(message.iter_attachments())
        self.assertEqual(len(attachments), 1)
        decoded = attachments[0].get_payload(decode=True)
        self.assertEqual(len(decoded), 128 * 1024)
        self.assertEqual(hashlib.sha256(decoded).hexdigest(), fixture.attachment_sha256)
        text_part = next(part for part in message.walk() if part.get_content_type() == 'text/plain')
        self.assertIn('Привет, мир!', text_part.get_payload(decode=True).decode('utf-8'))
        self.assertIn(b'.dot-stuffed 8-bit line\r\n', fixture.content)
        self.assertIn(b'..dot-stuffed 8-bit line\r\n', fixture.wire)
        self.assertEqual(h.dot_unstuff(fixture.wire), fixture.content)
        self.assertEqual(fixture.metadata()['attachment_bytes'], 128 * 1024)
        self.assertEqual(fixture.metadata()['text_bytes'], len(text_part.get_payload(decode=True)))

    def test_mime_fixture_attachment_minimum_is_one_byte(self):
        fixture = h.mime_fixture(0)
        self.assertEqual(fixture.attachment_bytes, 1)
        self.assertEqual(len(h.dot_unstuff(fixture.wire)), fixture.size)


class ReplyParserTest(unittest.TestCase):
    def test_parse_reply_and_ehlo_tolerates_extra_lines(self):
        lines = ['250-localhost', '250-STARTTLS', '250-8BITMIME', '250-SMTPUTF8',
                 '250-AUTH PLAIN LOGIN', '250-SIZE 10485760', '250 HELP']
        reply = h.parse_reply(lines)
        self.assertEqual(reply.code, 250)
        self.assertEqual(reply.text, 'HELP')
        parsed = h.parse_ehlo(reply)
        self.assertEqual(parsed['greeting'], 'localhost')
        self.assertEqual(parsed['extensions']['STARTTLS'], [])
        self.assertEqual(parsed['extensions']['AUTH'], ['PLAIN', 'LOGIN'])
        self.assertEqual(parsed['extensions']['SIZE'], ['10485760'])

    def test_parse_reply_rejects_malformed_or_inconsistent(self):
        with self.assertRaises(ValueError):
            h.parse_reply([])
        with self.assertRaises(ValueError):
            h.parse_reply(['250x invalid separator'])
        with self.assertRaises(ValueError):
            h.parse_reply(['250-ok', '251 still ok'])
        with self.assertRaises(ValueError):
            h.parse_reply(['250-first', '250 second', '250 third'])
        with self.assertRaises(ValueError):
            h.parse_ehlo(h.parse_reply(['535 failed']))

    def test_single_line_reply_text(self):
        reply = h.parse_reply(['535 5.7.8 Authentication credentials invalid'])
        self.assertEqual(reply.code, 535)
        self.assertEqual(reply.text, '5.7.8 Authentication credentials invalid')


class StatisticsTest(unittest.TestCase):
    def test_latency_percentiles_and_empty(self):
        self.assertIsNone(h.latency_stats([]))
        stats = h.latency_stats([40, 10, 30, 20])
        self.assertEqual(stats['count'], 4)
        self.assertEqual(stats['min_ms'], 10)
        self.assertEqual(stats['max_ms'], 40)
        self.assertEqual(stats['p50_ms'], 20)
        self.assertEqual(stats['p95_ms'], 40)
        self.assertEqual(stats['p99_ms'], 40)
        self.assertEqual(stats['mean_ms'], 25)

    def test_summarize_timings_skips_missing_keys(self):
        result = h.summarize_timings([{'connect_ms': 1.0, 'tls_ms': 4.0}, {'connect_ms': 3.0}])
        self.assertEqual(result['connect_ms']['count'], 2)
        self.assertEqual(result['connect_ms']['mean_ms'], 2.0)
        self.assertEqual(result['tls_ms']['count'], 1)
        self.assertEqual(result['tls_ms']['p95_ms'], 4.0)

    def test_distribute_balanced(self):
        self.assertEqual(h.distribute(10, 3), [4, 3, 3])
        self.assertEqual(h.distribute(2, 5), [1, 1, 0, 0, 0])
        self.assertEqual(h.distribute(0, 2), [0, 0])
        with self.assertRaises(ValueError):
            h.distribute(1, 0)


class SummaryTest(unittest.TestCase):
    def test_summary_json_preferred_then_csv_fallback(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = pathlib.Path(temporary)
            h.write_json(directory / 'summary.json', {'accepted': 3})
            self.assertEqual(h.read_server_summary(directory), {'accepted': 3})
            (directory / 'summary.json').unlink()
            fieldnames = ['time', 'accepted', 'bytes', 'active', 'peak_connections', 'heap_used',
                          'heap_allocated', 'heap_peak', 'mismatches', 'auth_calls', 'auth_successes', 'auth_failures']
            with (directory / 'php.csv').open('w', newline='') as file:
                writer = csv.DictWriter(file, fieldnames=fieldnames)
                writer.writeheader()
                writer.writerow({'time': '1', 'accepted': '2', 'bytes': '20', 'active': '0',
                                 'peak_connections': '2', 'heap_used': '100', 'heap_allocated': '200',
                                 'heap_peak': '300', 'mismatches': '0', 'auth_calls': '1',
                                 'auth_successes': '1', 'auth_failures': '0'})
            summary = h.read_server_summary(directory)
            self.assertEqual(summary['accepted'], 2)
            self.assertEqual(summary['bytes'], 20)
            self.assertEqual(summary['source'], 'php.csv')
            self.assertEqual(h.read_server_summary(directory)['peak_connections'], 2)
            (directory / 'php.csv').write_text('time,accepted\n')
            with self.assertRaises(RuntimeError):
                h.read_server_summary(directory)
        with tempfile.TemporaryDirectory() as temporary:
            with self.assertRaises(RuntimeError):
                h.read_server_summary(temporary)

    def test_validate_summary_reports_all_failures(self):
        valid = {'accepted': 2, 'bytes': 20, 'mismatches': 0}
        self.assertEqual(h.validate_summary(valid, 2, 10), [])
        errors = h.validate_summary({'accepted': 1, 'bytes': 19, 'mismatches': 2}, 2, 10)
        self.assertEqual(len(errors), 3)
        errors = h.validate_summary(valid, 2, 10, SimpleNamespace(stderr_text=lambda: 'boom\n'))
        self.assertTrue(any('server stderr: boom' in error for error in errors))

    def test_terminate_process_stops_child_process_group(self):
        process = subprocess.Popen([sys.executable, '-c', 'import time; time.sleep(30)'], start_new_session=True)
        try:
            h.terminate_process(process, timeout=2.0, process_group=True)
            self.assertIsNotNone(process.poll())
        finally:
            if process.poll() is None:
                process.kill()
                process.wait(timeout=5)
        h.terminate_process(process)


class ScenarioHelperTest(unittest.TestCase):
    def test_create_output_requires_fresh_directory(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = pathlib.Path(temporary) / 'fresh'
            self.assertEqual(scenarios.create_output(path), path)
            with self.assertRaises(FileExistsError):
                scenarios.create_output(path)

    def test_rates_and_delivery_result(self):
        self.assertEqual(scenarios._rates(10, 2 * h.MIB, 5), (2.0, 4.0))
        self.assertEqual(scenarios._rates(0, 100, 0), (0.0, 0.0))
        fixture = h.text_fixture(512)
        workload = {
            'accepted': 10, 'clients_established': 2, 'setup_seconds': 1.0,
            'delivery_seconds': 2.0, 'setup_timings': [{'connect_ms': 1.0}, {'connect_ms': 3.0}],
            'latencies': [1.0, 2.0, 3.0],
        }
        result = scenarios._delivery_result('tls', workload, 'passed', 10, fixture, {'clients': 2}, True)
        self.assertEqual(result['scenario'], 'tls')
        self.assertEqual(result['status'], 'passed')
        self.assertEqual(result['accepted'], 10)
        self.assertEqual(result['messages_per_second'], 5.0)
        self.assertEqual(result['handshake']['connect_ms']['mean_ms'], 2.0)
        self.assertEqual(result['delivery_latency']['p50_ms'], 2.0)
        self.assertEqual(result['fixture']['sha256'], fixture.sha256)

    def test_highlight_and_markdown_for_every_scenario(self):
        tls = {
            'accepted': 10, 'messages_per_second': 5.0, 'payload_mib_per_second': 1.5,
            'handshake': {'tls_ms': {'p50_ms': 1.5}},
            'delivery_latency': {'p50_ms': 2.0, 'p95_ms': 3.0},
        }
        self.assertIn('TLS handshake p50 1.5 ms', scenarios.highlight('tls', tls))
        auth = {
            'stages': {
                'plain': {'accepted': 4, 'messages_per_second': 2.0, 'handshake': {'auth_ms': {'p50_ms': 0.5}},
                          'delivery_latency': {'p95_ms': 4.0}},
                'login': {'accepted': 3, 'messages_per_second': 1.5, 'handshake': {'auth_ms': {'p50_ms': 0.7}},
                          'delivery_latency': {'p95_ms': 5.0}},
                'rate_limit': {'limit': 5, 'probe': {'failure_latency': {'p50_ms': 0.3}, 'throttle_latency': {'p50_ms': 0.4, 'p95_ms': 0.5}}},
            },
        }
        text = scenarios.highlight('auth', auth)
        self.assertIn('plain: 4 msgs', text)
        self.assertIn('rate-limit (5 fails)', text)
        mime = {'accepted': 2, 'fixture': {'attachment_bytes': h.MIB}, 'messages_per_second': 1.0,
                'payload_mib_per_second': 2.0, 'delivery_latency': {'p50_ms': 10.0, 'p95_ms': 12.0}}
        self.assertIn('1.00 MiB attachment', scenarios.highlight('mime', mime))
        soak = {'messages_accepted': 100, 'duration_actual_seconds': 2.0, 'messages_per_second': 50.0,
                'error_rate_percent': 0.0, 'delivery_latency': {'p50_ms': 1.0, 'p95_ms': 2.0, 'p99_ms': 3.0},
                'rss_mib': {'last': 30.0, 'max': 31.0}}
        self.assertIn('RSS last/peak 30.0/31.0 MiB', scenarios.highlight('soak', soak))
        multi = {
            'servers': {'stages': [{'instances': 1, 'aggregate_messages_per_second': 100.0, 'scaling_efficiency_percent': 100.0}]},
            'clients': {'stages': [{'processes': 1, 'aggregate_messages_per_second': 90.0, 'scaling_efficiency_percent': 100.0}]},
        }
        self.assertIn('servers: 1x 100.0 msg/s', scenarios.highlight('multiprocess', multi))
        with tempfile.TemporaryDirectory() as temporary:
            results = {
                'tls': {'status': 'passed', 'errors': [], 'accepted': 10, 'messages_per_second': 5.0},
                'soak': {'status': 'failed', 'errors': ['boom']},
            }
            scenarios.write_summary_markdown(temporary, results, True)
            markdown = (pathlib.Path(temporary) / 'results.md').read_text()
            self.assertIn('| tls | passed |', markdown)
            self.assertIn('### soak', markdown)
            self.assertIn('- boom', markdown)


if __name__ == '__main__':
    unittest.main()

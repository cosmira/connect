#!/usr/bin/env python3
"""Bounded SMTP load experiments; raw per-process samples and verified EML output."""

import argparse
import asyncio
import base64
import csv
import ctypes
import email.parser
import email.policy
import hashlib
import json
import os
import pathlib
import platform
import resource
import select
import shutil
import socket
import statistics
import subprocess
import sys
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]
MIB = 1024 * 1024


def quick_enabled(flag=False):
    return flag or os.environ.get('BENCH_QUICK', '').strip().lower() in {'1', 'true', 'yes', 'on'}


if sys.platform == 'darwin':
    class Usage(ctypes.Structure):
        _fields_ = [('uuid', ctypes.c_uint8 * 16)] + [(name, ctypes.c_uint64) for name in
            ['user', 'system', 'idle', 'interrupt', 'pageins', 'wired', 'rss', 'footprint', 'start', 'exit']]

    class Timebase(ctypes.Structure):
        _fields_ = [('numer', ctypes.c_uint32), ('denom', ctypes.c_uint32)]

    timebase = Timebase()
    ctypes.CDLL('/usr/lib/libSystem.B.dylib').mach_timebase_info(ctypes.byref(timebase))
    libproc = ctypes.CDLL('/usr/lib/libproc.dylib', use_errno=True)

    def process_usage(pid):
        usage = Usage()
        if libproc.proc_pid_rusage(pid, 0, ctypes.byref(usage)) != 0:
            return None
        # Apple Silicon rusage CPU values are Mach ticks, not nanoseconds.
        cpu = (usage.user + usage.system) * timebase.numer / timebase.denom / 1e9
        return cpu, usage.rss, usage.footprint
else:
    def process_usage(pid):
        try:
            fields = pathlib.Path(f'/proc/{pid}/stat').read_text().rsplit(')', 1)[1].split()
            return ((int(fields[11]) + int(fields[12])) / os.sysconf('SC_CLK_TCK'),
                    int(fields[21]) * os.sysconf('SC_PAGE_SIZE'), None)
        except (FileNotFoundError, ProcessLookupError):
            return None


def calibrate():
    before = process_usage(os.getpid())
    cpu = time.process_time()
    end = time.monotonic() + .2
    while time.monotonic() < end:
        pass
    expected = time.process_time() - cpu
    measured = process_usage(os.getpid())[0] - before[0]
    assert abs(expected - measured) < .03, (expected, measured)
    return {'python_cpu_seconds': expected, 'native_cpu_seconds': measured}


def fixtures(directory):
    result = {}
    for name, size in [('text64k', 64 * 1024), ('attachment1m', MIB), ('attachment5m', 5 * MIB)]:
        if name == 'text64k':
            message = (b'From: sender@example.test\nTo: recipient@example.test\nSubject: SMTP text benchmark\n'
                       b'MIME-Version: 1.0\nContent-Type: text/plain; charset=us-ascii\n\n')
            message += ((b'x' * 900 + b'\n.line\n') * 100)[:size]
            if not message.endswith(b'\n'):
                message += b'\n'
        else:
            attachment = (bytes(range(256)) * ((size + 255) // 256))[:size]
            encoded = base64.encodebytes(attachment)
            message = (b'From: sender@example.test\nTo: recipient@example.test\nSubject: MIME attachment benchmark\n'
                       b'MIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=connect-benchmark\n\n'
                       b'--connect-benchmark\nContent-Type: text/plain\n\nBody before attachment.\n.line\n'
                       b'--connect-benchmark\nContent-Type: application/octet-stream\n'
                       b'Content-Disposition: attachment; filename=payload.bin\nContent-Transfer-Encoding: base64\n\n')
            message += encoded + b'--connect-benchmark--\n'
        path = directory / f'{name}.eml'
        path.write_bytes(message)
        # This installed smtp-source appends an extra CRLF before its DATA terminator.
        wire = message.replace(b'\n', b'\r\n') + b'\r\n'
        result[name] = {'path': str(path), 'wire_bytes': len(wire), 'sha256': hashlib.sha256(wire).hexdigest(),
                        'attachment_bytes': size if name.startswith('attachment') else 0,
                        'attachment_sha256': hashlib.sha256(attachment).hexdigest() if name.startswith('attachment') else None}
    return result


def summary(values):
    return {'min': min(values), 'mean': statistics.mean(values), 'max': max(values), 'last': values[-1]} if values else None


class Monitor:
    def __init__(self, path, server):
        self.file = path.open('w')
        self.csv = csv.DictWriter(self.file, fieldnames=['time', 'phase', 'process', 'rss_bytes', 'footprint_bytes', 'cpu_percent'])
        self.csv.writeheader()
        self.server = server
        self.previous = {}
        self.rows = []

    def sample(self, phase, generator=None):
        for role, process in [('receiver', self.server), ('generator', generator)]:
            if process is None:
                continue
            current = process_usage(process.pid)
            if current is None:
                continue
            now = time.monotonic()
            previous = self.previous.get(process.pid)
            cpu = 100 * (current[0] - previous[1]) / (now - previous[0]) if previous and previous[2] == phase else None
            self.previous[process.pid] = now, current[0], phase
            row = dict(time=time.time(), phase=phase, process=role, rss_bytes=current[1], footprint_bytes=current[2], cpu_percent=cpu)
            self.rows.append(row)
            self.csv.writerow(row)
            self.file.flush()
            if current[1] > 768 * MIB:
                raise RuntimeError(f'{role} RSS exceeded 768 MiB safety bound')

    def idle(self, seconds, phase):
        end = time.monotonic() + seconds
        while time.monotonic() < end:
            self.sample(phase)
            time.sleep(.05)

    def metrics(self):
        result = {}
        for phase in ['baseline', 'load', 'recovery']:
            result[phase] = {}
            for role in ['receiver', 'generator']:
                rows = [r for r in self.rows if r['phase'] == phase and r['process'] == role]
                if rows:
                    result[phase][role] = {key: summary([r[key] for r in rows if r[key] is not None])
                                          for key in ['rss_bytes', 'footprint_bytes', 'cpu_percent']}
        return result


def run_case(output, source, fixture, clients, messages, storage, label, waves=1):
    directory = output / label
    directory.mkdir()
    (directory / 'messages').mkdir()
    log = (directory / 'receiver.stderr').open('w')
    server = subprocess.Popen(['php', '-d', 'memory_limit=512M', '-d', 'pcov.enabled=0', '-d', 'opcache.enable_cli=1', str(ROOT/'benchmarks/receiver.php'), str(directory), storage],
                              stdout=subprocess.PIPE, stderr=log, text=True)
    generator = None
    monitor = Monitor(directory/'resources.csv', server)
    result = {'label': label, 'clients_requested': clients, 'messages_requested': messages,
              'fixture': fixture, 'storage': storage, 'status': 'error', 'receiver_pid': server.pid, 'waves': []}
    try:
        assert select.select([server.stdout], [], [], 5)[0], 'No listener startup'
        address = server.stdout.readline().strip().removeprefix('tcp://')
        assert address.startswith('127.0.0.1:'), address
        monitor.idle(1, 'baseline')
        command = [source, '-d', '-s', str(clients), '-m', str(messages), '-F', fixture['path'],
                   '-f', 'sender@example.test', '-t', 'recipient@example.test', address]
        result['command'] = command
        for wave in range(waves):
            with (directory/'generator.stdout').open('a') as stdout, (directory/'generator.stderr').open('a') as stderr:
                before = process_usage(server.pid)
                started = time.monotonic()
                generator = subprocess.Popen(command, stdout=stdout, stderr=stderr)
                profiler = None
                if label.startswith('profile-'):
                    profiler = subprocess.Popen(['/usr/bin/sample', str(server.pid), '3', '1', '-file', str(directory/'profile.txt')], stdout=stdout, stderr=stderr)
                while generator.returncode is None:
                    finished, status, usage = os.wait4(generator.pid, os.WNOHANG)
                    if finished:
                        generator.returncode = os.waitstatus_to_exitcode(status)
                        break
                    monitor.sample('load', generator)
                    if time.monotonic() - started > 180:
                        raise TimeoutError('180-second load safety deadline')
                    if server.poll() is not None:
                        raise RuntimeError('Receiver exited during load')
                    time.sleep(.05)
                elapsed = time.monotonic() - started
                after = process_usage(server.pid)
                if profiler is not None:
                    profiler.wait(timeout=10)
            factor = 1 if sys.platform == 'darwin' else 1024
            result['waves'].append({'elapsed_seconds': elapsed, 'generator_exit_code': generator.returncode,
                'receiver_cpu_mean_percent': 100 * (after[0] - before[0]) / elapsed if before and after else None,
                'generator_cpu_mean_percent': 100 * (usage.ru_utime + usage.ru_stime) / elapsed,
                'generator_peak_rss_kernel_bytes': usage.ru_maxrss * factor,
                'receiver_rss_before_bytes': before[1], 'receiver_rss_at_completion_bytes': after[1] if after else None})
            monitor.idle(5, 'recovery')
            recovered = process_usage(server.pid)
            result['waves'][-1]['receiver_rss_after_5s_bytes'] = recovered[1] if recovered else None
            print(json.dumps({'label': label, 'wave': wave+1, **result['waves'][-1]}), flush=True)
            if generator.returncode != 0:
                break
        elapsed = sum(w['elapsed_seconds'] for w in result['waves'])
        expected_messages = messages * waves
        result.update(elapsed_seconds=elapsed, generator_exit_code=generator.returncode, messages_requested=expected_messages)
        result['receiver_cpu_mean_percent'] = sum(w['receiver_cpu_mean_percent'] * w['elapsed_seconds'] for w in result['waves'] if w['receiver_cpu_mean_percent'] is not None) / elapsed
        result['generator_cpu_mean_percent'] = sum(w['generator_cpu_mean_percent'] * w['elapsed_seconds'] for w in result['waves']) / elapsed
        host, port = address.split(':')
        with socket.create_connection((host, int(port)), timeout=3) as probe:
            stream = probe.makefile('rb')
            assert stream.readline().startswith(b'220 ')
            start = time.monotonic()
            probe.sendall(b'NOOP\r\n')
            assert stream.readline() == b'250 OK\r\n'
            result['recovery_noop_ms'] = 1000 * (time.monotonic() - start)
            probe.sendall(b'QUIT\r\n')
            assert stream.readline().startswith(b'221 ')

        files = list((directory/'messages').glob('*.eml'))
        corrupt = 0
        total_bytes = 0
        for path in files:
            raw = path.read_bytes()
            total_bytes += len(raw)
            original = raw.split(b'\r\n', 2)[-1]
            if hashlib.sha256(original).hexdigest() != fixture['sha256']:
                corrupt += 1
                if corrupt == 1:
                    (directory/'first-mismatch.eml').write_bytes(raw)
        if files and fixture['attachment_bytes']:
            message = email.parser.BytesParser(policy=email.policy.default).parsebytes(files[0].read_bytes())
            parts = list(message.iter_attachments())
            assert len(parts) == 1, 'Missing MIME attachment'
            decoded = parts[0].get_payload(decode=True)
            assert len(decoded) == fixture['attachment_bytes']
            assert hashlib.sha256(decoded).hexdigest() == fixture['attachment_sha256']
        telemetry = list(csv.DictReader((directory/'php.csv').open()))
        final = telemetry[-1] if telemetry else {}
        result.update(stored_files=len(files), corrupt_files=corrupt, total_stored_bytes=total_bytes,
                      messages_missing=max(0, expected_messages-len(files)),
                      php_final=final, peak_connections_observed=max([int(row['peak_connections']) for row in telemetry] or [0]),
                      resources=monitor.metrics())
        result['status'] = 'passed' if generator.returncode == 0 and len(files) == expected_messages and corrupt == 0 and int(final.get('accepted', 0)) == expected_messages else 'failed'
        if result['status'] == 'passed':
            result['messages_per_second'] = expected_messages / elapsed
            result['payload_mib_per_second'] = expected_messages * fixture['wire_bytes'] / MIB / elapsed
    except Exception as error:
        result['error'] = str(error)
        result['resources'] = monitor.metrics()
    finally:
        if generator is not None and generator.poll() is None:
            generator.terminate()
            generator.wait(timeout=5)
        if server.poll() is None:
            server.terminate()
            _, status, usage = os.wait4(server.pid, 0)
            server.returncode = os.waitstatus_to_exitcode(status)
            result['receiver_peak_rss_kernel_bytes'] = usage.ru_maxrss * (1 if sys.platform == 'darwin' else 1024)
        server.communicate(timeout=5)
        log.close()
        monitor.file.close()
        result['receiver_stderr'] = (directory/'receiver.stderr').read_text()
        result['generator_stderr'] = (directory/'generator.stderr').read_text() if (directory/'generator.stderr').exists() else ''
        if result['status'] == 'passed' and result['receiver_stderr']:
            result['status'] = 'failed'
        result.setdefault('stored_files', len(list((directory/'messages').glob('*.eml'))))
        (directory/'result.json').write_text(json.dumps(result, indent=2)+'\n')
        # Only generated EML records are removed; verification and telemetry remain.
        shutil.rmtree(directory/'messages')
    print(json.dumps({k: result.get(k) for k in ['label', 'status', 'elapsed_seconds', 'stored_files', 'corrupt_files',
          'peak_connections_observed', 'receiver_cpu_mean_percent', 'generator_cpu_mean_percent', 'error']}), flush=True)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', default='/usr/libexec/postfix/smtp-source')
    parser.add_argument('--output', required=True, type=pathlib.Path)
    parser.add_argument('--suite', choices=['smoke', 'explore', 'repeat', 'attachments', 'soak', 'profile'], default='smoke')
    parser.add_argument('--quick', action='store_true', help='scale workloads down for smoke runs (also BENCH_QUICK=1)')
    args = parser.parse_args()
    quick = quick_enabled(args.quick)
    args.output.mkdir(parents=True)
    if shutil.disk_usage(args.output).free < 4 * 1024**3:
        raise SystemExit('At least 4 GiB free disk required')
    metadata = {'quick': quick, 'platform': platform.platform(), 'cores': os.cpu_count(), 'load_average': os.getloadavg(),
                'fd_limits': resource.getrlimit(resource.RLIMIT_NOFILE), 'cpu_calibration': calibrate(),
                'sample_interval_seconds': .05, 'baseline_seconds': 1, 'recovery_seconds': 5,
                'cpu_convention': '100 percent = one logical core', 'php_memory_limit': '512M',
                'php_flags': ['pcov.enabled=0', 'opcache.enable_cli=1'],
                'max_connections': 4096, 'max_connections_per_ip': 4096,
                'source_sha256': {str(path.relative_to(ROOT)): hashlib.sha256(path.read_bytes()).hexdigest()
                                  for path in sorted((ROOT/'src').rglob('*.php'))},
                'php': json.loads(subprocess.check_output(['php', '-d', 'pcov.enabled=0', '-d', 'opcache.enable_cli=1',
                    '-r', 'require $argv[1]; echo json_encode(["version" => PHP_VERSION, "loop" => get_class(React\\EventLoop\\Loop::get()), "temporary_directory" => sys_get_temp_dir()]);',
                    str(ROOT/'vendor/autoload.php')], text=True))}

    (args.output/'environment.json').write_text(json.dumps(metadata, indent=2)+'\n')
    data = fixtures(args.output)
    (args.output/'fixtures.json').write_text(json.dumps(data, indent=2)+'\n')
    cases = []
    if args.suite == 'smoke':
        cases = [('attachment1m', 2, 4, 'files')]
    elif args.suite == 'explore':
        counts = [1, 20] if quick else [1, 20, 100, 250, 500, 750, 1000, 1500]
        cases = [('text64k', n, 200 if quick else 10000, 'files') for n in counts]
    elif args.suite == 'repeat':
        cases = [('text64k', n, 200 if quick else 10000, 'files')
                 for _ in range(1 if quick else 5) for n in ([1, 20] if quick else [20, 100, 250])]
    elif args.suite == 'attachments':
        if quick:
            cases = [('attachment1m', 2, 4, 'files'), ('attachment1m', 2, 2, 'fsync')]
        else:
            cases = [(name, 100, count, 'files') for _ in range(5) for name, count in [('attachment1m', 500), ('attachment5m', 100)]]
            cases += [('attachment1m', 20, 100, 'fsync') for _ in range(5)]
    elif args.suite == 'soak':
        cases = [('attachment1m', 2 if quick else 100, 4 if quick else 100, 'files')]
    elif args.suite == 'profile':
        cases = [('attachment1m', 2 if quick else 20, 4 if quick else 100, 'files')]
    results = []
    waves = (1 if quick else 5) if args.suite == 'soak' else 1
    for index, (name, clients, count, storage) in enumerate(cases):
        if shutil.disk_usage(args.output).free < 4 * 1024**3:
            print('Stopped: free disk safety bound', flush=True)
            break
        label = f'{index:02}-{name}-c{clients}-{storage}'
        if args.suite == 'profile':
            label = 'profile-' + label
        result = run_case(args.output, args.source, data[name], clients, count, storage, label, waves=waves)
        results.append(result)
        (args.output/'results.json').write_text(json.dumps(results, indent=2)+'\n')
        if result['status'] != 'passed':
            raise SystemExit('Stopped after a failed stage; inspect logs before increasing load.')


if __name__ == '__main__':
    main()

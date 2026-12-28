"""Shared helpers for Python-driven Connect SMTP scenarios."""

import asyncio
import base64
import csv
import hashlib
import json
import math
import os
import pathlib
import select
import signal
import socket
import ssl
import subprocess
import time

from smtp import MIB, ROOT, process_usage

SENDER = 'sender@example.test'
RECIPIENT = 'recipient@example.test'
USERNAME = 'bench@example.test'
PASSWORD = 'bench-secret'
MIB_BOUND = 768 * MIB


def quick_enabled(flag=False):
    return bool(flag) or os.environ.get('BENCH_QUICK', '').strip().lower() in ('1', 'true', 'yes', 'on')


def write_json(path, value):
    path = pathlib.Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, indent=2) + '\n')


def read_json(path):
    return json.loads(pathlib.Path(path).read_text())


def allocate_free_ports(count, host='127.0.0.1'):
    sockets = []
    try:
        for _ in range(count):
            sock = socket.socket()
            sock.bind((host, 0))
            sockets.append(sock)
        return [sock.getsockname()[1] for sock in sockets]
    finally:
        for sock in sockets:
            sock.close()


def generate_tls_credentials(directory, hostname='localhost'):
    directory = pathlib.Path(directory)
    directory.mkdir(parents=True, exist_ok=True, mode=0o700)
    certificate = directory / 'cert.pem'
    private_key = directory / 'key.pem'
    command = ['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
               '-keyout', str(private_key), '-out', str(certificate),
               '-subj', f'/CN={hostname}', '-days', '1']
    extended = command + ['-addext', f'subjectAltName=DNS:{hostname},IP:127.0.0.1']
    result = subprocess.run(extended, capture_output=True, text=True)
    if result.returncode != 0:
        result = subprocess.run(command, capture_output=True, text=True)
    if result.returncode != 0:
        raise RuntimeError(f'Cannot generate TLS certificate: {result.stderr.strip()}')
    os.chmod(private_key, 0o600)
    os.chmod(certificate, 0o644)
    return certificate, private_key


def ssl_client_context(certificate):
    context = ssl.create_default_context(cafile=str(certificate))
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    return context


def build_server_config(directory, port, **overrides):
    config = {
        'directory': str(pathlib.Path(directory).resolve()),
        'address': '127.0.0.1',
        'port': int(port),
        'hostname': 'localhost',
        'tls': None,
        'authenticate': None,
        'maxMessageBytes': 10_485_760,
        'maxConnections': 4096,
        'maxConnectionsPerIp': 4096,
        'idleTimeout': 120,
        'connectionTimeout': 600,
        'maxAuthAttempts': 1_000_000,
        'authWindow': 60,
        'expectedSender': SENDER,
        'expectedRecipient': RECIPIENT,
        'expectedSha256': None,
        'expectedProtocol': None,
        'expectedIdentity': None,
    }
    config.update(overrides)
    if config['authenticate'] is not None and config['tls'] is None:
        raise ValueError('Authentication requires TLS.')
    if config['maxConnectionsPerIp'] < config['maxConnections']:
        config['maxConnectionsPerIp'] = config['maxConnections']
    return config


def max_message_bytes(payload_bytes):
    return max(10_485_760, int(payload_bytes) + 1_048_576)


def terminate_process(process, timeout=5.0, process_group=False):
    """Terminate a child, escalating from SIGTERM to SIGKILL on timeout."""
    if process is None or process.poll() is not None:
        return
    try:
        if process_group:
            os.killpg(process.pid, signal.SIGTERM)
        else:
            process.terminate()
    except (ProcessLookupError, PermissionError):
        pass
    try:
        process.wait(timeout=timeout)
        return
    except subprocess.TimeoutExpired:
        pass
    try:
        if process_group:
            os.killpg(process.pid, signal.SIGKILL)
        else:
            process.kill()
    except (ProcessLookupError, PermissionError):
        pass
    process.wait(timeout=timeout)


class ServerProcess:
    """Scenario server subprocess with captured telemetry and group cleanup."""

    def __init__(self, directory, config, php='php'):
        self.directory = pathlib.Path(directory)
        self.directory.mkdir(parents=True, exist_ok=True)
        self.config_path = self.directory / 'server-config.json'
        write_json(self.config_path, config)
        self.stderr_path = self.directory / 'server.stderr'
        self.stdout = None
        self.process = None
        self.pid = None
        self.host = None
        self.port = None
        self._php = php
        self._stderr = None

    def start(self, timeout=10.0):
        self._stderr = self.stderr_path.open('w')
        self.process = subprocess.Popen(
            [self._php, '-d', 'memory_limit=512M', '-d', 'pcov.enabled=0',
             '-d', 'opcache.enable_cli=1', str(ROOT / 'benchmarks/scenario_server.php'),
             str(self.config_path)],
            stdout=subprocess.PIPE, stderr=self._stderr, text=True, start_new_session=True,
        )
        self.pid = self.process.pid
        self.stdout = self.process.stdout
        try:
            if not select.select([self.stdout], [], [], timeout)[0]:
                raise RuntimeError('Server did not print a listening address')
            line = self.stdout.readline()
            if not line:
                raise RuntimeError('Server exited during startup: ' + self.stderr_text())
            address = line.strip().removeprefix('tcp://')
            host, port = address.rsplit(':', 1)
            self.host, self.port = host.strip('[]'), int(port)
        except Exception:
            self.stop()
            raise
        return self

    def stop(self, timeout=5.0):
        if self.process is not None:
            terminate_process(self.process, timeout=timeout, process_group=True)
        if self.stdout is not None:
            try:
                self.stdout.close()
            except OSError:
                pass
            self.stdout = None
        if self._stderr is not None:
            self._stderr.close()
            self._stderr = None
        self.process = None

    def stderr_text(self):
        return self.stderr_path.read_text() if self.stderr_path.exists() else ''


def read_server_summary(directory):
    directory = pathlib.Path(directory)
    summary_path = directory / 'summary.json'
    if summary_path.exists():
        return read_json(summary_path)
    telemetry_path = directory / 'php.csv'
    if not telemetry_path.exists():
        raise RuntimeError(f'No server telemetry in {directory}')
    with telemetry_path.open() as file:
        rows = list(csv.DictReader(file))
    if not rows:
        raise RuntimeError(f'Empty server telemetry in {directory}')
    row = rows[-1]
    return {
        'accepted': int(row.get('accepted', 0)),
        'bytes': int(row.get('bytes', 0)),
        'mismatches': int(row.get('mismatches', 0)),
        'auth_calls': int(row.get('auth_calls', 0)),
        'auth_successes': int(row.get('auth_successes', 0)),
        'auth_failures': int(row.get('auth_failures', 0)),
        'peak_connections': int(row.get('peak_connections', 0)),
        'heap_used': int(row.get('heap_used', 0)),
        'heap_allocated': int(row.get('heap_allocated', 0)),
        'heap_peak': int(row.get('heap_peak', 0)),
        'source': 'php.csv',
    }


def validate_summary(summary, expected_messages, payload_bytes, server=None):
    errors = []
    if summary.get('accepted') != expected_messages:
        errors.append(f"accepted {summary.get('accepted')} != expected {expected_messages}")
    if summary.get('bytes') != expected_messages * payload_bytes:
        errors.append(f"bytes {summary.get('bytes')} != expected {expected_messages * payload_bytes}")
    if summary.get('mismatches', 0) != 0:
        errors.append(f"payload or protocol mismatches: {summary.get('mismatches')}")
    if server is not None and server.stderr_text():
        errors.append(f"server stderr: {server.stderr_text().strip()[:300]}")
    return errors


def dot_stuff(content):
    if not content.endswith(b'\r\n'):
        raise ValueError('Message content must end with CRLF.')
    output = bytearray()
    for line in content.split(b'\r\n')[:-1]:
        if line.startswith(b'.'):
            output.extend(b'.')
        output.extend(line)
        output.extend(b'\r\n')
    return bytes(output)


def dot_unstuff(wire):
    lines = []
    for line in wire.split(b'\r\n')[:-1]:
        lines.append(line[1:] if line.startswith(b'..') else line)
    return b'\r\n'.join(lines) + b'\r\n'


class Fixture:
    def __init__(self, content, attachment_bytes=0, attachment_sha256=None, text_bytes=0):
        self.content = content
        self.wire = dot_stuff(content)
        self.size = len(content)
        self.sha256 = hashlib.sha256(content).hexdigest()
        self.attachment_bytes = attachment_bytes
        self.attachment_sha256 = attachment_sha256
        self.text_bytes = text_bytes

    def metadata(self):
        return {
            'size_bytes': self.size,
            'wire_bytes': len(self.wire),
            'sha256': self.sha256,
            'attachment_bytes': self.attachment_bytes,
            'attachment_sha256': self.attachment_sha256,
            'text_bytes': self.text_bytes,
        }


def text_fixture(size):
    headers = (
        b'From: sender@example.test\r\n'
        b'To: recipient@example.test\r\n'
        b'Subject: Connect benchmark text\r\n'
        b'MIME-Version: 1.0\r\n'
        b'Content-Type: text/plain; charset=us-ascii\r\n'
        b'\r\n'
    )
    lines = [
        b'Connect benchmark text line with padding 1234567890abcdefghij\r\n',
        b'.dot-stuffed line in the text body\r\n',
    ]
    target = max(int(size), len(headers) + 1)
    body = bytearray()
    index = 0
    while len(headers) + len(body) < target:
        body.extend(lines[index % len(lines)])
        index += 1
    return Fixture(headers + bytes(body))


def mime_fixture(attachment_bytes):
    attachment_bytes = max(1, int(attachment_bytes))
    attachment = (bytes(range(256)) * ((attachment_bytes + 255) // 256))[:attachment_bytes]
    encoded = base64.b64encode(attachment)
    wrapped = b'\r\n'.join(encoded[i:i + 76] for i in range(0, len(encoded), 76)) + b'\r\n'
    boundary = b'connect-benchmark-boundary'
    text_line = ('Привет, мир! Grüße — 8-bit body. ' * 2).encode('utf-8') + b'\r\n'
    text_body = text_line * 4 + b'.dot-stuffed 8-bit line\r\n'
    headers = (
        b'From: sender@example.test\r\n'
        b'To: recipient@example.test\r\n'
        b'Subject: Connect large MIME 8-bit benchmark\r\n'
        b'MIME-Version: 1.0\r\n'
        b'Content-Type: multipart/mixed; boundary=' + boundary + b'\r\n'
        b'\r\n'
    )
    text_part = (
        b'--' + boundary + b'\r\n'
        b'Content-Type: text/plain; charset=utf-8\r\n'
        b'Content-Transfer-Encoding: 8bit\r\n'
        b'\r\n' + text_body + b'\r\n'
    )
    attachment_part = (
        b'--' + boundary + b'\r\n'
        b'Content-Type: application/octet-stream\r\n'
        b'Content-Disposition: attachment; filename="payload.bin"\r\n'
        b'Content-Transfer-Encoding: base64\r\n'
        b'\r\n' + wrapped
    )
    content = headers + text_part + attachment_part + b'--' + boundary + b'--\r\n'
    return Fixture(
        content,
        attachment_bytes=attachment_bytes,
        attachment_sha256=hashlib.sha256(attachment).hexdigest(),
        text_bytes=len(text_body),
    )


def latency_stats(values):
    values = list(values)
    if not values:
        return None
    ordered = sorted(values)
    count = len(ordered)

    def percentile(p):
        rank = max(1, int(math.ceil(p / 100.0 * count)))
        return ordered[rank - 1]

    return {
        'count': count,
        'min_ms': ordered[0],
        'p50_ms': percentile(50),
        'p95_ms': percentile(95),
        'p99_ms': percentile(99),
        'max_ms': ordered[-1],
        'mean_ms': sum(ordered) / count,
    }


def summarize_timings(rows):
    keys = set()
    for row in rows:
        keys.update(row)
    return {key: latency_stats([row[key] for row in rows if key in row]) for key in sorted(keys)}


class SMTPError(RuntimeError):
    pass


class SMTPConnectionClosed(SMTPError):
    pass


class SMTPReply:
    __slots__ = ('code', 'lines')

    def __init__(self, code, lines):
        self.code = code
        self.lines = list(lines)

    @property
    def text(self):
        line = self.lines[-1]
        return line[4:] if len(line) > 3 and line[3] == ' ' else line[3:]

    def __repr__(self):
        return f'SMTPReply({self.code}, {self.lines!r})'


def parse_reply(lines):
    if not lines:
        raise ValueError('Empty SMTP reply')
    codes = []
    for line in lines:
        if len(line) < 3 or not line[:3].isdigit() or (len(line) > 3 and line[3] not in ' -'):
            raise ValueError(f'Malformed SMTP reply line: {line!r}')
        codes.append(int(line[:3]))
    if len(set(codes)) != 1:
        raise ValueError(f'Inconsistent SMTP reply codes: {codes}')
    if len(lines) > 1 and any(line[3:4] != '-' for line in lines[:-1]):
        raise ValueError('Invalid multiline SMTP reply')
    return SMTPReply(codes[0], lines)


def parse_ehlo(reply):
    if reply.code != 250:
        raise ValueError(f'EHLO failed with {reply.code}')
    greeting = reply.lines[0][4:] if len(reply.lines[0]) > 4 else ''
    extensions = {}
    for line in reply.lines[1:]:
        text = line[4:].strip()
        if not text:
            continue
        tokens = text.split()
        key = tokens[0].upper()
        extensions.setdefault(key, []).extend(token.upper() for token in tokens[1:])
    return {'greeting': greeting, 'extensions': extensions}


async def read_reply(reader, timeout=30.0):
    lines = []
    while True:
        raw = await asyncio.wait_for(reader.readline(), timeout)
        if not raw:
            raise SMTPConnectionClosed('Connection closed while waiting for an SMTP reply')
        line = raw.decode('utf-8', 'replace').rstrip('\r\n')
        if len(line) < 3 or not line[:3].isdigit():
            raise SMTPError(f'Malformed SMTP reply: {line!r}')
        lines.append(line)
        if len(line) == 3 or line[3] != '-':
            return parse_reply(lines)


class SMTPClient:
    def __init__(self, host, port, timeout=30.0):
        self.host = host
        self.port = port
        self.timeout = timeout
        self.reader = None
        self.writer = None
        self.greeting = None

    async def connect(self):
        self.reader, self.writer = await asyncio.wait_for(
            asyncio.open_connection(self.host, self.port), self.timeout)
        reply = await read_reply(self.reader, self.timeout)
        if reply.code != 220:
            raise SMTPError(f'Expected 220 greeting, got {reply.code} {reply.text}')
        self.greeting = reply
        return reply

    async def command(self, line, expected=None):
        self.writer.write(line.encode('ascii') + b'\r\n')
        await asyncio.wait_for(self.writer.drain(), self.timeout)
        reply = await read_reply(self.reader, self.timeout)
        if expected is not None and reply.code != expected:
            raise SMTPError(f'{line.split()[0]}: expected {expected}, got {reply.code} {reply.text}')
        return reply

    async def ehlo(self, hostname='bench.example'):
        return await self.command(f'EHLO {hostname}', 250)

    async def starttls(self, context, server_hostname='localhost'):
        await self.command('STARTTLS', 220)
        await asyncio.wait_for(
            self.writer.start_tls(context, server_hostname=server_hostname,
                                  ssl_handshake_timeout=self.timeout),
            self.timeout)

    async def authenticate(self, mechanism, username, password):
        mechanism = mechanism.upper()
        if mechanism == 'PLAIN':
            token = base64.b64encode(
                b'\x00' + username.encode('utf-8') + b'\x00' + password.encode('utf-8')
            ).decode('ascii')
            reply = await self.command(f'AUTH PLAIN {token}')
        elif mechanism == 'LOGIN':
            await self.command('AUTH LOGIN', 334)
            await self.command(base64.b64encode(username.encode('utf-8')).decode('ascii'), 334)
            reply = await self.command(base64.b64encode(password.encode('utf-8')).decode('ascii'))
        else:
            raise ValueError(f'Unsupported mechanism: {mechanism}')
        if reply.code != 235:
            raise SMTPError(f'AUTH {mechanism}: expected 235, got {reply.code} {reply.text}')
        return reply

    async def send(self, sender, recipient, wire):
        started = time.perf_counter()
        await self.command(f'MAIL FROM:<{sender}>', 250)
        await self.command(f'RCPT TO:<{recipient}>', 250)
        await self.command('DATA', 354)
        for offset in range(0, len(wire), 262_144):
            self.writer.write(wire[offset:offset + 262_144])
            await asyncio.wait_for(self.writer.drain(), self.timeout)
        self.writer.write(b'.\r\n')
        await asyncio.wait_for(self.writer.drain(), self.timeout)
        reply = await read_reply(self.reader, self.timeout)
        if reply.code != 250:
            raise SMTPError(f'DATA end: expected 250, got {reply.code} {reply.text}')
        return (time.perf_counter() - started) * 1000.0, reply

    async def wait_closed(self, timeout=2.0):
        data = await asyncio.wait_for(self.reader.read(1), timeout)
        if data != b'':
            raise SMTPError(f'Expected connection close, received {data!r}')
        return True

    async def quit(self):
        try:
            await self.command('QUIT', 221)
        finally:
            await self.close()

    async def close(self):
        if self.writer is not None:
            writer, self.writer, self.reader = self.writer, None, None
            writer.close()
            try:
                await asyncio.wait_for(writer.wait_closed(), 2.0)
            except (asyncio.TimeoutError, ConnectionError, OSError):
                pass


async def establish(client, ssl_context=None, auth=None):
    """Connect, EHLO, optional STARTTLS + EHLO, optional AUTH; return timings."""
    timings = {}
    started = time.perf_counter()
    mark = time.perf_counter()
    await client.connect()
    timings['connect_ms'] = (time.perf_counter() - mark) * 1000.0
    mark = time.perf_counter()
    ehlo = await client.ehlo()
    timings['ehlo_ms'] = (time.perf_counter() - mark) * 1000.0
    extensions = parse_ehlo(ehlo)['extensions']
    if ssl_context is not None:
        if 'STARTTLS' not in extensions:
            raise SMTPError('STARTTLS was not advertised')
        mark = time.perf_counter()
        await client.starttls(ssl_context)
        timings['tls_ms'] = (time.perf_counter() - mark) * 1000.0
        mark = time.perf_counter()
        ehlo = await client.ehlo()
        timings['post_tls_ehlo_ms'] = (time.perf_counter() - mark) * 1000.0
        extensions = parse_ehlo(ehlo)['extensions']
    if auth is not None:
        mechanism, username, password = auth
        advertised = extensions.get('AUTH', [])
        if mechanism.upper() not in advertised:
            raise SMTPError(f'AUTH {mechanism} was not advertised: {advertised}')
        mark = time.perf_counter()
        await client.authenticate(mechanism, username, password)
        timings['auth_ms'] = (time.perf_counter() - mark) * 1000.0
    timings['setup_ms'] = (time.perf_counter() - started) * 1000.0
    return timings


def distribute(total, buckets):
    if buckets <= 0:
        raise ValueError('buckets must be positive')
    return [total // buckets + (1 if index < total % buckets else 0) for index in range(buckets)]


async def deliver_messages(client, count, fixture):
    latencies = []
    for _ in range(count):
        latency, _ = await client.send(SENDER, RECIPIENT, fixture.wire)
        latencies.append(latency)
    return latencies

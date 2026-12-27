#!/usr/bin/env python3
"""SMTP benchmark scenarios for cosmira/connect; telemetry and results stay in --output."""

import argparse
import asyncio
import base64
import pathlib
import platform
import subprocess
import sys
import time

import harness as h
from smtp import MIB

DEFAULT_TLS_MESSAGES = 200
DEFAULT_TLS_CLIENTS = 4
DEFAULT_AUTH_MESSAGES = 50
DEFAULT_MIME_SIZE_MIB = 1.0
DEFAULT_MIME_MESSAGES = 20
DEFAULT_SOAK_DURATION = 30.0
DEFAULT_SOAK_CLIENTS = 6
DEFAULT_MULTI_CLIENTS = 4
DEFAULT_MULTI_MESSAGES = 1000
SOAK_FIXTURE_BYTES = 4096


def create_output(directory):
    directory = pathlib.Path(directory)
    directory.mkdir(parents=True, exist_ok=False)
    return directory


def environment():
    try:
        php = subprocess.run(['php', '-r', 'echo PHP_VERSION;'], capture_output=True, text=True, check=True).stdout.strip()
    except (OSError, subprocess.CalledProcessError):
        php = None
    return {
        'platform': platform.platform(),
        'machine': platform.machine(),
        'python': platform.python_version(),
        'php': php,
        'quick': h.quick_enabled(),
    }


def save_result(directory, scenario, quick, result):
    directory = pathlib.Path(directory)
    h.write_json(directory / 'result.json', result)
    h.write_json(directory / 'environment.json', {'scenario': scenario, 'quick': quick, 'environment': environment()})
    return result


def _auth_spec(mechanism):
    return mechanism.upper(), h.USERNAME, h.PASSWORD


def _auth_callback():
    return {'username': h.USERNAME, 'password': h.PASSWORD}


def _rates(accepted, payload_bytes, seconds):
    per_second = accepted / seconds if seconds > 0 else 0.0
    mib_per_second = accepted * payload_bytes / MIB / seconds if seconds > 0 else 0.0
    return per_second, mib_per_second


async def prepare_clients(host, port, count, ssl_context=None, auth=None):
    clients = [h.SMTPClient(host, port) for _ in range(count)]
    started = time.perf_counter()
    outcomes = await asyncio.gather(
        *(h.establish(client, ssl_context=ssl_context, auth=auth) for client in clients),
        return_exceptions=True,
    )
    setup_seconds = time.perf_counter() - started
    active, timings, errors = [], [], []
    for index, outcome in enumerate(outcomes):
        if isinstance(outcome, Exception):
            errors.append(f'setup[{index}]: {type(outcome).__name__}: {outcome}')
        else:
            timings.append(outcome)
            active.append(clients[index])
    return {'clients': clients, 'active': active, 'timings': timings, 'errors': errors, 'setup_seconds': setup_seconds}


async def close_all(clients):
    await asyncio.gather(*(client.close() for client in clients), return_exceptions=True)


async def deliver_batch(clients, messages, fixture):
    if not clients:
        return {'seconds': 0.0, 'latencies': [], 'accepted': 0, 'errors': []}
    counts = h.distribute(messages, len(clients))
    started = time.perf_counter()
    outcomes = await asyncio.gather(
        *(h.deliver_messages(client, count, fixture) for client, count in zip(clients, counts)),
        return_exceptions=True,
    )
    seconds = time.perf_counter() - started
    latencies, accepted, errors = [], 0, []
    for index, outcome in enumerate(outcomes):
        if isinstance(outcome, Exception):
            errors.append(f'delivery[{index}]: {type(outcome).__name__}: {outcome}')
        else:
            latencies.extend(outcome)
            accepted += len(outcome)
    return {'seconds': seconds, 'latencies': latencies, 'accepted': accepted, 'errors': errors}


async def finish_clients(prepared):
    outcomes = await asyncio.gather(*(client.quit() for client in prepared['active']), return_exceptions=True)
    return [
        f'quit[{index}]: {type(outcome).__name__}: {outcome}'
        for index, outcome in enumerate(outcomes)
        if isinstance(outcome, Exception)
    ]


async def run_delivery_workload(host, port, client_count, messages, fixture, ssl_context=None, auth=None, start_at=None):
    prepared = await prepare_clients(host, port, client_count, ssl_context=ssl_context, auth=auth)
    try:
        if start_at is not None:
            delay = start_at - time.time()
            if delay > 0:
                await asyncio.sleep(delay)
        batch = await deliver_batch(prepared['active'], len(prepared['active']) * messages, fixture)
        quit_errors = await finish_clients(prepared)
        finished_at = time.time()
    finally:
        await close_all(prepared['clients'])
    return {
        'errors': prepared['errors'] + batch['errors'] + quit_errors,
        'setup_timings': prepared['timings'],
        'setup_seconds': prepared['setup_seconds'],
        'delivery_seconds': batch['seconds'],
        'delivery_finished_at': finished_at,
        'latencies': batch['latencies'],
        'accepted': batch['accepted'],
        'clients_established': len(prepared['active']),
    }


def _delivery_result(scenario, workload, status, target, fixture, params, quick):
    accepted = workload['accepted'] if workload else 0
    delivery_seconds = workload['delivery_seconds'] if workload else 0.0
    per_second, mib_per_second = _rates(accepted, fixture.size, delivery_seconds)
    return {
        'scenario': scenario,
        'status': status,
        'quick': quick,
        'params': params,
        'fixture': fixture.metadata(),
        'target_messages': target,
        'accepted': accepted,
        'clients_established': workload['clients_established'] if workload else 0,
        'setup_seconds': workload['setup_seconds'] if workload else 0.0,
        'delivery_seconds': delivery_seconds,
        'handshake': h.summarize_timings(workload['setup_timings']) if workload else None,
        'delivery_latency': h.latency_stats(workload['latencies']) if workload else None,
        'messages_per_second': per_second,
        'payload_mib_per_second': mib_per_second,
    }


def _validate_delivery(directory, server, fixture, workload, target, errors):
    try:
        summary = h.read_server_summary(directory)
    except RuntimeError as exc:
        summary = {}
        errors.append(str(exc))
    if workload and workload['accepted'] != target:
        errors.append(f'accepted {workload["accepted"]} != target {target}')
    if summary:
        errors.extend(h.validate_summary(summary, workload['accepted'] if workload else 0, fixture.size, server))
    return summary


def run_tls(directory, quick, clients=None, messages=None, size=16_384):
    directory = pathlib.Path(directory)
    clients = clients or (2 if quick else DEFAULT_TLS_CLIENTS)
    messages = messages or (40 if quick else DEFAULT_TLS_MESSAGES)
    if clients < 1 or messages < 1 or size < 1:
        raise ValueError('clients, messages and size must be positive')
    cert, key = h.generate_tls_credentials(directory / 'tls')
    fixture = h.text_fixture(size)
    config = h.build_server_config(
        directory, port=0,
        tls={'certificate': str(cert), 'privateKey': str(key)},
        expectedProtocol='ESMTPS',
        expectedSha256=fixture.sha256,
        maxMessageBytes=h.max_message_bytes(fixture.size),
        maxConnections=max(1024, clients * 2),
        idleTimeout=120,
    )
    server = h.ServerProcess(directory, config)
    ssl_context = h.ssl_client_context(cert)
    errors, workload = [], None
    try:
        server.start()
        workload = asyncio.run(run_delivery_workload(
            server.host, server.port, clients, messages, fixture, ssl_context=ssl_context,
        ))
        errors.extend(workload['errors'])
    except Exception as exc:
        errors.append(f'{type(exc).__name__}: {exc}')
    finally:
        server.stop()
    target = clients * messages
    summary = _validate_delivery(directory, server, fixture, workload, target, errors)
    result = _delivery_result(
        'tls', workload, 'passed' if not errors and workload and workload['accepted'] == target else 'failed',
        target, fixture, {'clients': clients, 'messages_per_client': messages}, quick,
    )
    result.update({'server': summary, 'errors': errors})
    return result


def run_auth_stage(stage_dir, cert, key, mechanism, clients, messages, auth_limit, quick=False):
    stage_dir = pathlib.Path(stage_dir)
    stage_dir.mkdir(parents=True, exist_ok=False)
    fixture = h.text_fixture(16_384)
    config = h.build_server_config(
        stage_dir, port=0,
        tls={'certificate': str(cert), 'privateKey': str(key)},
        authenticate=_auth_callback(),
        expectedProtocol='ESMTPSA',
        expectedIdentity=h.USERNAME,
        expectedSha256=fixture.sha256,
        maxMessageBytes=h.max_message_bytes(fixture.size),
        maxConnections=max(1024, clients * 2),
        idleTimeout=120,
        maxAuthAttempts=auth_limit,
    )
    server = h.ServerProcess(stage_dir, config)
    context = h.ssl_client_context(cert)
    errors, workload = [], None
    try:
        server.start()
        workload = asyncio.run(run_delivery_workload(
            server.host, server.port, clients, messages, fixture,
            ssl_context=context, auth=_auth_spec(mechanism),
        ))
        errors.extend(workload['errors'])
    except Exception as exc:
        errors.append(f'{type(exc).__name__}: {exc}')
    finally:
        server.stop()
    try:
        summary = h.read_server_summary(stage_dir)
    except RuntimeError as exc:
        summary = {}
        errors.append(str(exc))
    if summary:
        errors.extend(h.validate_summary(summary, workload['accepted'] if workload else 0, fixture.size, server))
        for field, expected in [('auth_calls', clients), ('auth_successes', clients), ('auth_failures', 0)]:
            if summary.get(field) != expected:
                errors.append(f'{field} {summary.get(field)} != expected {expected}')
    target = clients * messages
    if workload and workload['accepted'] != target:
        errors.append(f'accepted {workload["accepted"]} != target {target}')
    result = _delivery_result(
        'auth', workload, 'passed' if not errors and workload and workload['accepted'] == target else 'failed',
        target, fixture, {'mechanism': mechanism, 'clients': clients, 'messages_per_client': messages}, quick,
    )
    result.update({'mechanism': mechanism, 'server': summary, 'errors': errors})
    return result


async def rate_limit_probe(server, context, limit, rechecks):
    errors, failure_latencies, throttle_latencies = [], [], []
    failure_texts, throttle_texts = [], []
    connections = attempts = throttle_seen = closed_checks = closed_successes = 0
    wrong_token = base64.b64encode(f'\0{h.USERNAME}\0wrong-password'.encode()).decode('ascii')
    valid_token = base64.b64encode(f'\0{h.USERNAME}\0{h.PASSWORD}'.encode()).decode('ascii')

    async def open_client():
        client = h.SMTPClient(server.host, server.port)
        await h.establish(client, ssl_context=context)
        return client

    async def expect_closed(client, label):
        nonlocal closed_checks, closed_successes
        closed_checks += 1
        try:
            await client.wait_closed()
            closed_successes += 1
        except Exception as exc:
            errors.append(f'{label}: {exc}')

    try:
        while not throttle_seen and attempts < limit + 2:
            client = await open_client()
            connections += 1
            failures_here = 0
            try:
                while failures_here < 5:
                    attempts += 1
                    mark = time.perf_counter()
                    reply = await client.command(f'AUTH PLAIN {wrong_token}')
                    latency_ms = (time.perf_counter() - mark) * 1000.0
                    if reply.code == 535:
                        failures_here += 1
                        failure_latencies.append(latency_ms)
                        failure_texts.append(f'{reply.code} {reply.text}')
                        if failures_here >= 5:
                            await expect_closed(client, 'after five failures')
                    elif reply.code == 454:
                        throttle_latencies.append(latency_ms)
                        throttle_texts.append(f'{reply.code} {reply.text}')
                        throttle_seen = True
                        await expect_closed(client, 'after limiter exhaustion')
                        break
                    else:
                        errors.append(f'unexpected AUTH reply: {reply.code} {reply.text}')
                        break
            finally:
                await client.close()
            if not throttle_seen and failures_here < 5:
                break
        for _ in range(rechecks):
            client = await open_client()
            connections += 1
            try:
                mark = time.perf_counter()
                reply = await client.command(f'AUTH PLAIN {valid_token}')
                latency_ms = (time.perf_counter() - mark) * 1000.0
                if reply.code == 454:
                    throttle_latencies.append(latency_ms)
                    throttle_texts.append(f'{reply.code} {reply.text}')
                    await expect_closed(client, 'after limiter exhaustion recheck')
                else:
                    errors.append(f'expected 454 on valid recheck, got {reply.code} {reply.text}')
            finally:
                await client.close()
    except Exception as exc:
        errors.append(f'probe: {type(exc).__name__}: {exc}')
    if not throttle_seen:
        errors.append('limiter never returned 454')
    if len(failure_latencies) != limit:
        errors.append(f'failed AUTH replies {len(failure_latencies)} != limit {limit}')
    if closed_checks and closed_successes != closed_checks:
        errors.append(f'connection closes {closed_successes}/{closed_checks}')
    return {
        'errors': errors,
        'throttle_seen': throttle_seen,
        'limit': limit,
        'connections': connections,
        'failed_auth_replies': len(failure_latencies),
        'throttle_replies': len(throttle_latencies),
        'auth_requests': attempts + rechecks,
        'attempts_before_throttle': len(failure_latencies) + 1 if throttle_seen else None,
        'failure_latency': h.latency_stats(failure_latencies),
        'throttle_latency': h.latency_stats(throttle_latencies),
        'failure_responses': sorted(set(failure_texts)),
        'throttle_responses': sorted(set(throttle_texts)),
        'connections_closed_expected': closed_checks,
        'connections_closed_observed': closed_successes,
    }


def run_rate_limit_stage(stage_dir, cert, key, limit, rechecks):
    stage_dir = pathlib.Path(stage_dir)
    stage_dir.mkdir(parents=True, exist_ok=False)
    config = h.build_server_config(
        stage_dir, port=0,
        tls={'certificate': str(cert), 'privateKey': str(key)},
        authenticate=_auth_callback(),
        maxAuthAttempts=limit,
        authWindow=60,
        maxConnections=64,
        idleTimeout=120,
    )
    server = h.ServerProcess(stage_dir, config)
    context = h.ssl_client_context(cert)
    errors, probe = [], None
    try:
        server.start()
        probe = asyncio.run(rate_limit_probe(server, context, limit, rechecks))
        errors.extend(probe.pop('errors'))
    except Exception as exc:
        errors.append(f'{type(exc).__name__}: {exc}')
    finally:
        server.stop()
    summary = {}
    try:
        summary = h.read_server_summary(stage_dir)
    except RuntimeError as exc:
        errors.append(str(exc))
    if summary:
        errors.extend(h.validate_summary(summary, 0, 0, server))
        for field, expected in [('auth_calls', limit), ('auth_successes', 0), ('auth_failures', limit)]:
            if summary.get(field) != expected:
                errors.append(f'{field} {summary.get(field)} != expected {expected}')
    return {
        'status': 'passed' if not errors and probe and probe['throttle_seen'] else 'failed',
        'limit': limit,
        'auth_window_seconds': 60,
        'rechecks': rechecks,
        'probe': probe,
        'server': summary,
        'errors': errors,
    }


def run_auth(directory, quick, clients=None, messages=None, mechanism='both', auth_limit=10):
    directory = pathlib.Path(directory)
    clients = clients or (2 if quick else 4)
    messages = messages or (20 if quick else DEFAULT_AUTH_MESSAGES)
    if clients < 1 or messages < 1 or auth_limit < 1:
        raise ValueError('clients, messages and auth-limit must be positive')
    cert, key = h.generate_tls_credentials(directory / 'tls')
    stages, errors = {}, []
    mechanisms = {'plain': ['plain'], 'login': ['login'], 'both': ['plain', 'login']}[mechanism]
    for name in mechanisms:
        stage = run_auth_stage(directory / name, cert, key, name, clients, messages, auth_limit, quick=quick)
        stages[name] = stage
        errors.extend(f'{name}: {error}' for error in stage['errors'])
    limit = max(1, auth_limit // 2) if quick else auth_limit * 2
    limit_stage = run_rate_limit_stage(directory / 'rate-limit', cert, key, limit, 2 if quick else 5)
    stages['rate_limit'] = limit_stage
    errors.extend(f'rate_limit: {error}' for error in limit_stage['errors'])
    return {
        'scenario': 'auth',
        'status': 'passed' if not errors and all(stage['status'] == 'passed' for stage in stages.values()) else 'failed',
        'quick': quick,
        'params': {'clients': clients, 'messages_per_client': messages, 'mechanism': mechanism, 'auth_limit': auth_limit},
        'stages': stages,
        'errors': errors,
    }


def run_mime(directory, quick, clients=None, messages=None, size_mib=None):
    directory = pathlib.Path(directory)
    clients = clients or (1 if quick else 2)
    messages = messages or (2 if quick else DEFAULT_MIME_MESSAGES)
    size_mib = size_mib if size_mib is not None else (0.1 if quick else DEFAULT_MIME_SIZE_MIB)
    if clients < 1 or messages < 1 or size_mib <= 0 or size_mib > 256:
        raise ValueError('clients/messages must be positive; --size must be > 0 and <= 256 MiB')
    fixture = h.mime_fixture(int(size_mib * MIB))
    config = h.build_server_config(
        directory, port=0,
        expectedProtocol='ESMTP',
        expectedSha256=fixture.sha256,
        expectedSender=h.SENDER,
        expectedRecipient=h.RECIPIENT,
        maxMessageBytes=h.max_message_bytes(fixture.size),
        maxConnections=max(1024, clients * 2),
        idleTimeout=180,
        connectionTimeout=900,
    )
    server = h.ServerProcess(directory, config)
    errors, workload = [], None
    try:
        server.start()
        workload = asyncio.run(run_delivery_workload(server.host, server.port, clients, messages, fixture))
        errors.extend(workload['errors'])
    except Exception as exc:
        errors.append(f'{type(exc).__name__}: {exc}')
    finally:
        server.stop()
    target = clients * messages
    summary = _validate_delivery(directory, server, fixture, workload, target, errors)
    result = _delivery_result(
        'mime', workload, 'passed' if not errors and workload and workload['accepted'] == target else 'failed',
        target, fixture, {'clients': clients, 'messages_per_client': messages, 'size_mib_requested': size_mib}, quick,
    )
    result.update({'server': summary, 'errors': errors})
    return result


async def run_soak_workers(duration, endpoints, pids, fixture, tls_context, counts):
    deadline = time.monotonic() + duration
    started_at = time.monotonic()
    cycles_attempted = messages_accepted = 0
    accepted_by_server = {'open': 0, 'auth': 0}
    errors, rss_samples, latencies = [], [], []

    async def sampler():
        while time.monotonic() < deadline:
            total = 0
            for pid in pids:
                usage = h.process_usage(pid)
                if usage is not None:
                    total += usage[1]
            if total:
                rss_samples.append(total)
            await asyncio.sleep(0.2)

    async def connect(client, kind):
        if kind == 'plain':
            return await h.establish(client)
        if kind == 'tls':
            return await h.establish(client, ssl_context=tls_context)
        return await h.establish(client, ssl_context=tls_context, auth=_auth_spec('login'))

    async def worker(kind, index):
        nonlocal cycles_attempted, messages_accepted
        host, port = endpoints[kind]
        server_key = 'auth' if kind == 'auth' else 'open'
        client = h.SMTPClient(host, port)
        try:
            await connect(client, kind)
        except Exception as exc:
            errors.append(f'{kind}[{index}] setup: {type(exc).__name__}: {exc}')
            await client.close()
            return
        try:
            while time.monotonic() < deadline:
                cycles_attempted += 1
                try:
                    latency, _ = await client.send(h.SENDER, h.RECIPIENT, fixture.wire)
                    latencies.append(latency)
                    messages_accepted += 1
                    accepted_by_server[server_key] += 1
                except Exception as exc:
                    errors.append(f'{kind}[{index}] delivery: {type(exc).__name__}: {exc}')
                    await client.close()
                    if time.monotonic() >= deadline:
                        return
                    client = h.SMTPClient(host, port)
                    try:
                        await connect(client, kind)
                    except Exception as reconnect_exc:
                        errors.append(f'{kind}[{index}] reconnect: {type(reconnect_exc).__name__}: {reconnect_exc}')
                        await client.close()
                        return
        finally:
            await client.close()

    tasks = [asyncio.create_task(sampler())]
    for kind in ('plain', 'tls', 'auth'):
        tasks.extend(asyncio.create_task(worker(kind, index)) for index in range(counts[kind]))
    outcomes = await asyncio.gather(*tasks, return_exceptions=True)
    for outcome in outcomes:
        if isinstance(outcome, Exception):
            errors.append(f'worker: {type(outcome).__name__}: {outcome}')
    return {
        'duration_actual_seconds': time.monotonic() - started_at,
        'cycles_attempted': cycles_attempted,
        'messages_accepted': messages_accepted,
        'accepted_by_server': accepted_by_server,
        'latencies': latencies,
        'errors': errors,
        'rss_samples': rss_samples,
    }


def run_soak(directory, quick, duration=None, clients=None):
    directory = pathlib.Path(directory)
    duration = duration if duration is not None else (2.0 if quick else DEFAULT_SOAK_DURATION)
    clients = clients or (3 if quick else DEFAULT_SOAK_CLIENTS)
    if duration <= 0 or clients < 3:
        raise ValueError('--duration must be positive and --clients must be at least 3 (plain/TLS/AUTH mix)')
    cert, key = h.generate_tls_credentials(directory / 'tls')
    fixture = h.text_fixture(SOAK_FIXTURE_BYTES)
    open_dir = directory / 'server-open'
    auth_dir = directory / 'server-auth'
    open_dir.mkdir()
    auth_dir.mkdir()
    common = {
        'port': 0,
        'tls': {'certificate': str(cert), 'privateKey': str(key)},
        'expectedSha256': fixture.sha256,
        'maxMessageBytes': h.max_message_bytes(fixture.size),
        'maxConnections': max(1024, clients * 4),
        'idleTimeout': 120,
        'connectionTimeout': 900,
        'maxAuthAttempts': 1_000_000,
    }
    open_server = h.ServerProcess(open_dir, h.build_server_config(open_dir, **common))
    auth_server = h.ServerProcess(auth_dir, h.build_server_config(auth_dir, authenticate=_auth_callback(), **common))
    context = h.ssl_client_context(cert)
    errors, workload = [], None
    try:
        open_server.start()
        auth_server.start()
        endpoints = {
            'plain': (open_server.host, open_server.port),
            'tls': (open_server.host, open_server.port),
            'auth': (auth_server.host, auth_server.port),
        }
        base, remainder = divmod(clients, 3)
        counts = {
            'plain': base + (1 if remainder >= 1 else 0),
            'tls': base + (1 if remainder >= 2 else 0),
            'auth': base,
        }
        workload = asyncio.run(run_soak_workers(
            duration, endpoints, [open_server.pid, auth_server.pid], fixture, context, counts,
        ))
        errors.extend(workload['errors'])
    except Exception as exc:
        errors.append(f'{type(exc).__name__}: {exc}')
    finally:
        open_server.stop()
        auth_server.stop()
    summaries = {}
    for name, server, server_dir in (
        ('open', open_server, open_dir),
        ('auth', auth_server, auth_dir),
    ):
        try:
            summary = h.read_server_summary(server_dir)
        except RuntimeError as exc:
            summary = {}
            errors.append(f'{name}: {exc}')
        if summary:
            expected = workload['accepted_by_server'][name] if workload else 0
            errors.extend(f'{name}: {error}' for error in h.validate_summary(summary, expected, fixture.size, server))
            if name == 'auth' and summary.get('auth_failures') != 0:
                errors.append(f'auth: auth_failures {summary.get("auth_failures")} != 0')
        summaries[name] = summary
    accepted = workload['messages_accepted'] if workload else 0
    elapsed = workload['duration_actual_seconds'] if workload else 0.0
    cycles = workload['cycles_attempted'] if workload else 0
    if workload and cycles < accepted:
        errors.append(f'accepted {accepted} > cycles attempted {cycles}')
    rss_samples = workload['rss_samples'] if workload else []
    if rss_samples and max(rss_samples) > h.MIB_BOUND:
        errors.append(f'server RSS {max(rss_samples)} exceeded {h.MIB_BOUND} bytes')
    rss_mib = None
    if rss_samples:
        rss_mib = {
            'min': min(rss_samples) / MIB,
            'max': max(rss_samples) / MIB,
            'last': rss_samples[-1] / MIB,
            'samples': len(rss_samples),
        }
    per_second, mib_per_second = _rates(accepted, fixture.size, elapsed)
    return {
        'scenario': 'soak',
        'status': 'passed' if not errors and workload and accepted > 0 else 'failed',
        'quick': quick,
        'params': {'duration_seconds_requested': duration, 'clients': clients, 'worker_counts': counts if workload else None},
        'fixture': fixture.metadata(),
        'duration_actual_seconds': elapsed,
        'clients': clients,
        'cycles_attempted': cycles,
        'messages_accepted': accepted,
        'accepted_by_server': workload['accepted_by_server'] if workload else None,
        'messages_per_second': per_second,
        'payload_mib_per_second': mib_per_second,
        'error_rate_percent': 100.0 * len(errors) / max(1, cycles),
        'errors_count': len(errors),
        'delivery_latency': h.latency_stats(workload['latencies'] if workload else []),
        'rss_mib': rss_mib,
        'server': summaries,
        'errors': errors,
    }


async def run_server_clients(servers, clients_per_server, messages_per_server, fixture):
    prepared = await asyncio.gather(
        *(prepare_clients(server.host, server.port, clients_per_server) for server in servers)
    )
    errors, setup_timings = [], []
    for item in prepared:
        errors.extend(item['errors'])
        setup_timings.extend(item['timings'])
    batches = []
    try:
        started = time.perf_counter()
        batches = await asyncio.gather(
            *(deliver_batch(item['active'], messages_per_server * clients_per_server, fixture) for item in prepared)
        )
        delivery_seconds = time.perf_counter() - started
        for batch in batches:
            errors.extend(batch['errors'])
        quit_lists = await asyncio.gather(*(finish_clients(item) for item in prepared))
        for quit_errors in quit_lists:
            errors.extend(quit_errors)
    finally:
        await asyncio.gather(*(close_all(item['clients']) for item in prepared))
    return {
        'errors': errors,
        'setup_timings': setup_timings,
        'setup_seconds': max((item['setup_seconds'] for item in prepared), default=0.0),
        'delivery_seconds': delivery_seconds if batches else 0.0,
        'latencies': [latency for batch in batches for latency in batch['latencies']],
        'accepted': sum(batch['accepted'] for batch in batches),
        'per_server_accepted': [batch['accepted'] for batch in batches],
    }


def run_server_scaling(stage_root, fixture, instances, clients_per_server, messages_per_server):
    stages, all_errors = [], []
    for count in instances:
        stage_dir = stage_root / f'{count}-instances'
        stage_dir.mkdir(parents=True, exist_ok=False)
        ports = h.allocate_free_ports(count)
        servers, stage_errors, workload = [], [], None
        try:
            for index, port in enumerate(ports):
                srv_dir = stage_dir / f'server-{index}'
                config = h.build_server_config(
                    srv_dir, port,
                    expectedProtocol='ESMTP',
                    expectedSha256=fixture.sha256,
                    maxMessageBytes=h.max_message_bytes(fixture.size),
                    maxConnections=max(1024, count * clients_per_server * 2),
                    idleTimeout=120,
                    connectionTimeout=600,
                )
                server = h.ServerProcess(srv_dir, config)
                server.start()
                if server.port != port:
                    stage_errors.append(f'server {index} bound {server.port}, expected {port}')
                servers.append(server)
            workload = asyncio.run(run_server_clients(servers, clients_per_server, messages_per_server, fixture))
            stage_errors.extend(workload['errors'])
        except Exception as exc:
            stage_errors.append(f'{type(exc).__name__}: {exc}')
        finally:
            for server in servers:
                server.stop()
        server_summaries = []
        for index, server in enumerate(servers):
            srv_dir = stage_dir / f'server-{index}'
            try:
                summary = h.read_server_summary(srv_dir)
            except RuntimeError as exc:
                stage_errors.append(f'server {index}: {exc}')
                continue
            server_summaries.append(summary)
            expected = workload['per_server_accepted'][index] if workload and index < len(workload['per_server_accepted']) else 0
            stage_errors.extend(f'server {index}: {error}' for error in h.validate_summary(summary, expected, fixture.size, server))
        target = count * clients_per_server * messages_per_server
        accepted = workload['accepted'] if workload else 0
        delivery_seconds = workload['delivery_seconds'] if workload else 0.0
        if workload and accepted != target:
            stage_errors.append(f'accepted {accepted} != target {target}')
        per_second, mib_per_second = _rates(accepted, fixture.size, delivery_seconds)
        stage = {
            'instances': count,
            'status': 'passed' if not stage_errors and workload and accepted == target else 'failed',
            'clients_per_server': clients_per_server,
            'messages_per_server': messages_per_server,
            'target_messages': target,
            'messages_accepted': accepted,
            'setup_seconds': workload['setup_seconds'] if workload else 0.0,
            'delivery_seconds': delivery_seconds,
            'aggregate_messages_per_second': per_second,
            'aggregate_payload_mib_per_second': mib_per_second,
            'per_server_messages_per_second': per_second / count if count else 0.0,
            'handshake': h.summarize_timings(workload['setup_timings']) if workload else None,
            'delivery_latency': h.latency_stats(workload['latencies']) if workload else None,
            'server_summaries': server_summaries,
            'errors': stage_errors,
        }
        stages.append(stage)
        all_errors.extend(f'{count} instances: {error}' for error in stage_errors)
    baseline_rate = stages[0]['aggregate_messages_per_second'] if stages else 0.0
    for stage in stages:
        if stage['instances'] == 1:
            stage['speedup_vs_1'] = 1.0 if baseline_rate > 0 else None
            stage['scaling_efficiency_percent'] = 100.0 if baseline_rate > 0 else None
        elif baseline_rate > 0:
            stage['speedup_vs_1'] = stage['aggregate_messages_per_second'] / baseline_rate
            stage['scaling_efficiency_percent'] = 100.0 * stage['speedup_vs_1'] / stage['instances']
        else:
            stage['speedup_vs_1'] = None
            stage['scaling_efficiency_percent'] = None
    return {'baseline_messages_per_second': baseline_rate, 'stages': stages, 'errors': all_errors}


def client_worker_main(args):
    fixture = h.text_fixture(args.size)
    try:
        workload = asyncio.run(run_delivery_workload(
            args.host, args.port, args.clients, args.messages, fixture, start_at=args.start_at,
        ))
        result = {
            'clients': args.clients,
            'messages_accepted': workload['accepted'],
            'setup_seconds': workload['setup_seconds'],
            'delivery_seconds': workload['delivery_seconds'],
            'delivery_finished_at': workload['delivery_finished_at'],
            'setup_timings': workload['setup_timings'],
            'latencies': workload['latencies'],
            'errors': workload['errors'],
        }
    except Exception as exc:
        result = {
            'clients': args.clients,
            'messages_accepted': 0,
            'setup_seconds': 0.0,
            'delivery_seconds': 0.0,
            'delivery_finished_at': None,
            'setup_timings': [],
            'latencies': [],
            'errors': [f'{type(exc).__name__}: {exc}'],
        }
    h.write_json(args.output, result)
    return 0 if not result['errors'] else 1


def run_client_scaling(stage_root, fixture, processes_list, clients_per_process, messages_per_process):
    stages, all_errors = [], []
    script = pathlib.Path(__file__).resolve()
    for count in processes_list:
        stage_dir = stage_root / f'{count}-processes'
        stage_dir.mkdir(parents=True, exist_ok=False)
        port = h.allocate_free_ports(1)[0]
        srv_dir = stage_dir / 'server'
        config = h.build_server_config(
            srv_dir, port,
            expectedProtocol='ESMTP',
            expectedSha256=fixture.sha256,
            maxMessageBytes=h.max_message_bytes(fixture.size),
            maxConnections=max(1024, count * clients_per_process * 2),
            idleTimeout=120,
            connectionTimeout=600,
        )
        server = h.ServerProcess(srv_dir, config)
        workers, stage_errors, results, sync_start = [], [], [], None
        try:
            server.start()
            if server.port != port:
                stage_errors.append(f'server bound {server.port}, expected {port}')
            sync_start = time.time() + 0.5
            for index in range(count):
                result_path = stage_dir / f'worker-{index}.json'
                stderr_path = stage_dir / f'worker-{index}.stderr'
                command = [
                    sys.executable, str(script), '_worker',
                    '--host', server.host, '--port', str(server.port),
                    '--clients', str(clients_per_process), '--messages', str(messages_per_process),
                    '--size', str(fixture.size), '--start-at', f'{sync_start:.6f}', '--output', str(result_path),
                ]
                with stderr_path.open('w') as errfile:
                    process = subprocess.Popen(command, stdout=subprocess.DEVNULL, stderr=errfile, start_new_session=True)
                workers.append({'process': process, 'result_path': result_path, 'stderr_path': stderr_path})
            deadline = time.monotonic() + 180.0
            for index, worker in enumerate(workers):
                process = worker['process']
                try:
                    process.wait(timeout=max(0.1, deadline - time.monotonic()))
                except subprocess.TimeoutExpired:
                    stage_errors.append(f'worker {index} timed out')
                    h.terminate_process(process, timeout=5.0, process_group=True)
                stderr = worker['stderr_path'].read_text().strip() if worker['stderr_path'].exists() else ''
                if stderr:
                    stage_errors.append(f'worker {index} stderr: {stderr[:300]}')
                if not worker['result_path'].exists():
                    stage_errors.append(f'worker {index} produced no result')
                    continue
                outcome = h.read_json(worker['result_path'])
                results.append(outcome)
                stage_errors.extend(f'worker {index}: {error}' for error in outcome.get('errors', []))
        except Exception as exc:
            stage_errors.append(f'{type(exc).__name__}: {exc}')
        finally:
            for worker in workers:
                h.terminate_process(worker['process'], timeout=5.0, process_group=True)
            server.stop()
        try:
            summary = h.read_server_summary(srv_dir)
        except RuntimeError as exc:
            summary = {}
            stage_errors.append(str(exc))
        accepted = sum(int(outcome.get('messages_accepted', 0)) for outcome in results)
        target = count * clients_per_process * messages_per_process
        if summary:
            stage_errors.extend(h.validate_summary(summary, accepted, fixture.size, server))
        if accepted != target:
            stage_errors.append(f'accepted {accepted} != target {target}')
        finished = [outcome['delivery_finished_at'] for outcome in results if outcome.get('delivery_finished_at') is not None]
        if sync_start is not None and finished:
            delivery_seconds = max(0.0, max(finished) - sync_start)
        else:
            delivery_seconds = max((float(outcome.get('delivery_seconds', 0.0)) for outcome in results), default=0.0)
        per_second, mib_per_second = _rates(accepted, fixture.size, delivery_seconds)
        setup_timings = [timing for outcome in results for timing in outcome.get('setup_timings', [])]
        latencies = [latency for outcome in results for latency in outcome.get('latencies', [])]
        stage = {
            'processes': count,
            'status': 'passed' if not stage_errors and accepted == target else 'failed',
            'clients_per_process': clients_per_process,
            'messages_per_process': messages_per_process,
            'target_messages': target,
            'messages_accepted': accepted,
            'setup_seconds': max((outcome.get('setup_seconds', 0.0) for outcome in results), default=0.0),
            'delivery_seconds': delivery_seconds,
            'aggregate_messages_per_second': per_second,
            'aggregate_payload_mib_per_second': mib_per_second,
            'per_process_messages_per_second': per_second / count if count else 0.0,
            'worker_delivery_seconds': [outcome.get('delivery_seconds') for outcome in results],
            'handshake': h.summarize_timings(setup_timings),
            'delivery_latency': h.latency_stats(latencies),
            'server': summary,
            'errors': stage_errors,
        }
        stages.append(stage)
        all_errors.extend(f'{count} processes: {error}' for error in stage_errors)
    baseline_rate = stages[0]['aggregate_messages_per_second'] if stages else 0.0
    for stage in stages:
        if stage['processes'] == 1:
            stage['speedup_vs_1'] = 1.0 if baseline_rate > 0 else None
            stage['scaling_efficiency_percent'] = 100.0 if baseline_rate > 0 else None
        elif baseline_rate > 0:
            stage['speedup_vs_1'] = stage['aggregate_messages_per_second'] / baseline_rate
            stage['scaling_efficiency_percent'] = 100.0 * stage['speedup_vs_1'] / stage['processes']
        else:
            stage['speedup_vs_1'] = None
            stage['scaling_efficiency_percent'] = None
    return {'baseline_messages_per_second': baseline_rate, 'stages': stages, 'errors': all_errors}


def run_multiprocess(directory, quick, mode='both', instances=None, processes=None, clients=None, messages=None):
    directory = pathlib.Path(directory)
    clients = clients or (2 if quick else DEFAULT_MULTI_CLIENTS)
    messages = messages or (100 if quick else DEFAULT_MULTI_MESSAGES)
    instances = sorted(set(instances if instances is not None else ([1, 2] if quick else [1, 2, 4])))
    processes = sorted(set(processes if processes is not None else ([1, 2] if quick else [1, 2, 4])))
    if clients < 1 or messages < 1:
        raise ValueError('--clients and --messages must be positive')
    if mode in ('servers', 'both'):
        if 1 not in instances or any(value < 1 for value in instances):
            raise ValueError('--instances must include 1 (linearity baseline) and be positive')
    if mode in ('clients', 'both'):
        if 1 not in processes or any(value < 1 for value in processes):
            raise ValueError('--processes must include 1 (linearity baseline) and be positive')
    fixture = h.text_fixture(16_384)
    server_result = client_result = None
    errors = []
    if mode in ('servers', 'both'):
        (directory / 'servers').mkdir(parents=True, exist_ok=False)
        server_result = run_server_scaling(directory / 'servers', fixture, instances, clients, messages)
        errors.extend(f'servers: {error}' for error in server_result['errors'])
    if mode in ('clients', 'both'):
        (directory / 'clients').mkdir(parents=True, exist_ok=False)
        client_result = run_client_scaling(directory / 'clients', fixture, processes, clients, messages)
        errors.extend(f'clients: {error}' for error in client_result['errors'])
    statuses = []
    if server_result:
        statuses.extend(stage['status'] for stage in server_result['stages'])
    if client_result:
        statuses.extend(stage['status'] for stage in client_result['stages'])
    return {
        'scenario': 'multiprocess',
        'status': 'passed' if not errors and statuses and all(status == 'passed' for status in statuses) else 'failed',
        'quick': quick,
        'params': {
            'mode': mode,
            'instances': instances if mode != 'clients' else None,
            'processes': processes if mode != 'servers' else None,
            'clients': clients,
            'messages': messages,
        },
        'fixture': fixture.metadata(),
        'servers': server_result,
        'clients': client_result,
        'errors': errors,
    }


def run_all(directory, quick, duration=None):
    results = {}
    for name in ('tls', 'auth', 'mime', 'soak', 'multiprocess'):
        subdir = create_output(pathlib.Path(directory) / name)
        if name == 'tls':
            result = run_tls(subdir, quick)
        elif name == 'auth':
            result = run_auth(subdir, quick)
        elif name == 'mime':
            result = run_mime(subdir, quick)
        elif name == 'soak':
            result = run_soak(subdir, quick, duration=duration)
        else:
            result = run_multiprocess(subdir, quick)
        save_result(subdir, name, quick, result)
        results[name] = result
    return results


def _fmt(value, digits=1):
    return 'n/a' if value is None else f'{value:.{digits}f}'


def _lat(stats, key):
    stats = stats or {}
    return _fmt(stats.get(key))


def highlight(name, result):
    if name == 'tls':
        handshake = result.get('handshake') or {}
        delivery = result.get('delivery_latency') or {}
        return (
            f"{result.get('accepted', 0)} msgs, {_fmt(result.get('messages_per_second'))} msg/s, "
            f"{_fmt(result.get('payload_mib_per_second'), 2)} MiB/s; TLS handshake p50 "
            f"{_lat(handshake.get('tls_ms'), 'p50_ms')} ms; delivery p50/p95 "
            f"{_lat(delivery, 'p50_ms')}/{_lat(delivery, 'p95_ms')} ms"
        )
    if name == 'auth':
        parts = []
        for mechanism in ('plain', 'login'):
            stage = result.get('stages', {}).get(mechanism)
            if stage:
                handshake = stage.get('handshake') or {}
                delivery = stage.get('delivery_latency') or {}
                parts.append(
                    f"{mechanism}: {stage.get('accepted', 0)} msgs, "
                    f"{_fmt(stage.get('messages_per_second'))} msg/s, auth p50 "
                    f"{_lat(handshake.get('auth_ms'), 'p50_ms')} ms, delivery p95 "
                    f"{_lat(delivery, 'p95_ms')} ms"
                )
        limit_stage = result.get('stages', {}).get('rate_limit')
        if limit_stage:
            probe = limit_stage.get('probe') or {}
            failure = probe.get('failure_latency') or {}
            throttle = probe.get('throttle_latency') or {}
            parts.append(
                f"rate-limit ({limit_stage.get('limit')} fails): 535 p50 "
                f"{_fmt(failure.get('p50_ms'))} ms, 454 p50/p95 "
                f"{_fmt(throttle.get('p50_ms'))}/{_fmt(throttle.get('p95_ms'))} ms"
            )
        return '; '.join(parts)
    if name == 'mime':
        fixture = result.get('fixture') or {}
        delivery = result.get('delivery_latency') or {}
        return (
            f"{_fmt(fixture.get('attachment_bytes', 0) / MIB, 2)} MiB attachment: "
            f"{result.get('accepted', 0)} msgs, {_fmt(result.get('messages_per_second'))} msg/s, "
            f"{_fmt(result.get('payload_mib_per_second'), 2)} MiB/s, delivery p50/p95 "
            f"{_lat(delivery, 'p50_ms')}/{_lat(delivery, 'p95_ms')} ms"
        )
    if name == 'soak':
        delivery = result.get('delivery_latency') or {}
        rss = result.get('rss_mib') or {}
        return (
            f"{result.get('messages_accepted', 0)} msgs in "
            f"{_fmt(result.get('duration_actual_seconds'), 2)} s, "
            f"{_fmt(result.get('messages_per_second'))} msg/s, error rate "
            f"{_fmt(result.get('error_rate_percent'), 2)}%, delivery p50/p95/p99 "
            f"{_lat(delivery, 'p50_ms')}/{_lat(delivery, 'p95_ms')}/{_lat(delivery, 'p99_ms')} ms, "
            f"RSS last/peak {_fmt(rss.get('last'))}/{_fmt(rss.get('max'))} MiB"
        )
    if name == 'multiprocess':
        parts = []
        if result.get('servers'):
            parts.append('servers: ' + ', '.join(
                f"{stage['instances']}x {_fmt(stage.get('aggregate_messages_per_second'))} msg/s "
                f"({_fmt(stage.get('scaling_efficiency_percent'))}% eff)"
                for stage in result['servers']['stages']
            ))
        if result.get('clients'):
            parts.append('client processes: ' + ', '.join(
                f"{stage['processes']}x {_fmt(stage.get('aggregate_messages_per_second'))} msg/s "
                f"({_fmt(stage.get('scaling_efficiency_percent'))}% eff)"
                for stage in result['clients']['stages']
            ))
        return '; '.join(parts)
    return ''


def print_scenario(name, result):
    print(f"{name}: {result['status']}: {highlight(name, result)}")
    for error in result.get('errors', [])[:3]:
        print(f"  error: {error}")


def write_summary_markdown(directory, results, quick):
    lines = [
        '# SMTP benchmark results',
        '',
        f'Quick mode: {"yes" if quick else "no"}. Numbers are environment-dependent; raw telemetry and result.json are in each scenario directory.',
        '',
        '| Scenario | Status | Summary |',
        '|---|---|---|',
    ]
    for name, result in results.items():
        lines.append(f'| {name} | {result["status"]} | {highlight(name, result).replace("|", "/")} |')
    failed = [(name, result) for name, result in results.items() if result['status'] != 'passed']
    if failed:
        lines.extend(['', '## Errors', ''])
        for name, result in failed:
            lines.append(f'### {name}')
            lines.extend(f'- {error}' for error in result.get('errors', []))
    (pathlib.Path(directory) / 'results.md').write_text('\n'.join(lines) + '\n')


def positive_int(value):
    number = int(value)
    if number < 1:
        raise argparse.ArgumentTypeError('must be >= 1')
    return number


def positive_float(value):
    number = float(value)
    if number <= 0:
        raise argparse.ArgumentTypeError('must be > 0')
    return number


def add_common(parser):
    parser.add_argument('--output', required=True, type=pathlib.Path, help='fresh directory for results and telemetry')
    parser.add_argument('--quick', action='store_true', help='scale workload down for smoke runs (also BENCH_QUICK=1)')


def build_parser():
    parser = argparse.ArgumentParser(description='Connect SMTP benchmark scenarios (results stay in --output).')
    sub = parser.add_subparsers(dest='command', required=True)

    tls = sub.add_parser('tls', help='STARTTLS handshake and message delivery throughput/latency')
    add_common(tls)
    tls.add_argument('--clients', type=positive_int)
    tls.add_argument('--messages', type=positive_int, help='messages per client')
    tls.add_argument('--size', type=positive_int, default=16_384, help='text fixture size in bytes')

    auth = sub.add_parser('auth', help='AUTH PLAIN/LOGIN delivery and failed-auth rate limiting')
    add_common(auth)
    auth.add_argument('--clients', type=positive_int)
    auth.add_argument('--messages', type=positive_int, help='messages per login')
    auth.add_argument('--mechanism', choices=('plain', 'login', 'both'), default='both')
    auth.add_argument('--auth-limit', type=positive_int, default=10, help='failed AUTH attempts before 454 throttle')

    mime = sub.add_parser('mime', help='large multipart MIME 8-bit message with attachment')
    add_common(mime)
    mime.add_argument('--clients', type=positive_int)
    mime.add_argument('--messages', type=positive_int, help='messages per client')
    mime.add_argument('--size', type=positive_float, help='attachment size in MiB')

    soak = sub.add_parser('soak', help='mixed plain/TLS/AUTH load with RSS sampling')
    add_common(soak)
    soak.add_argument('--duration', type=positive_float, help='duration in seconds')
    soak.add_argument('--clients', type=positive_int, help='total workers (>=3; split across plain/TLS/AUTH)')

    multi = sub.add_parser('multiprocess', help='server-instance and client-process scaling')
    add_common(multi)
    multi.add_argument('--mode', choices=('servers', 'clients', 'both'), default='both')
    multi.add_argument('--instances', type=positive_int, nargs='+', help='server counts (must include 1)')
    multi.add_argument('--processes', type=positive_int, nargs='+', help='client process counts (must include 1)')
    multi.add_argument('--clients', type=positive_int, help='clients per server/process')
    multi.add_argument('--messages', type=positive_int, help='messages per server/process')

    all_cmd = sub.add_parser('all', help='run every scenario into subdirectories')
    add_common(all_cmd)
    all_cmd.add_argument('--duration', type=positive_float, help='soak duration in seconds')

    worker = sub.add_parser('_worker', help=argparse.SUPPRESS)
    worker.add_argument('--host', default='127.0.0.1')
    worker.add_argument('--port', required=True, type=positive_int)
    worker.add_argument('--clients', required=True, type=positive_int)
    worker.add_argument('--messages', required=True, type=positive_int)
    worker.add_argument('--size', required=True, type=positive_int)
    worker.add_argument('--start-at', type=float)
    worker.add_argument('--output', required=True, type=pathlib.Path)
    return parser


def main(argv=None):
    parser = build_parser()
    args = parser.parse_args(argv)
    if args.command == '_worker':
        return client_worker_main(args)
    quick = h.quick_enabled(args.quick)
    try:
        output = create_output(args.output)
    except FileExistsError:
        parser.error(f'output directory already exists: {args.output}')
    if args.command == 'all':
        results = run_all(output, quick, duration=args.duration)
        errors = [f'{name}: {error}' for name, result in results.items() for error in result.get('errors', [])]
        passed = all(result['status'] == 'passed' for result in results.values())
        summary = {
            'scenario': 'all',
            'status': 'passed' if passed else 'failed',
            'quick': quick,
            'scenarios': {name: {'status': result['status'], 'errors': result['errors']} for name, result in results.items()},
            'errors': errors,
        }
        save_result(output, 'all', quick, summary)
        write_summary_markdown(output, results, quick)
        for name, result in results.items():
            print_scenario(name, result)
        return 0 if passed else 1
    if args.command == 'tls':
        result = run_tls(output, quick, clients=args.clients, messages=args.messages, size=args.size)
    elif args.command == 'auth':
        result = run_auth(output, quick, clients=args.clients, messages=args.messages,
                          mechanism=args.mechanism, auth_limit=args.auth_limit)
    elif args.command == 'mime':
        result = run_mime(output, quick, clients=args.clients, messages=args.messages, size_mib=args.size)
    elif args.command == 'soak':
        result = run_soak(output, quick, duration=args.duration, clients=args.clients)
    else:
        result = run_multiprocess(output, quick, mode=args.mode, instances=args.instances,
                                  processes=args.processes, clients=args.clients, messages=args.messages)
    save_result(output, args.command, quick, result)
    print_scenario(args.command, result)
    return 0 if result['status'] == 'passed' else 1


if __name__ == '__main__':
    sys.exit(main())

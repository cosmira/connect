#!/usr/bin/env python3
"""Hold real SMTP connections; a requested smtp-source session count is not proof."""

import argparse
import csv
import asyncio
import json
import pathlib
import select
import subprocess
import time

from smtp import ROOT, Monitor


async def read_reply(reader, timeout=2):
    lines = []
    while True:
        line = await asyncio.wait_for(reader.readline(), timeout)
        if not line:
            raise RuntimeError('Connection closed while reading reply')
        lines.append(line)
        if len(line) < 5 or line[3:4] != b'-':
            return lines


async def exercise(server, host, port, directory, mode, targets):
    clients = []
    attempts = []
    monitor = Monitor(directory/'resources.csv', server)
    running = True

    async def collect():
        while running:
            monitor.sample('load')
            if (directory/'receiver.stderr').stat().st_size > 1024 * 1024:
                server.terminate()
                return
            await asyncio.sleep(.05)

    async def connect(semaphore):
        async with semaphore:
            writer = None
            try:
                reader, writer = await asyncio.wait_for(asyncio.open_connection(host, port), 2)
                greeting = await asyncio.wait_for(reader.readline(), 2)
                if not greeting.startswith(b'220 '):
                    raise RuntimeError(repr(greeting))
                if mode == 'data':
                    for command, expected in [(b'EHLO bench.example', b'250 '), (b'MAIL FROM:<>', b'250 '),
                                              (b'RCPT TO:<recipient@example.test>', b'250 '), (b'DATA', b'354 ')]:
                        writer.write(command+b'\r\n')
                        await writer.drain()
                        reply = await read_reply(reader)
                        if not reply[-1].startswith(expected):
                            raise RuntimeError(repr(reply))
                    writer.write((b'x'*900+b'\r\n')*110)
                    await writer.drain()
                clients.append((reader, writer))
                return None
            except Exception as error:
                if writer is not None:
                    writer.close()
                return str(error) or type(error).__name__

    monitor.idle(1, 'baseline')
    collector = asyncio.create_task(collect())
    try:
        for target in targets:
            semaphore = asyncio.Semaphore(16)
            errors = await asyncio.gather(*(connect(semaphore) for _ in range(target-len(clients))))
            await asyncio.sleep(2)
            error_list = [error for error in errors if error is not None]
            noop_ms = None
            responsive = False
            if clients:
                probe = None
                try:
                    if mode == 'data':
                        reader, writer = await asyncio.wait_for(asyncio.open_connection(host, port), 2)
                        probe = writer
                        assert (await asyncio.wait_for(reader.readline(), 2)).startswith(b'220 ')
                    else:
                        reader, writer = clients[0]
                    started = time.monotonic()
                    writer.write(b'NOOP\r\n')
                    await writer.drain()
                    responsive = (await read_reply(reader))[-1].startswith(b'250 ')
                    noop_ms = 1000 * (time.monotonic()-started)
                except Exception as error:
                    error_list.append(str(error) or type(error).__name__)
                finally:
                    if probe is not None:
                        probe.close()
            if mode == 'idle' and responsive:
                async def ping(client):
                    reader, writer = client
                    try:
                        writer.write(b'NOOP\r\n')
                        await asyncio.wait_for(writer.drain(), 2)
                        return (await read_reply(reader))[-1].startswith(b'250 ')
                    except (ConnectionError, TimeoutError, asyncio.TimeoutError):
                        return False
                healthy = sum(await asyncio.gather(*(ping(client) for client in clients)))
            else:
                healthy = sum(not reader.at_eof() for reader, _ in clients)
            with (directory/'php.csv').open() as file:
                telemetry = list(csv.DictReader(file))
            active = int(telemetry[-1]['active']) if telemetry else 0
            if healthy != target or active < target:
                error_list.append(f'Expected {target} live clients; healthy={healthy}, receiver active={active}')
            record = {'healthy_clients': healthy, 'receiver_active': active, 'mode': mode, 'target': target, 'greetings_received': len(clients), 'new_failures': len(error_list),
                      'responsive': responsive, 'noop_ms': noop_ms, 'errors': error_list[:10]}
            attempts.append(record)
            (directory/'results.json').write_text(json.dumps(attempts, indent=2)+'\n')
            print(json.dumps(record), flush=True)
            if error_list or not responsive:
                break
    finally:
        running = False
        await collector
        for _, writer in clients:
            writer.close()
        await asyncio.gather(*(writer.wait_closed() for _, writer in clients), return_exceptions=True)
        monitor.idle(5, 'recovery')
        (directory/'resource-summary.json').write_text(json.dumps(monitor.metrics(), indent=2)+'\n')
        monitor.file.close()
    return attempts


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=pathlib.Path, required=True)
    parser.add_argument('--mode', choices=['idle', 'data'], default='idle')
    parser.add_argument('--targets', type=int, nargs='+', help='Increasing connection counts to probe')
    args = parser.parse_args()
    targets = args.targets or ([100, 250, 450, 500, 510, 512, 514, 516, 520, 750, 1000]
                               if args.mode == 'data' else [100, 250, 500, 750, 900, 1000, 1010, 1020, 1100, 1500, 2000])
    if targets != sorted(set(targets)) or targets[0] < 1:
        parser.error('Targets must be positive, distinct and increasing')
    args.output.mkdir(parents=True)
    (args.output/'messages').mkdir()
    with (args.output/'receiver.stderr').open('w') as stderr:
        server = subprocess.Popen(['php', '-d', 'memory_limit=512M', '-d', 'pcov.enabled=0', '-d', 'opcache.enable_cli=1',
                                   str(ROOT/'benchmarks/receiver.php'), str(args.output), 'files'],
                                  stdout=subprocess.PIPE, stderr=stderr, text=True)
        try:
            assert select.select([server.stdout], [], [], 5)[0], 'No listener startup'
            address = server.stdout.readline().strip().removeprefix('tcp://')
            host, port = address.split(':')
            asyncio.run(exercise(server, host, int(port), args.output, args.mode, targets))
        finally:
            if server.poll() is None:
                server.terminate()
            server.communicate(timeout=5)


if __name__ == '__main__':
    main()

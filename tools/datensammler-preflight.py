#!/usr/bin/env python3
"""Read a completed collector SQLite backup; emit private, unsent dry-run JSON.

This adapter supports heat meters' target_kwh/target_date registers only. It never
substitutes reception time or current totals, executes shell commands or sends data.
"""
import argparse
import datetime as dt
from decimal import Decimal, InvalidOperation
import json
from pathlib import Path
import re
import sqlite3
import time
import hashlib
import os
import subprocess

IDENTIFIER = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.:-]{0,79}\Z')
VALUE = re.compile(r'(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,3})?\Z')


def strict_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate JSON key')
        result[key] = value
    return result


def decode(text):
    return json.loads(text, parse_float=Decimal, parse_constant=lambda _: (_ for _ in ()).throw(ValueError('Non-finite number')), object_pairs_hook=strict_object)


def value_string(value):
    if isinstance(value, bool) or not isinstance(value, (int, Decimal)):
        raise ValueError('Invalid register value')
    try:
        result = format(Decimal(value), 'f')
    except InvalidOperation as exc:
        raise ValueError('Invalid register value') from exc
    if not VALUE.fullmatch(result):
        raise ValueError('Register value requires unsupported precision/range; do not round')
    return result


def berlin_today():
    # Python 3.8 on stock Synology DSM: use the system IANA timezone database.
    if not Path('/usr/share/zoneinfo/Europe/Berlin').is_file():
        raise ValueError('Europe/Berlin timezone data required')
    if not hasattr(time, 'tzset'):
        result = subprocess.run(['/bin/date', '+%Y-%m-%d'], env=dict(os.environ, TZ='Europe/Berlin'), capture_output=True, text=True, check=True, timeout=5)
        return dt.date.fromisoformat(result.stdout.strip())
    old = os.environ.get('TZ')
    try:
        os.environ['TZ'] = 'Europe/Berlin'
        time.tzset()
        return dt.date.fromtimestamp(time.time())
    finally:
        if old is None:
            os.environ.pop('TZ', None)
        else:
            os.environ['TZ'] = old
        time.tzset()


def plan(database, config, cutoff, verify=True):
    if not isinstance(config, dict) or set(config) != {'source', 'devices'} or not isinstance(config['source'], str) or not IDENTIFIER.fullmatch(config['source']):
        raise ValueError('Invalid source configuration')
    devices = config['devices']
    if not isinstance(devices, dict) or not 1 <= len(devices) <= 1000:
        raise ValueError('An explicit device mapping is required')
    if any(not isinstance(key, str) or not isinstance(val, str) or not IDENTIFIER.fullmatch(key) or not IDENTIFIER.fullmatch(val) for key, val in devices.items()) or len(set(devices.values())) != len(devices):
        raise ValueError('Invalid/duplicate device mapping')
    if not isinstance(cutoff, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2}', cutoff) or dt.date.fromisoformat(cutoff) > berlin_today():
        raise ValueError('Invalid cutoff date')
    database = Path(database).resolve(strict=True)
    if not database.is_file() or database.stat().st_size > 2 * 1024**3 or any(Path(str(database) + suffix).exists() for suffix in ('-wal', '-journal')):
        raise ValueError('Use a completed, standalone SQLite backup of at most 2 GiB')
    rows = []
    skipped = 0
    with sqlite3.connect(database.as_uri() + '?mode=ro&immutable=1', uri=True) as conn:
        if hasattr(conn, 'enable_load_extension'):
            conn.enable_load_extension(False)
        conn.execute('PRAGMA query_only=ON')
        conn.execute('PRAGMA trusted_schema=OFF')
        deadline = time.monotonic() + 60
        conn.set_progress_handler(lambda: int(time.monotonic() > deadline), 10000)
        if verify and conn.execute('PRAGMA quick_check').fetchall() != [('ok',)]:
            raise ValueError('SQLite integrity check failed')
        required = {'meter_id', 'payload_json', 'received_at_utc'}
        if not required <= {col[1] for col in conn.execute('PRAGMA table_info(readings)')}:
            raise ValueError('Unsupported collector schema')
        for number, (raw_id, external_id) in enumerate(devices.items(), 1):
            deadline = time.monotonic() + 60
            values = set()
            newest = None
            newest_second = None
            # Fixed schema/query; IDs and dates are bound values, never SQL text.
            cursor = conn.execute("SELECT payload_json,received_at_utc FROM readings WHERE meter_id=? AND CASE WHEN json_valid(payload_json) THEN json_extract(payload_json,'$.target_date') ELSE NULL END=? ORDER BY received_at_utc DESC", (raw_id, cutoff))
            for payload, received in cursor:
                if newest_second is not None and isinstance(received, str) and received[:19] < newest_second:
                    break  # UTC ISO timestamps sort by whole second; inspect all fractional ties.
                if not isinstance(payload, str) or len(payload.encode('utf-8')) > 65536:
                    raise ValueError('Oversized collector record')
                item = decode(payload)
                if not isinstance(item, dict) or item.get('id') != raw_id or item.get('target_date') != cutoff or item.get('media') != 'heat':
                    raise ValueError('Collector identity/date/medium mismatch at mapping row %d' % number)
                if item.get('status') != 'OK':
                    skipped += 1
                    continue
                if not isinstance(received, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z', received):
                    raise ValueError('Invalid reception timestamp')
                observed = dt.datetime.fromisoformat(received.replace('Z', '+00:00'))
                if observed > dt.datetime.now(dt.timezone.utc):
                    raise ValueError('Future source observation')
                value = Decimal(value_string(item.get('target_kwh')))
                if newest is None or observed > newest:
                    newest = observed
                    newest_second = received[:19]
                    values = {value}
                elif observed == newest:
                    values.add(value)
            if len(values) > 1:
                raise ValueError('Conflicting latest cutoff values at mapping row %d' % number)
            if not values:
                raise ValueError('No valid stored cutoff register at mapping row %d' % number)
            rows.append({'device_id': external_id, 'measured_on': cutoff, 'observed_at': newest.isoformat().replace('+00:00', 'Z'), 'value': value_string(values.pop()), 'unit': 'kWh'})
    batches = []
    for start in range(0, len(rows), 50):
        portion = rows[start:start + 50]
        identity = [{key: value for key, value in row.items() if key != 'value'} for row in portion]
        digest = hashlib.sha256(json.dumps(identity, sort_keys=True, separators=(',', ':')).encode()).hexdigest()[:20]
        batches.append({'source': config['source'], 'batch_id': 'cutoff-' + cutoff + '-' + digest + '-p' + str(start // 50 + 1), 'dry_run': True, 'cutoff_date': cutoff, 'readings': portion})
    return batches, skipped


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--database', type=Path, required=True)
    parser.add_argument('--mapping', type=Path, required=True)
    parser.add_argument('--cutoff', required=True)
    parser.add_argument('--output', type=Path, required=True, help='New private directory; must not exist')
    args = parser.parse_args()
    try:
        if args.mapping.stat().st_size > 200000:
            raise ValueError('Oversized source configuration')
        batches, skipped = plan(args.database, decode(args.mapping.read_text()), args.cutoff)
        args.output.mkdir(mode=0o700, parents=False, exist_ok=False)
        for index, batch in enumerate(batches, 1):
            path = args.output / ('preflight-%03d.json' % index)
            # Create with private permissions before writing any meter data.
            fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            with os.fdopen(fd, 'w') as stream:
                json.dump(batch, stream, ensure_ascii=True, separators=(',', ':'))
                stream.write('\n')
        print('%d unsent dry-run batch(es), %d mapped devices; %d non-OK records excluded.' % (len(batches), sum(len(b['readings']) for b in batches), skipped))
    except (OSError, ValueError, sqlite3.Error, RecursionError):
        # Never print SQLite payloads, device identifiers, paths or query errors.
        parser.exit(1, 'Preflight preparation failed. Check source integrity, mapping, cutoff registers and supported precision. No data was sent.\n')


if __name__ == '__main__':
    main()

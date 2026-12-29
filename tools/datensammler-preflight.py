#!/usr/bin/env python3
"""Read a completed collector SQLite backup; emit private, unsent dry-run JSON.

This adapter supports explicitly mapped heat, water and electricity cutoff registers. It never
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
PROFILES = {
    'heat-target': ('heat', 'target_kwh', 'kWh'),
    'water-target': ('water', 'target_m3', 'm3'),
    'electricity-target': ('electricity', 'target_kwh', 'kWh'),
    'faw-history': ('water', None, 'm3'),
}
ADAPTER_VERSION = 2


def device_mapping(devices):
    """Fixed register profiles, never arbitrary expressions or inferred media."""
    if not isinstance(devices, dict) or not 1 <= len(devices) <= 1000:
        raise ValueError('An explicit device mapping is required')
    result = {}
    for raw_id, value in devices.items():
        if isinstance(value, str):  # Existing heat-only operator configurations.
            value = {'device_id': value, 'profile': 'heat-target'}
        if (not isinstance(raw_id, str) or not IDENTIFIER.fullmatch(raw_id)
                or not isinstance(value, dict) or set(value) != {'device_id', 'profile'}
                or not isinstance(value['device_id'], str) or not IDENTIFIER.fullmatch(value['device_id'])
                or not isinstance(value['profile'], str) or value['profile'] not in PROFILES):
            raise ValueError('Invalid device mapping/profile')
        result[raw_id] = value
    if len({v['device_id'] for v in result.values()}) != len(result):
        raise ValueError('Duplicate device mapping')
    return result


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


def observation(value):
    if not isinstance(value, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z', value):
        raise ValueError('Invalid source timestamp')
    parsed = dt.datetime.fromisoformat(value.replace('Z', '+00:00'))
    if parsed > dt.datetime.now(dt.timezone.utc):
        raise ValueError('Future source observation')
    return parsed


def date_value(value):
    if not isinstance(value, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2}', value):
        raise ValueError('Invalid stored date')
    return dt.date.fromisoformat(value)


def faw_registers(conn, raw_id, cutoff=None):
    """Reproduce the collector's explicit baseline rules from base tables.

    Dated optical registers take priority. No imported SQL view is executed,
    no clock/reception date is substituted for a measurement date, no live
    totals are used, and values predating the confirmed reference stay absent.
    """
    for table in ('water_faw_baseline', 'water_history_ir'):
        if conn.execute('SELECT type FROM sqlite_master WHERE name=?', (table,)).fetchall() != [('table',)]:
            raise ValueError('FAW base tables required')
    baseline = conn.execute('SELECT reference_date,offset_litres,corrected_from FROM water_faw_baseline WHERE meter_id=?', (raw_id,)).fetchall()
    if not baseline and not conn.execute('SELECT 1 FROM readings WHERE meter_id=? LIMIT 1', (raw_id,)).fetchone() and not conn.execute('SELECT 1 FROM water_history_ir WHERE meter_id=? LIMIT 1', (raw_id,)).fetchone():
        return [], 0  # Confirmed mapping waiting for its first source data, never guessed zero.
    if len(baseline) != 1:
        raise ValueError('Explicit FAW baseline required')
    reference, offset, corrected_from = baseline[0]
    reference, corrected_from = date_value(reference), date_value(corrected_from)
    if type(offset) is not int or not 0 <= offset <= 9999999999999 or corrected_from <= reference:
        raise ValueError('Invalid FAW baseline')
    rows = []
    skipped = 0
    today = berlin_today()

    def add(day, value, received, optical):
        if day < reference or (cutoff is not None and day.isoformat() != cutoff):
            return
        if optical and day >= corrected_from:
            return  # Matches water_history_ir_corrected: unconfirmed period is NULL.
        value = Decimal(value_string(value))
        if day < corrected_from:
            value += Decimal(offset) / 1000
        value = Decimal(value_string(value))
        observed = observation(received)
        if day > observed.date() or day > today:
            raise ValueError('FAW register date exceeds observation')
        rows.append((day.isoformat(), value, observed, int(optical)))

    cursor = conn.execute("SELECT reading_date,original_litres,imported_at_utc,source_sha256 FROM water_history_ir WHERE meter_id=? AND field_type IN ('monat','stichtag')", (raw_id,))
    for number, (day, litres, received, checksum) in enumerate(cursor, 1):
        if number > 10000 or type(litres) is not int or litres < 0 or not isinstance(checksum, str) or not re.fullmatch(r'[a-f0-9]{64}', checksum):
            raise ValueError('Invalid optical register')
        add(date_value(day), Decimal(litres) / 1000, received, True)
    cursor = conn.execute('SELECT payload_json,received_at_utc FROM readings WHERE meter_id=? ORDER BY received_at_utc DESC LIMIT 10000', (raw_id,))
    for number, (payload, received) in enumerate(cursor, 1):
        if not isinstance(payload, str) or len(payload.encode()) > 65536:
            raise ValueError('FAW history exceeds bounded scan')
        item = decode(payload)
        if not isinstance(item, dict) or item.get('id') != raw_id or item.get('media') != 'water' or item.get('meter') != 'engelmann_faw':
            raise ValueError('FAW identity/medium mismatch')
        if item.get('status') != 'OK':
            skipped += 1
            continue
        if item.get('consumption_at_reporting_date_m3') is not None:
            add(date_value(item.get('reporting_date')), item['consumption_at_reporting_date_m3'], received, False)
        clock = item.get('meter_datetime')
        if not isinstance(clock, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?', clock):
            raise ValueError('FAW meter clock required for relative month registers')
        clock = dt.datetime.fromisoformat(clock)
        if clock.date() > observation(received).date() + dt.timedelta(days=1):
            raise ValueError('Future FAW meter clock')
        for month in range(1, 16):
            value = item.get('consumption_%d_months_ago_m3' % month)
            if value is not None:
                index = clock.year * 12 + clock.month - 1 - (month - 1)
                day = dt.date(index // 12, index % 12 + 1, 1) - dt.timedelta(days=1)
                add(day, value, received, False)
    return rows, skipped


def latest_faw(rows):
    if not rows:
        return None
    priority = max(row[3] for row in rows)
    newest = max(row[2] for row in rows if row[3] == priority)
    values = {row[1] for row in rows if row[3] == priority and row[2] == newest}
    if len(values) != 1:
        raise ValueError('Conflicting latest FAW registers')
    return values.pop(), newest


def plan(database, config, cutoff, verify=True, missing_devices=None):
    if not isinstance(config, dict) or set(config) != {'source', 'devices'} or not isinstance(config['source'], str) or not IDENTIFIER.fullmatch(config['source']):
        raise ValueError('Invalid source configuration')
    devices = device_mapping(config['devices'])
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
        for number, (raw_id, mapping) in enumerate(devices.items(), 1):
            medium, register, unit = PROFILES[mapping['profile']]
            deadline = time.monotonic() + 60
            if mapping['profile'] == 'faw-history':
                candidates, excluded = faw_registers(conn, raw_id, cutoff)
                skipped += excluded
                latest = latest_faw(candidates)
                if latest is None:
                    if missing_devices is not None:
                        missing_devices.append(mapping['device_id'])
                        continue
                    raise ValueError('No confirmed FAW cutoff register')
                value, newest = latest
                rows.append({'device_id': mapping['device_id'], 'measured_on': cutoff, 'observed_at': newest.isoformat().replace('+00:00', 'Z'), 'value': value_string(value), 'unit': unit})
                continue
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
                if not isinstance(item, dict) or item.get('id') != raw_id or item.get('target_date') != cutoff or item.get('media') != medium:
                    raise ValueError('Collector identity/date/medium mismatch at mapping row %d' % number)
                if item.get('status') != 'OK':
                    skipped += 1
                    continue
                if not isinstance(received, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z', received):
                    raise ValueError('Invalid reception timestamp')
                observed = dt.datetime.fromisoformat(received.replace('Z', '+00:00'))
                if observed > dt.datetime.now(dt.timezone.utc):
                    raise ValueError('Future source observation')
                value = Decimal(value_string(item.get(register)))
                if newest is None or observed > newest:
                    newest = observed
                    newest_second = received[:19]
                    values = {value}
                elif observed == newest:
                    values.add(value)
            if len(values) > 1:
                raise ValueError('Conflicting latest cutoff values at mapping row %d' % number)
            if not values:
                if missing_devices is not None:
                    missing_devices.append(mapping['device_id'])
                    continue
                raise ValueError('No valid stored cutoff register at mapping row %d' % number)
            rows.append({'device_id': mapping['device_id'], 'measured_on': cutoff, 'observed_at': newest.isoformat().replace('+00:00', 'Z'), 'value': value_string(values.pop()), 'unit': unit})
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

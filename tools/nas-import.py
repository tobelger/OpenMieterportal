#!/usr/bin/env python3
"""Send explicitly mapped monthly cutoff registers from completed backups to Mietnivo.

Operator tool, never installed into WordPress. Config and credential files must be
private. HTTPS certificate verification is mandatory; redirects are forbidden.
"""
import argparse
import base64
import calendar
import datetime as dt
import fcntl
import importlib.util
import json
import os
from pathlib import Path
import signal
import ssl
import stat
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

spec = importlib.util.spec_from_file_location('mnvtp_collector', Path(__file__).with_name('datensammler-preflight.py'))
collector = importlib.util.module_from_spec(spec)
spec.loader.exec_module(collector)
snapshot_spec = importlib.util.spec_from_file_location('mnvtp_snapshot', Path(__file__).with_name('snapshot-db.py'))
snapshot = importlib.util.module_from_spec(snapshot_spec)
snapshot_spec.loader.exec_module(snapshot)


class JobDeadline(BaseException):
    pass


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise ValueError('Redirect refused')


def private_json(path):
    path = Path(path)
    if path.is_symlink() or stat.S_IMODE(path.stat().st_mode) & 0o077 or path.stat().st_size > 200000:
        raise ValueError('Private configuration required')
    return collector.decode(path.read_text())


def endpoint_url(url):
    parsed = urllib.parse.urlsplit(url)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or parsed.port not in (None, 443) or not parsed.path.endswith('/wp-json/mietnivo/v1/readings/import'):
        raise ValueError('Invalid HTTPS import endpoint')
    return parsed


def api_request(url, credentials, payload):
    endpoint_url(url.replace('/readings/validate', '/readings/import'))
    if set(credentials) != {'username', 'password'} or not all(isinstance(v, str) and v and len(v) <= 1024 for v in credentials.values()):
        raise ValueError('Invalid machine credential')
    token = base64.b64encode((credentials['username'] + ':' + credentials['password']).encode()).decode('ascii')
    content = json.dumps(payload, separators=(',', ':')).encode()
    if len(content) > 65536:
        raise ValueError('Oversized batch')
    context = ssl.create_default_context()
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=context))
    req = urllib.request.Request(url, data=content, method='POST', headers={'Content-Type': 'application/json', 'Authorization': 'Basic ' + token, 'User-Agent': 'Mietnivo-NAS/0.13.1'})
    for attempt in range(3):
        try:
            with opener.open(req, timeout=30) as reply:
                if reply.status != 200 or urllib.parse.urlsplit(reply.url).netloc != urllib.parse.urlsplit(url).netloc:
                    raise ValueError('Unexpected API response')
                raw = reply.read(65537)
                if len(raw) > 65536:
                    raise ValueError('Oversized API response')
                data = json.loads(raw)
                if not isinstance(data, dict) or data.get('valid') is not True or not isinstance(data.get('results'), list) or len(data['results']) != len(payload['readings']):
                    raise ValueError('API validation failed')
                return data
        except urllib.error.HTTPError as error:
            if error.code not in (429, 500, 502, 503, 504) or attempt == 2:
                raise ValueError('API rejected batch') from None
        except (urllib.error.URLError, TimeoutError, OSError):
            if attempt == 2:
                raise ValueError('API unavailable') from None
        time.sleep(35 if attempt == 0 else 65)
    raise ValueError('API unavailable')


def cutoff_dates(database, earliest, months, device_ids):
    start = dt.date.fromisoformat(earliest)
    today = collector.berlin_today()
    if start > today or not isinstance(months, list) or not months or any(type(m) is not int or not 1 <= m <= 12 for m in months):
        raise ValueError('Invalid cutoff schedule')
    import sqlite3
    with sqlite3.connect(Path(database).resolve().as_uri() + '?mode=ro&immutable=1', uri=True) as conn:
        conn.execute('PRAGMA query_only=ON')
        conn.execute('PRAGMA trusted_schema=OFF')
        deadline = time.monotonic() + 60
        conn.set_progress_handler(lambda: int(time.monotonic() > deadline), 10000)
        mappings = collector.device_mapping(device_ids)
        rows = []
        for raw_id, mapping in mappings.items():
            if mapping['profile'] == 'faw-history':
                registers, _ = collector.faw_registers(conn, raw_id)
                rows.extend((day, 1) for day in {row[0] for row in registers})
                continue
            medium = collector.PROFILES[mapping['profile']][0]
            rows.extend(conn.execute("SELECT CASE WHEN json_valid(payload_json) THEN json_extract(payload_json,'$.target_date') END, COUNT(*) FROM readings WHERE meter_id=? AND CASE WHEN json_valid(payload_json) THEN json_extract(payload_json,'$.status')='OK' AND json_extract(payload_json,'$.media')=? ELSE 0 END GROUP BY 1", (raw_id, medium)).fetchall())
        available = set()
        invalid = 0
        for text, count in rows:
            if not isinstance(text, str) or not __import__('re').fullmatch(r'\d{4}-\d{2}-\d{2}', text):
                invalid += count
                continue
            try:
                day = dt.date.fromisoformat(text)
            except ValueError:
                invalid += count
                continue
            if day.day == calendar.monthrange(day.year, day.month)[1] and day.month in months and start <= day < today:
                available.add(day.isoformat())
    # Keep recurring work bounded without making the job expire after three years.
    month_index = today.year * 12 + today.month - 1 - 36
    window_start = dt.date(month_index // 12, month_index % 12 + 1, 1)
    start = max(start, window_start)
    available = {value for value in available if dt.date.fromisoformat(value) >= start}
    expected = set()
    year, month = start.year, start.month
    while (year, month) <= (today.year, today.month):
        day = dt.date(year, month, calendar.monthrange(year, month)[1])
        if start <= day < today and month in months:
            expected.add(day.isoformat())
        month += 1
        if month == 13:
            year += 1
            month = 1
    return sorted(available), sorted(expected - available), invalid


def run(config):
    required = {'source', 'devices', 'endpoint', 'credential_file', 'backup_dir', 'state_dir', 'earliest_cutoff', 'cutoff_months'}
    if not isinstance(config, dict) or set(config) != required:
        raise ValueError('Invalid job configuration')
    endpoint_url(config['endpoint'])
    mappings = collector.device_mapping(config['devices'])
    credentials = private_json(config['credential_file'])
    state = Path(config['state_dir'])
    if state.is_symlink() or not state.is_dir() or stat.S_IMODE(state.stat().st_mode) & 0o077:
        raise ValueError('Private job state directory required')
    lock_fd = os.open(state / 'run.lock', os.O_WRONLY | os.O_CREAT | getattr(os, 'O_NOFOLLOW', 0), 0o600)
    with os.fdopen(lock_fd, 'w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        repository = Path(config['backup_dir']) / '.delta'
        manifests = [p for p in (repository / 'snapshots').glob('????-??-??.json') if p.is_file()]
        if not manifests:
            raise ValueError('No committed delta snapshot; no silent legacy fallback')
        archive = max(manifests, key=lambda p: p.name)
        if archive.is_symlink() or archive.stat().st_size > 16 * 1024**2 or dt.date.fromisoformat(archive.stem) > collector.berlin_today():
            raise ValueError('Invalid snapshot manifest')
        age = time.time() - archive.stat().st_mtime
        if age > 10 * 86400:
            raise ValueError('Weekly snapshot stale or still being published')
        snapshot_hash = __import__('hashlib').sha256(archive.read_bytes()).hexdigest()
        # A new mapping/profile must be processed even if the backup is unchanged.
        configuration_hash = __import__('hashlib').sha256(json.dumps({
            'adapter': collector.ADAPTER_VERSION, 'source': config['source'],
            'devices': mappings, 'endpoint': config['endpoint'],
            'earliest_cutoff': config['earliest_cutoff'], 'cutoff_months': config['cutoff_months'],
        }, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
        receipt = state / 'last-run.json'
        if receipt.is_file() and not receipt.is_symlink():
            previous = private_json(receipt)
            if previous.get('snapshot_hash') == snapshot_hash and previous.get('configuration_hash') == configuration_hash and not previous.get('failed_cutoffs'):
                print('Mietnivo: no new completed weekly snapshot; nothing sent.')
                return 0
        summary = {'finished_at': None, 'dry_run': False, 'inserted': 0, 'updated': 0, 'unchanged': 0, 'replayed_batches': 0, 'failed_cutoffs': [], 'unavailable_cutoffs': [], 'unavailable_device_cutoffs': [], 'excluded_non_ok_records': 0, 'snapshot_hash': snapshot_hash, 'configuration_hash': configuration_hash, 'snapshot_day': archive.stem, 'invalid_source_date_records': 0}
        with tempfile.TemporaryDirectory(prefix='mnvtp-', dir=state) as work:
            database = Path(work) / 'readings.sqlite3'
            if snapshot.restore_database(repository, archive, database) != snapshot_hash:
                raise ValueError('Snapshot changed before restoration')
            dates, missing, invalid = cutoff_dates(database, config['earliest_cutoff'], config['cutoff_months'], config['devices'])
            summary['invalid_source_date_records'] = invalid
            summary['unavailable_cutoffs'] = missing
            if not dates:
                raise ValueError('No available cutoff')
            verify = True
            for cutoff in dates:
                try:
                    missing_devices = []
                    batches, skipped = collector.plan(database, {k: config[k] for k in ('source', 'devices')}, cutoff, verify=verify, missing_devices=missing_devices)
                    summary['unavailable_device_cutoffs'].extend({'cutoff': cutoff, 'device_id': key} for key in missing_devices)
                    verify = False
                    summary['excluded_non_ok_records'] += skipped
                    for batch in batches:
                        api_request(config['endpoint'][:-len('/import')] + '/validate', credentials, batch)
                        time.sleep(2.2)
                        batch['dry_run'] = False
                        result = api_request(config['endpoint'], credentials, batch)
                        if result.get('dry_run') is not False or type(result.get('stored')) is not int or result['stored'] < 0:
                            raise ValueError('Invalid import receipt')
                        if result.get('replayed') is True:
                            summary['replayed_batches'] += 1
                        else:
                            counts = result.get('counts')
                            if not isinstance(counts, dict) or set(counts) != {'inserted', 'updated', 'unchanged'} or any(type(v) is not int or not 0 <= v <= 50 for v in counts.values()):
                                raise ValueError('Invalid import counts')
                            for key in counts:
                                summary[key] += counts[key]
                        time.sleep(2.2)
                except Exception:
                    summary['failed_cutoffs'].append(cutoff)
        summary['finished_at'] = dt.datetime.now(dt.timezone.utc).isoformat()
        fd, tmp = tempfile.mkstemp(prefix='.status-', dir=state)
        with os.fdopen(fd, 'w') as stream:
            json.dump(summary, stream, sort_keys=True)
        os.replace(tmp, state / 'last-run.json')
        print('Mietnivo: %d inserted, %d historized updates, %d unchanged; %d replayed batches; %d failed and %d unavailable cutoffs.' % (summary['inserted'], summary['updated'], summary['unchanged'], summary['replayed_batches'], len(summary['failed_cutoffs']), len(summary['unavailable_cutoffs'])))
        return 1 if summary['failed_cutoffs'] else 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, required=True)
    args = parser.parse_args()
    signal.signal(signal.SIGALRM, lambda *_: (_ for _ in ()).throw(JobDeadline()))
    signal.alarm(1800)
    try:
        return run(private_json(args.config))
    except (Exception, JobDeadline):
        print('Mietnivo job failed: check private configuration, completed backup, device mapping or API status. No credentials or measurement values logged.')
        return 1


if __name__ == '__main__':
    raise SystemExit(main())

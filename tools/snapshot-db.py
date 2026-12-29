#!/usr/bin/env python3
"""Read-only reconstruction of one SQLite file from the v1 chunk repository.

Each committed daily manifest describes a complete snapshot; no SQL deltas are
applied and no raw logs are restored. Source files are never modified.
"""
import datetime as dt
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import zlib


def restore_database(repository, manifest_path, target):
    root = Path(repository).resolve(strict=True)
    manifest_path = Path(manifest_path)
    if manifest_path.is_symlink() or manifest_path.parent.resolve() != root / 'snapshots' or manifest_path.stat().st_size > 16 * 1024**2:
        raise ValueError('Invalid snapshot manifest')
    name = manifest_path.name
    if not re.fullmatch(r'\d{4}-\d{2}-\d{2}\.json', name):
        raise ValueError('Invalid snapshot name')
    day = dt.date.fromisoformat(name[:-5]).isoformat()
    raw = manifest_path.read_bytes()
    def strict_object(pairs):
        value = {}
        for key, item in pairs:
            if key in value:
                raise ValueError('Duplicate manifest field')
            value[key] = item
        return value
    manifest = json.loads(raw, object_pairs_hook=strict_object)
    if not isinstance(manifest, dict) or set(manifest) != {'version', 'day', 'files'} or type(manifest['version']) is not int or manifest['version'] != 1 or manifest['day'] != day:
        raise ValueError('Unsupported snapshot version/date')
    files = manifest['files']
    if not isinstance(files, dict) or not 1 <= len(files) <= 100 or 'readings.sqlite3' not in files:
        raise ValueError('Database missing in manifest')
    if any(n != 'readings.sqlite3' and not re.fullmatch(r'rawlogs/wmbusmeters\.log(?:\.\d+)?', n) for n in files):
        raise ValueError('Unexpected manifest paths')
    entries = files['readings.sqlite3']
    if not isinstance(entries, list) or not 1 <= len(entries) <= 65536:
        raise ValueError('Invalid chunk count')
    total = 0
    for entry in entries:
        if not isinstance(entry, list) or len(entry) != 2 or not isinstance(entry[0], str) or not re.fullmatch(r'[0-9a-f]{64}', entry[0]) or type(entry[1]) is not int or not 1 <= entry[1] <= 32768:
            raise ValueError('Invalid database chunk entry')
        total += entry[1]
    if total > 2 * 1024**3:
        raise ValueError('Oversized reconstructed database')
    fd = os.open(target, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    try:
        with os.fdopen(fd, 'wb') as output:
            for checksum, size in entries:
                directory = root / 'chunks' / checksum[:2]
                chunk = directory / (checksum[2:] + '.z')
                if (root / 'chunks').is_symlink() or directory.is_symlink() or chunk.is_symlink():
                    raise ValueError('Symlink in chunk repository')
                chunk_fd = os.open(chunk, os.O_RDONLY | getattr(os, 'O_NOFOLLOW', 0))
                with os.fdopen(chunk_fd, 'rb') as stream:
                    info = os.fstat(stream.fileno())
                    if not stat.S_ISREG(info.st_mode) or info.st_size > 32768 + 4096:
                        raise ValueError('Invalid compressed chunk')
                    packed = stream.read(32768 + 4097)
                decoder = zlib.decompressobj()
                block = decoder.decompress(packed, size + 1)
                if len(block) != size or not decoder.eof or decoder.unused_data or decoder.unconsumed_tail or hashlib.sha256(block).hexdigest() != checksum:
                    raise ValueError('Chunk checksum or length mismatch')
                output.write(block)
            output.flush()
            os.fsync(output.fileno())
        if Path(target).stat().st_size != total or manifest_path.read_bytes() != raw:
            raise ValueError('Snapshot changed during reconstruction')
        with Path(target).open('rb') as stream:
            if stream.read(16) != b'SQLite format 3\x00':
                raise ValueError('Reconstructed file is not SQLite')
    except BaseException:
        Path(target).unlink(missing_ok=True)
        raise
    return hashlib.sha256(raw).hexdigest()

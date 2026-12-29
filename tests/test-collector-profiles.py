#!/usr/bin/env python3
"""Synthetic multi-medium and corrected optical/radio register regressions."""
import datetime as dt
import importlib.util
import json
from decimal import Decimal
from pathlib import Path
import sqlite3
import tempfile

spec = importlib.util.spec_from_file_location('adapter', Path(__file__).resolve().parents[1] / 'tools/datensammler-preflight.py')
m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
m.berlin_today = lambda: dt.date(2026, 12, 29)
checks = 0

def check(value):
    global checks
    assert value
    checks += 1

def reject(fn):
    try: fn()
    except (ValueError, sqlite3.Error): check(True); return
    raise AssertionError('Invalid record accepted')

with tempfile.TemporaryDirectory() as work:
    db = Path(work) / 'source.sqlite'
    c = sqlite3.connect(db)
    c.executescript('''CREATE TABLE readings(meter_id TEXT,payload_json TEXT,received_at_utc TEXT);
    CREATE TABLE water_faw_baseline(meter_id TEXT,reference_date TEXT,offset_litres INTEGER,corrected_from TEXT);
    CREATE TABLE water_history_ir(meter_id TEXT,field_type TEXT,reading_date TEXT,original_litres INTEGER,imported_at_utc TEXT,source_sha256 TEXT);''')
    c.execute('INSERT INTO water_faw_baseline VALUES(?,?,?,?)', ('water-raw', '2025-12-31', 10282, '2026-12-28'))
    radio = {'id': 'water-raw', 'media': 'water', 'meter': 'engelmann_faw', 'status': 'OK', 'meter_datetime': '2026-12-29 10:00', 'reporting_date': '2025-12-31', 'consumption_at_reporting_date_m3': 0, 'consumption_1_months_ago_m3': 35.128, 'consumption_12_months_ago_m3': 0, 'consumption_13_months_ago_m3': 0, 'total_m3': 999}
    def fill(items):
        c.execute('DELETE FROM readings')
        for item in items:
            c.execute('INSERT INTO readings VALUES(?,?,?)', (item['id'], json.dumps(item), '2026-12-29T10:00:00Z'))
        c.commit()
    config = {'source': 'fixture', 'devices': {'water-raw': {'device_id': 'water-1', 'profile': 'faw-history'}}}
    def value(day):
        return m.plan(db, config, day)[0][0]['readings'][0]['value']
    fill([radio])
    check(value('2026-11-30') == '45.410')
    check(Decimal(value('2025-12-31')) == Decimal('10.282'))
    reject(lambda: value('2025-11-30'))  # Before confirmed mechanical reference.
    reject(lambda: value('2026-12-28'))  # Current total must never stand in for cutoff.
    # Optical dated register wins over a later radio packet and retains its real observation.
    c.execute('INSERT INTO water_history_ir VALUES(?,?,?,?,?,?)', ('water-raw','monat','2026-11-30',35000,'2026-12-28T18:00:00Z','a'*64));c.commit()
    check(value('2026-11-30') == '45.282')
    check(m.plan(db, config, '2026-11-30')[0][0]['readings'][0]['observed_at'] == '2026-12-28T18:00:00Z')
    c.execute('INSERT INTO water_history_ir VALUES(?,?,?,?,?,?)', ('water-raw','monat','2026-11-30',35001,'2026-12-28T18:00:00Z','b'*64));c.commit()
    reject(lambda:value('2026-11-30'))
    c.execute('DELETE FROM water_history_ir');c.commit()
    fill([dict(radio,status='LEAKAGE')]);reject(lambda:value('2026-11-30'))
    fill([dict(radio,media='heat')]);reject(lambda:value('2026-11-30'))
    fill([dict(radio,meter_datetime='2026-12-32 10:00')]);reject(lambda:value('2026-11-30'))
    fill([dict(radio,consumption_1_months_ago_m3=0.0001)]);reject(lambda:value('2026-11-30'))
    fill([dict(radio,consumption_1_months_ago_m3='<script>')]);reject(lambda:value('2026-11-30'))
    fill([dict(radio,consumption_1_months_ago_m3=1),dict(radio,consumption_1_months_ago_m3=2)]);reject(lambda:value('2026-11-30'))
    fill([radio]);c.execute('DELETE FROM water_faw_baseline');c.commit();reject(lambda:value('2026-11-30'))
    check(m.faw_registers(c,'pending-water') == ([],0))
    c.execute('INSERT INTO water_history_ir VALUES(?,?,?,?,?,?)', ('pending-water','monat','2026-11-30',0,'2026-12-28T18:00:00Z','a'*64));c.commit()
    reject(lambda:m.faw_registers(c,'pending-water'))
    # Explicit generic target-register profiles, missing-device isolation and strict default.
    water={'id':'w','media':'water','status':'OK','target_date':'2026-11-30','target_m3':12.345,'target_kwh':9999}
    electric={'id':'e','media':'electricity','status':'OK','target_date':'2026-11-30','target_kwh':456.125,'target_m3':9999}
    fill([water,electric])
    mixed={'source':'fixture','devices':{'w':{'device_id':'water-1','profile':'water-target'},'e':{'device_id':'electric-1','profile':'electricity-target'},'missing': 'heat-missing'}}
    reject(lambda:m.plan(db,mixed,'2026-11-30'))
    missing=[];batches,_=m.plan(db,mixed,'2026-11-30',missing_devices=missing)
    check(missing==['heat-missing'])
    check([(r['value'],r['unit']) for r in batches[0]['readings']]==[('12.345','m3'),('456.125','kWh')])
    for mapping in [{'x':{'device_id':'x','profile':'../sql'}},{'x':{'device_id':'x','profile':'water-target','query':'sql'}},{'x':{'device_id':'same','profile':'water-target'},'y':'same'}]:
        reject(lambda:m.device_mapping(mapping))
    c.close()
print('%d collector profile/correction checks passed' % checks)

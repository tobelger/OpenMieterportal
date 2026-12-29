#!/usr/bin/env python3
import hashlib
import importlib.util
import json
from pathlib import Path
import sqlite3
import tempfile
from decimal import Decimal

spec=importlib.util.spec_from_file_location('adapter',Path(__file__).resolve().parents[1]/'tools/datensammler-preflight.py')
mod=importlib.util.module_from_spec(spec);spec.loader.exec_module(mod)
checks=0

def check(ok):
 global checks
 assert ok
 checks+=1

def rejected(fn):
 try:fn()
 except (ValueError,sqlite3.Error):check(True);return
 raise AssertionError('Invalid source accepted')

saved_tzset=mod.time.tzset
try:
 delattr(mod.time,'tzset')
 check(isinstance(mod.berlin_today(),__import__('datetime').date))
finally:
 mod.time.tzset=saved_tzset

with tempfile.TemporaryDirectory() as folder:
 db=Path(folder)/'fixture.sqlite3'
 def fill(items):
  with sqlite3.connect(db) as c:
   c.execute('CREATE TABLE IF NOT EXISTS readings(meter_id TEXT,payload_json TEXT,received_at_utc TEXT)')
   c.execute('DELETE FROM readings')
   for item in items:c.execute('INSERT INTO readings VALUES(?,?,?)',('meter-1',json.dumps(item),'2026-01-02T10:00:00Z'))
 item={'id':'meter-1','media':'heat','status':'OK','target_date':'2025-12-31','target_kwh':1234.125,'total_kwh':9999,'timestamp':'2026-01-02T10:00:00Z'}
 config={'source':'nas-fixture','devices':{'meter-1':'heat-1'}}
 fill([item,item]);before=hashlib.sha256(db.read_bytes()).digest()
 batches,skipped=mod.plan(db,config,'2025-12-31');row=batches[0]['readings'][0]
 check(row=={'device_id':'heat-1','measured_on':'2025-12-31','observed_at':'2026-01-02T10:00:00Z','value':'1234.125','unit':'kWh'})
 check(batches[0]['dry_run'] is True and skipped==0)
 check(hashlib.sha256(db.read_bytes()).digest()==before)
 for bad in [-1,0.0001,10000000000,True,None,'<script>']:
  fill([dict(item,target_kwh=bad)]);rejected(lambda:mod.plan(db,config,'2025-12-31'))
 fill([item,dict(item,target_kwh=1235)]);rejected(lambda:mod.plan(db,config,'2025-12-31'))
 fill([dict(item,status='UNKNOWN_80')]);rejected(lambda:mod.plan(db,config,'2025-12-31'))
 fill([dict(item,media='water')]);rejected(lambda:mod.plan(db,config,'2025-12-31'))
 fill([dict(item,id='foreign')]);rejected(lambda:mod.plan(db,config,'2025-12-31'))
 fill([item]);rejected(lambda:mod.plan(db,config,'2025-12-30'))
 rejected(lambda:mod.plan(db,config,'2999-12-31'))
 rejected(lambda:mod.plan(db,{'source':'nas','devices':{'../../secret':'x'}},'2025-12-31'))
 rejected(lambda:mod.plan(db,{'source':'nas','devices':{'meter-1':'x','meter-2':'x'}},'2025-12-31'))
 rejected(lambda:mod.decode('{"id":1,"id":2}'))
 rejected(lambda:mod.decode('{"target_kwh":NaN}'))
 check(mod.value_string(mod.decode('{"n":1234.125}')['n'])=='1234.125')
 fill([item,dict(item,status='UNKNOWN_80',target_kwh=10)])
 check(mod.plan(db,config,'2025-12-31')[1]==1)
 fill([item,dict(item,target_kwh=1235)])
 with sqlite3.connect(db) as c:c.execute("UPDATE readings SET received_at_utc='2026-01-03T10:00:00Z' WHERE rowid=2")
 check(mod.plan(db,config,'2025-12-31')[0][0]['readings'][0]['value']=='1235')
 with sqlite3.connect(db) as c:c.execute("UPDATE readings SET received_at_utc=CASE rowid WHEN 1 THEN '2026-01-03T10:00:00Z' ELSE '2026-01-03T10:00:00.000001Z' END")
 check(mod.plan(db,config,'2025-12-31')[0][0]['readings'][0]['value']=='1235')
 Path(str(db)+'-wal').touch();rejected(lambda:mod.plan(db,config,'2025-12-31'))
print('%d collector adapter checks passed' % checks)

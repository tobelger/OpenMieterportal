#!/usr/bin/env python3
import hashlib,importlib.util,json,os,sqlite3,tempfile,time,zlib
from pathlib import Path
root=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('nas',root/'tools/nas-import.py');nas=importlib.util.module_from_spec(spec);spec.loader.exec_module(nas)
nas.collector.berlin_today=lambda: __import__('datetime').date(2026,12,29)
checks=0

def check(value):
 global checks
 assert value
 checks+=1

def rejected(fn):
 try:fn()
 except (ValueError,OSError,zlib.error):check(True);return
 raise AssertionError('Invalid snapshot accepted')

with tempfile.TemporaryDirectory() as work:
 base=Path(work);repo=base/'.delta';(repo/'snapshots').mkdir(parents=True);(repo/'chunks').mkdir();state=base/'state';state.mkdir(mode=0o700)
 db=base/'source.sqlite3'
 with sqlite3.connect(db) as c:
  c.execute('CREATE TABLE readings(meter_id TEXT,payload_json TEXT,received_at_utc TEXT)')
  item={'id':'a','media':'heat','status':'OK','target_date':'2025-12-31','target_kwh':123.456}
  c.execute('INSERT INTO readings VALUES(?,?,?)',('a',json.dumps(item),'2026-01-02T10:00:00Z'))
  c.execute('INSERT INTO readings VALUES(?,?,?)',('a',json.dumps(dict(item,target_date=None)),'2026-01-02T10:00:00Z'))
  c.execute('INSERT INTO readings VALUES(?,?,?)',('a',json.dumps(dict(item,target_date='invalid',status='UNKNOWN_80')),'2026-01-02T10:00:00Z'))
 data=db.read_bytes();entries=[]
 for start in range(0,len(data),32768):
  block=data[start:start+32768];digest=hashlib.sha256(block).hexdigest();directory=repo/'chunks'/digest[:2];directory.mkdir(exist_ok=True);(directory/(digest[2:]+'.z')).write_bytes(zlib.compress(block));entries.append([digest,len(block)])
 manifest={'version':1,'day':'2026-12-29','files':{'readings.sqlite3':entries,'rawlogs/wmbusmeters.log':[]}}
 path=repo/'snapshots'/'2026-12-29.json';path.write_text(json.dumps(manifest));os.utime(path,(time.time()-300,time.time()-300))
 target=base/'restored.sqlite3';key=nas.snapshot.restore_database(repo,path,target);check(target.read_bytes()==data);check(key==hashlib.sha256(path.read_bytes()).hexdigest());check(not (base/'rawlogs').exists());check(target.stat().st_mode&0o077==0)
 first=repo/'chunks'/entries[0][0][:2]/(entries[0][0][2:]+'.z');packed=first.read_bytes()
 first.unlink();rejected(lambda:nas.snapshot.restore_database(repo,path,base/'missing.sqlite3'))
 first.write_bytes(zlib.compress(b'wrong'));rejected(lambda:nas.snapshot.restore_database(repo,path,base/'wrong.sqlite3'))
 first.unlink();first.symlink_to(db);rejected(lambda:nas.snapshot.restore_database(repo,path,base/'linked.sqlite3'));first.unlink();first.write_bytes(packed)
 for bad in [dict(manifest,version=2),dict(manifest,day='2026-12-28'),dict(manifest,files={'../outside':entries,'readings.sqlite3':entries})]:
  path.write_text(json.dumps(bad));rejected(lambda:nas.snapshot.restore_database(repo,path,base/'invalid.sqlite3'))
 path.write_text(json.dumps(manifest));os.utime(path,(time.time()-300,time.time()-300))
 for url in ['http://example.test/wp-json/mietnivo/v1/readings/import','https://user:pass@example.test/wp-json/mietnivo/v1/readings/import','https://example.test/wp-json/mietnivo/v1/readings/import?key=secret','https://example.test:444/wp-json/mietnivo/v1/readings/import']:
  rejected(lambda:nas.endpoint_url(url))
 creds=base/'credentials.json';creds.write_text(json.dumps({'username':'fixture','password':'fixture'}));creds.chmod(0o600)
 config={'source':'nas-fixture','devices':{'a':'heat-1'},'endpoint':'https://example.test/wp-json/mietnivo/v1/readings/import','credential_file':str(creds),'backup_dir':str(base),'state_dir':str(state),'earliest_cutoff':'2025-12-31','cutoff_months':list(range(1,13))}
 calls=[]
 def fake(url,credentials,payload):
  calls.append((url,payload['dry_run']))
  return {'valid':True,'dry_run':payload['dry_run'],'stored':0 if payload['dry_run'] else 1,'results':[{'index':0,'status':'ready' if payload['dry_run'] else 'inserted'}],'counts':{'inserted':1,'updated':0,'unchanged':0},'replayed':False}
 nas.api_request=fake;old_sleep=nas.time.sleep;nas.time.sleep=lambda _:None
 try:
  check(nas.run(config)==0);check(len(calls)==2 and calls[0][1] is True and calls[1][1] is False)
  check(nas.run(config)==0 and len(calls)==2)
  config['devices']['missing']={'device_id':'water-missing','profile':'water-target'}
  check(nas.run(config)==0 and len(calls)==4)
  check(json.loads((state/'last-run.json').read_text())['unavailable_device_cutoffs']==[{'cutoff':'2025-12-31','device_id':'water-missing'}])
  check(nas.run(config)==0 and len(calls)==4)
  check(not any(p.name.startswith('mnvtp-') for p in state.iterdir()))
  receipt=json.loads((state/'last-run.json').read_text());check(receipt['inserted']==1 and receipt['snapshot_day']=='2026-12-29');check(receipt['invalid_source_date_records']==1);check((state/'last-run.json').stat().st_mode&0o077==0)
 finally:nas.time.sleep=old_sleep
print('%d NAS snapshot/job checks passed' % checks)

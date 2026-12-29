# Meter data API — 0.13.1

Mietnivo Tenant Portal provides a read-only preflight and an explicitly enabled, transactional import with encrypted correction history. Installing the plugin alone does not grant a device access or create a schedule.

## Operator setup

1. Test an upgrade on a separate installation and verify a restorable backup. Configure the independent encryption key described in SECURITY.md. Imports require readable keys and InnoDB tables; there is no plaintext or non-transactional fallback.
2. Create a dedicated WordPress user with exactly the **Zählerdatenquelle** role and no additional capabilities. Never reuse a tenant or administrator account. Create a native WordPress application password in that account's profile.
3. Keep the one-time password only in a private credential file on the sending device (0600, parent directory 0700), never in URLs, script arguments, WordPress options or logs. WordPress stores its native credential hash. Existing administrator 2FA stays enabled.
4. Open **Mieterportal → Zählerdaten-API**. Bind a source ID to that exact user/application-password UUID. Explicitly allow building IDs and mappings `external-device-key=portal-meter-id`. The mapped physical device must belong to the correct apartment and measuring point. No fuzzy serial matching or automatic device creation occurs through the API.
5. Enable the source for preflights. Enable **Importe und historisierte Aktualisierungen** separately only after reviewing the mapping and dry-run results.
6. Revoke the native application password or disable the source to stop new requests. Removing import permission still permits preflights. The technical user cannot use browser/XML-RPC login or other REST routes.

## Endpoints

- `POST https://YOUR-SITE/wp-json/mietnivo/v1/readings/validate`: requires `dry_run: true`; no business measurements, history or import logs are stored.
- `POST https://YOUR-SITE/wp-json/mietnivo/v1/readings/import`: `dry_run: true` also previews; `dry_run: false` writes only when separately enabled.

HTTPS Basic authentication uses the technical login and native application password. Normal account passwords, browser cookies and administrator credentials are insufficient. Content-Type must be `application/json`, optionally `charset=utf-8`. Compressed bodies and query data/credentials are rejected; native `?rest_route=` routing is supported.

```json
{
  "source": "synology-collector",
  "batch_id": "cutoff-2025-12-31-revision-1",
  "dry_run": true,
  "cutoff_date": "2025-12-31",
  "readings": [
    {
      "device_id": "heat-12345678",
      "measured_on": "2025-12-31",
      "observed_at": "2026-01-02T10:15:00Z",
      "value": "123.450",
      "unit": "kWh"
    }
  ]
}
```

Source, batch and device identifiers: 1–80 ASCII letters/digits, `.`, `_`, `:`, `-`; first character alphanumeric. Values are decimal **strings**, with a dot, no thousands separators/exponents/sign, maximum ten integer and three fractional digits. Units: `m3`, `kWh`, `units`. Unknown fields, HTML, filenames, URLs, uploaded databases, tenant IDs and SQL expressions are rejected.

Provide exactly one of `measured_on` or `measured_at`. `measured_on` is a strict date equal to `cutoff_date`, suitable for a stored date-only cutoff register; no clock time is invented. `measured_at` is the actual RFC3339 measurement timestamp with seconds, explicit Z/offset and optional microseconds. Its Europe/Berlin date must equal the cutoff. Neither cutoff nor timestamps may be in the future. Device installation/removal dates and the physical device's unit are checked.

`observed_at` records when the source observed that stored register, separately from its measurement date. It is required for writes, optional for preflights, must have an explicit offset and may include up to six fractional digits. Reception time must never replace a different stored measurement/cutoff date. A later source observation can correct a value; an older observation cannot undo a newer imported revision. Contradictory values at an identical observation timestamp are refused. No interpolation or nearest-value selection occurs.

Limits: 64 KiB body, 1–50 readings, 30 calls/user/minute and 60/IP/minute. Split larger datasets into bounded batches and retry temporary errors with backoff. Hosting must additionally limit request size, execution time and authentication abuse before PHP. Do not trust unverified proxy IP headers.

## Preview and result statuses

A preflight returns `dry_run: true`, `stored: 0`, `valid`, and fixed per-row `index`/`status` values:

- `ready`: authorized device/day without an existing reading.
- `already_present`: one existing reading has the same value.
- `would_update`: one existing reading has a different value; a real import would archive and replace it.
- `conflict`: multiple existing readings for the same device/day require manager review.
- `device_not_authorized`: unknown, unmapped, missing measuring point/apartment or outside allowed buildings; intentionally indistinguishable.
- `device_not_valid_on_date`, `measurement_date_mismatch`, `invalid_observed_at`, `unit_mismatch`, `duplicate_device_in_batch`, `invalid_reading`: rejected row.

A successful write returns `dry_run: false`, `stored` (new + changed rows), `valid: true`, `replayed: false`, counts `inserted`/`updated`/`unchanged`, and fixed result statuses. No submitted value, existing value, tenant name/address or raw error is returned.

HTTP 400 rejects syntax/envelope, 403 denies permission/source/method, 409 rejects stale/conflicting observation or reused batch ID/changed assignment, 413 rejects size, 415 rejects type/encoding, 422 rejects an invalid complete batch, 429 limits request rate, 503 fails closed on storage/key failures. HTTP 200 on preflight is not a completed import. Responses use no-store/private, nosniff and a restrictive CSP.

## Transactions, corrections and history

Each packet is all-or-nothing. The ledger, reading changes, encrypted historical snapshots and provenance commit together. Point-row locks serialize competing imports, manual entries and device exchanges; validation is repeated after locking. No partial correction survives a failed packet.

A new source/batch ID is bound to the canonical request HMAC (a separately scoped HKDF-derived key from the independent key ring). Exact replay performs no writes (`replayed: true`, `stored: 0`, `already_processed` rows). Reusing the ID with changed contents returns 409. Corrections need a new batch ID. A committed older packet replay never restores an old value.

For one reading at the same physical device/day, a changed value retains the reading ID and archives the prior complete record plus the replacement value. Snapshots are context-bound encrypted through the independent key ring. Current values retain the existing encrypted reading storage. Unchanged values create no history revision. Existing photo evidence remains referenced in history and is not shown as evidence of the replacement value.

New records are assigned only to the unique tenancy covering that apartment/date; vacancy or unknown tenancy stays management-only with household ID 0. Ambiguous periods or a conflicting existing ownership assignment stop the packet for review. Imports do not create tenant accounts, send tenant notifications or overwrite multiple ambiguous readings.

Managers can inspect **Importprotokoll** and **Historisierte Zählerstände** on the API administration page, ten entries per page. History contains before/after values and timestamps; provenance retains batch/source, actor, application UUID, device hash, measurement precision and source observation time. No public history endpoint exists. A server/database administrator can still alter storage; this is not independently immutable archival storage.

“No storage” for dry runs excludes native application-password last-use metadata, atomic rate counters and rate-limit security events. Import metadata (IDs, links, timestamps and keyed request fingerprints) remains queryable; values and historical snapshots are encrypted. WordPress/SupportCandy and external backups retain the limitations documented in SECURITY.md.

## Synology adapter and weekly chunk backups

The operator tools in `tools/` are **not included in the WordPress ZIP**. They require Python 3.8+ on Linux, system Europe/Berlin timezone data, SQLite JSON support and verified TLS 1.2+. No paid service or extra generator is required.

`datensammler-preflight.py` reads `readings(meter_id, received_at_utc, payload_json, ...)`. Each device uses an explicit fixed profile: `heat-target` (`media: heat`, `target_kwh`), `water-target` (`media: water`, `target_m3`), or `electricity-target` (`media: electricity`, `target_kwh`), all with `target_date`. Legacy string mappings remain heat-only. `faw-history` supports the collector's Engelmann FAW optical/radio monthly registers and its explicitly configured mechanical-counter baseline. Matching payload/device identity, native `status: OK` and supported precision are required. The latest valid source observation for a register is selected; contradictory values at that exact observation time stop preparation. Non-OK records are counted and excluded. Current totals, heat-meter volume and radio logs are never substituted. Exact JSON decimals are preserved without binary floating-point conversion or rounding.

`snapshot-db.py` reads the finalized v1 chunk protocol: `.delta/snapshots/YYYY-MM-DD.json` lists a complete snapshot, and `.delta/chunks/` holds shared zlib-compressed SHA-256-addressed blocks. This is reconstruction by manifest, not sequential SQL replay. Only `readings.sqlite3` is reconstructed. Every required block is bounded, decompressed and verified against its length/hash. Missing/corrupt chunks, unexpected paths, symlinks, changed manifests and unsupported versions stop the run. Raw logs and source repository files are never modified or restored by this job. SQLite then opens read-only/immutable with trusted schema disabled, extension loading disabled/unavailable, a query deadline and an integrity check.

`nas-import.py` checks for new **completed weekly snapshots**. It reconstructs a temporary private database, obtains the configured monthly cutoff registers, preflights and imports them over HTTPS, and removes the working copy. A processed manifest is skipped on subsequent checks only if the mapping/schedule and adapter revision are also unchanged; failed packets can retry safely. This does not change the collector's weekly backup schedule or upload additional source data. Monthly cutoff values reach the portal after the first successful weekly snapshot containing them, rather than necessarily on the first of the month. Missing history is reported per device/date, not invented. A missing register for one device does not block available registers for other devices; malformed/conflicting data still stops the affected cutoff packet. No new meter is discovered or assigned automatically.

Persistent scripts/configuration/credentials/state must live inside a Synology shared folder with restricted access (directories 0700, files 0600), not system/temp folders that DSM may clear. Prefer a dedicated least-privileged job account. Use DSM Task Scheduler to check regularly after backup attempts; a frequent local manifest check causes no extra collector transfer. Stop and report snapshots older than ten days. Store credentials separately from public configuration or logs. Disable the API source and the DSM task to stop automation.

Example private job configuration (paths and mappings must be reviewed):

```json
{
  "source": "synology-collector",
  "devices": {"COLLECTOR-ID-1": "heat-1"},
  "endpoint": "https://YOUR-SITE/wp-json/mietnivo/v1/readings/import",
  "credential_file": "/volume1/homes/OPERATOR/mietnivo-import/credentials.json",
  "backup_dir": "/volume1/MessdatenBackup",
  "state_dir": "/volume1/homes/OPERATOR/mietnivo-import/state",
  "earliest_cutoff": "2025-12-31",
  "cutoff_months": [1,2,3,4,5,6,7,8,9,10,11,12]
}
```

The credential file contains only `username` and `password`. Run `python3 -B nas-import.py --config /private/config.json`. It refuses redirects, disables certificate bypass, uses bounded retries and logs only counts/dates/status. `state/last-run.json` records snapshot identity and missing/failed cutoffs without meter values. Backfill is bounded to 36 months. The site does not fetch files from user-supplied URLs or accept SQLite uploads.

### Corrected Engelmann FAW history

Example explicit device mapping (collector radio ID and physical portal device ID can differ):

```json
{"COLLECTOR-RADIO-ID":{"device_id":"portal-water-1","profile":"faw-history"}}
```

The operator adapter reads **base tables only**, never imported SQL views: `water_faw_baseline` must define exactly one reviewed `reference_date`, integer `offset_litres`, and `corrected_from` for each mapped radio ID. Values before the reference date remain absent. Radio month dates derive from `meter_datetime` and the explicit `consumption_N_months_ago_m3` field (1–15); annual dates derive from `reporting_date`. Before `corrected_from`, the mechanical offset is added using exact decimal arithmetic. Later radio registers are already corrected and receive no second offset. Heat-meter volume registers are never treated as drinking water.

Dated `water_history_ir` optical month/year registers take priority over radio records, matching `water_history_ir_corrected`: optical values are accepted only from the reference date up to, but excluding, `corrected_from`. The latest observation within the chosen source class wins; contradictory values at the same instant are refused. No nearest/live-value fallback or interpolation occurs. Original source timestamps are retained as `observed_at`, so the API's stale-update protection remains active. Optical metadata and baseline changes require a new completed backup before import.

Reads are bounded to 10,000 latest radio packets and 10,000 optical registers per device, a 60-second SQLite query deadline, and a 36-month rolling backfill. Missing packets/baselines are never replaced with guessed zeroes. A confirmed mapping with no radio or optical data yet is reported as unavailable. Once any source record exists, a missing baseline or unsupported schema is a configuration error and blocks that cutoff until reviewed. `state/last-run.json` reports `unavailable_device_cutoffs` separately from failed cutoffs, without measurement values. Additional physical meters still need confirmed radio IDs and actual stored data in the collector; adding portal metadata alone cannot create monthly readings.

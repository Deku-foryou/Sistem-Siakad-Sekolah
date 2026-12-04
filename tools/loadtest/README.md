# SIAKAD Load Test (PREPARED / NOT TESTED)

Status: **PREPARED**. Do not run against production. Run only on isolated staging with approved test accounts and representative data.

## Tool
- Recommended: [k6](https://k6.io/) (OSS). Install on staging/test runner only with approval.

## Safety rules
- No hardcoded credentials/tokens/secrets.
- Use environment variables: `BASE_URL`, `SISWA_USER`, `SISWA_PASS`, `GURU_USER`, `GURU_PASS`, `WALI_USER`, `WALI_PASS`.
- Read-only scenarios only by default. Mutation scenarios must be separate, explicitly enabled, and use disposable test data.
- Confirm staging is isolated and DB is not production.
- Do not read or expose `.env`.

## Files
- `k6/smoke_read.js` - read-only smoke/load template (auth + dashboard/jadwal/absensi/nilai/rapor/notifikasi/keuangan).

## Example (staging only)
```bash
k6 run -e BASE_URL=https://staging.example.test/api/v1 \
  -e SISWA_USER=... -e SISWA_PASS=... \
  tools/loadtest/k6/smoke_read.js
```

## Scenarios / thresholds
The script includes staged scenarios for 50/100/250/500 VUs (run separately or adjust). Thresholds are engineering targets, not guarantees:
- `http_req_failed < 1%`
- `p(95) < 700ms` for dashboard, `< 300ms` for simple read endpoints (adjust per endpoint tag)

## NOT TESTED
No load test has been executed in this repo session. Results must be captured from actual staging runs.
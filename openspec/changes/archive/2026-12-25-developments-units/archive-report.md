# Archive Report: developments-units

Archived on 2026-12-25 from `develop` `2b684e7` (GitHub Actions green).

| Item | Result |
|---|---|
| Tasks | 121 of 121 complete |
| Verification | PASS WITH WARNINGS (`verify-report.md`); first run in `verify-report-2026-12-24.md` |
| Delivery | Stacked pull requests to `develop`, the last ones #25 and #26 |

## Specs created in `openspec/specs/`

No main spec existed, so each one is a copy of the spec of the change: `development-management`, `development-scope`, `occupancies`, `people`, `units`.

## Open after the archive

- Independent security review of PRs 4a to 5c, before promoting to `qa`.
- Browser check of the screens; no E2E tool exists yet.
- Resident access (D7), including the screen for one's own personal data (design A9).
- Warning W5: no TDD evidence table in apply-progress; the evidence is in `docs/test-results.md`.

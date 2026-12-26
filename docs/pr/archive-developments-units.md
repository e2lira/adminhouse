## Summary

Archives the `developments-units` change: it is merged and verified (PASS WITH WARNINGS). Task DU-ARCHIVE. Documentation only.

## What is included

| Area | Commits | Summary |
|---|---|---|
| Main specs | single commit | Five specs created in `openspec/specs/`, identical to those of the change |
| Archive | single commit | Change folder moved to `openspec/changes/archive/2026-12-25-developments-units/`, with an archive report |
| Verify report | single commit | Split into the current report and the first run (2026-12-24); no finding was removed |

## How to review

1. `archive-report.md` in the archive folder.
2. Most files are renames or copies and only need a skim.

## Verification

- `vendor/bin/phpunit`: not run on this branch (no code or test change); GitHub Actions passed on `develop` 2b684e7
- `vendor/bin/phpcs`: not applicable
- Migrations: none
- Security review: not applicable (documentation only)
- Manual checks: the main specs were compared with the archived ones; no unchecked task remains
- Not verified: any browser flow of the module

## Database and row-level security

No database change.

## Deployment and setup notes

None.

## Known limits and follow-ups

- Before promoting to `qa`: independent security review of PRs 4a to 5c and a browser check.
- Resident access (D7), including the screen for one's own personal data.

## Checklist

- [x] Tests: no code or test change
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged
- [x] GitHub Actions: not triggered, the workflow runs only for changes under `app/`

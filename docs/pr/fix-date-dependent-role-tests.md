## Summary

Three `RoleAssignmentManagerTest` cases fail since mid December 2026 on every branch, including `develop`. They freeze the business day at 2026-11-17, but the acting administrator was seeded with a start date of the real day minus 30, which now falls after the frozen day. The administrator now starts on a fixed date (TEST-DATE-001).

## What is included

| Area | Commits | Summary |
|---|---|---|
| Tests and docs | 1 | Fixed start date in `setUp()`, project records |

## How to review

1. `app/tests/TestCase/Authorization/RoleAssignmentManagerTest.php`, `setUp()`.
2. The four project records under `docs/`.

## Verification

- `vendor/bin/phpunit` (run alone, real PostgreSQL): `OK (1946 tests, 11676 assertions)`
- `vendor/bin/phpcs`: clean on the touched file
- Migrations: none
- Security review: not required, test-only change
- Manual checks: none
- Not verified: GitHub Actions before the push; the suite under other simulated dates

## Database and row-level security

No database change.

## Deployment and setup notes

None.

## Known limits and follow-ups

Merge before the 5c-i and 5c-ii pull requests, which would otherwise fail on the same three tests.

## Checklist

- [x] Tests written first and passing
- [x] Coding standard clean
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged, or the change is explained above
- [ ] GitHub Actions green

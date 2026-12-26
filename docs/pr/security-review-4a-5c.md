## Summary

Fixes four of the five low findings of the security review of developments-units PRs 4a to 5c (2026-12-26, two independent reviewers; no critical, high or medium) and documents the fifth as an accepted risk. Task SEC-DU-1; ADR-0005.

## What is included

| Area | Commits | Summary |
|---|---|---|
| Occupancy end date | `fix(occupancies)` | A value that is not `YYYY-MM-DD` is refused before parsing (a NUL byte gave a 500) |
| Text input | `fix(model)` | `noControl` moved from `PeopleTable` to a shared trait; applied to unit number, section name and development text, with Spanish messages |
| Database | `fix(db)`, `test(db)` | Payer times in UTC; definer grants narrowed (migration `20261226000001`) |
| Documentation | `docs(adr)`, `docs` | Two residual risks in ADR-0005, corrected trait docblock, project docs |

## How to review

1. The "Accepted residual risks" section of `docs/adr/ADR-0005-multi-development-rbac-design.md`.
2. `app/config/Migrations/20261226000001_HardenPayerTimesAndDefinerGrants.php`: the function bodies are those of `20261125000001`; only the two clock expressions differ.
3. `app/src/Model/Table/RefusesControlCharactersTrait.php` and its four users.
4. Tests.

## Verification

- `vendor/bin/phpunit` (run alone, real PostgreSQL): `OK (2279 tests, 13822 assertions)`
- `vendor/bin/phpcs`: clean on touched files
- Migrations: applied, rolled back and re-applied on the test database (test and hand mutations)
- Security review: this PR is the outcome of the review; the fixes themselves have not had a second review
- Manual checks: none
- Not verified: GitHub Actions, any browser flow, PostgreSQL versions other than the local one, the development database migration

## Database and row-level security

No new table and no policy change. Migration `20261226000001`:

- `unit_payer_changes_log` and `unit_set_payer` are replaced in place (same signature, owner `kualitet_definer`, pinned `search_path`, grants, error codes and messages; triggers kept). The times are `timezone('UTC', ...)`.
- `kualitet_definer` loses every privilege on `sections`, `units` and `occupancies`, then gets `SELECT (id, development_id, payer)` and `UPDATE (payer, modified)` on `units`, which is all that `unit_set_payer` uses.
- `down()` restores the previous functions and grants.

- [ ] New tables use `App\Database\RowLevelSecurity` helpers (ENABLE + FORCE RLS, one policy per command): no new table
- [x] Policy tests added under `app/tests/TestCase/Database/Rls` (times under extreme time zones, exact definer privileges)
- [x] New `SECURITY DEFINER` functions owned by `kualitet_definer`, `search_path` pinned, no `PUBLIC` execute: no new function, the replaced ones keep these

## Deployment and setup notes

Run `bin/cake migrations migrate -c migrations`. No provisioning step and no new environment variable.

## Known limits and follow-ups

- Accepted: the archive check is not serialized with archiving for staff (ADR-0005).
- Payer history rows written under a non-UTC session before this migration are not rewritten (the application sets UTC on its connections).
- Other definer functions (authentication, `person_create`) still store `now()` in `timestamp` columns, so they follow the session time zone; not part of this finding.
- `RowLevelSecurity::managedDomainTable` still grants the definer role every command, so that old migrations replay unchanged; a new table must narrow it (noted in its docblock).
- A new definer function that uses `sections`, `units` or `occupancies` must be granted what it needs.
- The development form renders every text column as a textarea; only the address accepts line breaks. Its other validation messages are still in English.
- Size: about 450 changed lines in `app/`, more than half of them tests.
- Stacked on `docs/archive-developments-units`.

## Checklist

- [x] Tests written first and passing
- [x] Coding standard clean
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged
- [ ] GitHub Actions green (not pushed)

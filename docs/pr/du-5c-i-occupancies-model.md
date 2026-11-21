# feat(occupancies): model, current-occupants finder, payer finder and policies for occupancies

Base branch: `develop`. Stacked on PR 5b (`feat/du-5b-payer-history`, tip `7af715d`, itself on 5a, 4b-ii, 4b-i; everything through 4a-ii is in `develop`): this branch is cut from that tip, so retarget to `develop` once the earlier PRs of the chain merge. Branch: `feat/du-5c-i-occupancies-model`. First half of PR 5c (fallback split of the task: 5c-i model, finders and policies; 5c-ii controllers, screens and the close of the change).

## Summary

The application layer for occupancies and the payer, without a screen yet (tasks 14.1 to 14.5). `OccupanciesTable` is scoped by development, refuses bulk statements, deletes and any change of an existing occupancy other than its end date, answers "current occupants" with `daterange(starts_on, ends_on, '[)') @> day` (the day comes from `BusinessClock`), and shows the database refusals as field errors that reveal nothing: every 23503 is one error whether the person is missing or belongs to another development (AD9), 23P01 (overlap, second primary) is a field error. `UnitsTable::findWithoutPayer()` lists the active units with no current primary occupancy of their payer role, and only for the developments where the actor reads occupancies (never a false flag). `UnitsTable::setPayer()` is the only way the application changes a payer: it goes through `unit_set_payer`, after checking the scope and that the development is not archived (the function does not narrow the super-administrator). `UnitPayerChangesTable` is the read-only history. The policies read on BOTH `units.view` and `people.view` and write on `occupancies.manage` in a development that takes writes (design A7, which reconciles the spec with A5).

## What is included

| Area | Commits | Summary |
|---|---|---|
| Occupancies model | `feat(model): add the occupancies table with current-occupants finder and database refusals as field errors` | `OccupanciesTable`, `Occupancy`, `ConstraintViolation` learns 23P01, `ScopedOperationTrait` gets a `violationField()` hook and an exclusion message; `OccupanciesTableTest` (31 tests). |
| Payer | `feat(model): add units without a payer finder, setPayer through the definer function and the read-only payer history` | `UnitsTable::findWithoutPayer()` and `setPayer()`, `Unit::responsibleAmong()`, `UnitPayerChangesTable`; `UnitPayerTableTest` (20 tests). |
| Policies | `feat(policies): add occupancy policies and the payer change check, reading on both views and writing on occupancies.manage` | `OccupanciesAccess`, `OccupancyPolicy`, `OccupanciesTablePolicy`, `UnitPolicy::canChangePayer`; `developmentOf()` moved up to `DomainAccess`; `OccupanciesPoliciesTest` (38 tests, probe roles for the two views). |
| Docs | `docs: record developments-units PR 5c-i` | openspec tasks 14.1 to 14.5 and the split, design amendment A7, change-log, tasks, progress, test-results, this description. |

## How to review

1. `app/src/Model/Table/OccupanciesTable.php`: `findCurrent()`, then `save()` and `violationField()`.
2. `app/src/Model/Table/UnitsTable.php`: `findWithoutPayer()` and `setPayer()`.
3. `app/src/Policy/OccupanciesAccess.php` (the two-view read scope, write implies read), then the two policies and `UnitPolicy::canChangePayer()`.
4. The design amendment A7 in `openspec/changes/developments-units/design.md`.

## Verification

- `vendor/bin/phpunit` (run alone, real PostgreSQL): `OK (2036 tests, 11897 assertions)` (1946 and 11676 on the 5b tip). The new test classes were seen failing first (classes missing); the exclusion-constraint test failed before `ConstraintViolation` read 23P01.
- `vendor/bin/phpcs`: clean on the touched files.
- Hand mutations, each seen red and restored: current-occupants period written `[]` (boundary tests); `setPayer` without the archived check; `findWithoutPayer` without the empty-scope guard (the no-false-flag test); the end-only guard of `save()` removed; read scope without the `units.view` intersection; write without the read.
- Migrations: none.
- Not verified: GitHub Actions (not pushed); any browser flow (no screen yet, that is PR 5c-ii); the resident sub-scope (deferred, D7).

## Database and row-level security

No database change. The tables, constraints, policies and functions come from PRs 5a and 5b; this PR only uses them (the tests run as real roles, so the database answers too).

## Deployment and setup notes

None.

## Known limits and follow-ups

- Design A7 (new): occupancy reads need both `units.view` and `people.view`; the "no payer" flag is only shown where occupancies are readable. This is the reconciliation of task 14.4 ("reads need `units.view`, occupant names under `people.view`") with A5 (the database reads occupancies on `people.view` only, user-confirmed).
- `ScopedOperationTrait` gained a protected `violationField()` hook (default: the old behavior) and the message for an exclusion; no other table is affected.
- 23001 (restrict) is not mapped: nothing deletes people, units or occupancies through the application, so no write here can raise it.
- Size: about 670 non-test lines with docblocks (`OccupanciesTable` 190, `UnitsTable` +120, `OccupanciesAccess`, `OccupancyPolicy` and `OccupanciesTablePolicy` 240, `UnitPayerChangesTable` 62, `Occupancy` 38, small changes elsewhere); over the 400-line budget, which is why the task was split. About 1,100 test lines.

## Review round 1

No criticals and no warnings from the risk review. Fixes, test first, each proven by a hand mutation (see `docs/test-results.md`):

- Policy probes: `units.manage` and `people.manage` with both views do not open occupancy writes or the payer (`canAdd`, `canEnd`, `canChangePayer` asserted).
- `setPayer` as a legitimate writer (data_entry): a missing unit and a unit of another development are the same refusal; the accountant case stays separate.
- The payer history is filtered by unit (second unit with its own change).
- A user with `people.view` only in a third development gets none of its occupancies from `scopeIndex`.
- The 23514 refusals are told apart by what the database raised: the period check (constraint name) stays `_period`, the trigger that lets the end be set once is `_ended`, anything else is rethrown (the earlier code reported every check violation as one rule).
- Smaller: `ends_on` read back as NULL after a refused edit, a glob for `HalfOpenPeriod*.php` under `app/src`, an over-claiming test comment reworded.

Suite after the round: `OK (2041 tests, 11928 assertions)`.

## Checklist

- [x] Tests written first and passing
- [x] Coding standard clean
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged
- [ ] GitHub Actions green (not pushed)

# feat(occupancies): payer change, no-payer flag and the screens to create and end occupancies

Base branch: `develop`. Stacked on PR 5c-i (`feat/du-5c-i-occupancies-model`, itself on 5b, 5a, 4b-ii and 4b-i; everything through 4a-ii is in `develop`): this branch is cut from the 5c-i tip, so retarget to `develop` once the earlier PRs of the chain merge. Branch: `feat/du-5c-ii-occupancies-ui`. Second half of PR 5c, and the last slice of the change `developments-units`.

## Summary

The screens that finish the change (tasks 14.6 to 14.8). The unit page now shows the payer role, the responsible person (the current primary occupancy of that role), the occupants with their names, the payer change history and, to those who may write, a form to change the payer, a link to add an occupant and one form per open occupancy to end it. The unit list gets a "Pagador" column that flags units with no payer ("Sin pagador"). `OccupanciesController` creates and ends occupancies; `UnitsController::payer` changes the payer through `unit_set_payer`. There is no list, edit or delete route for occupancies, and creating or ending one never creates a user, a person or a role assignment (D7).

**Decision for the user (design A7, which reconciles task 14.4 with the confirmed A5):** the application asks for BOTH `units.view` and `people.view` to read occupancies, occupant names, the responsible person and the "no payer" flag. The database already reads occupancies on `people.view` only (A5), so a user with `units.view` alone would see no occupancy and every unit would look payer-less; instead they see no flag at all. No seeded role is like that today (none holds `units.view` without `people.view`), so this is fail-safe behavior proven with probe roles. The payer history follows `units.view` alone (A6).

## What is included

| Area | Commits | Summary |
|---|---|---|
| Screens | `feat(occupancies): add the payer change, the no-payer flag, occupants on the unit page and create and end occupancy screens` | `OccupanciesController` (add, end), `UnitsController::payer`, list flag, unit page, `Occupancies/form` template, routes, `ResolvesDevelopmentTrait::occupancyScope()`; `OccupanciesControllerTest`, `UnitPayerControllerTest`, default-deny walks for every new route. |
| Fix | `fix(occupancies): keep the all-developments scope out of the policy layer and name the already-ended error` | Found by the first full-suite run and by reading the race path of "end" (see below). |
| Docs | `docs: record developments-units PR 5c-ii and close the change` | openspec tasks 14.6 to 14.8 and the close of the change, `docs/release-checklist.md` evidence section, runbook `docs/runbooks/occupancies.md`, change-log, tasks, progress, test-results, this description. |

## How to review

1. `app/src/Controller/UnitsController.php`: `payer()` (the policy runs before the database function), `index()` and `withoutPayer()`, `occupancyData()`.
2. `app/src/Controller/OccupanciesController.php`: `add()`, `end()`, `persist()`.
3. `app/templates/Units/view.php` and `app/templates/Occupancies/form.php`.
4. `app/config/routes.php` (three new routes) and the new walks in `DefaultDenyTest`.
5. `app/tests/TestCase/Controller/UnitPayerControllerTest.php` and `OccupanciesControllerTest.php`.

## Verification

- `vendor/bin/phpunit` (run alone, real PostgreSQL): `OK (2125 tests, 12400 assertions)` (2036 and 11897 on the 5c-i tip). 71 of the 80 new controller tests were seen failing first (no controller, template or route yet). The first complete run after the screens found one real problem (the all-developments scope built in the policy layer, caught by the architecture test); it is fixed in the second commit and the suite above is the run after the fix.
- `vendor/bin/phpcs`: clean on the touched files (two long lines in `config/routes.php` are older than this change).
- Hand mutations, each seen red and restored: `payer` without the entity authorization before `unit_set_payer`; `setPayer` without the archived re-read (5c-i); `add` and `end` without the entity authorization; `end` without the unit of the URL in the lookup; `end` taking every field of the request; the flag computed from the `units.view` scope; the unit page reading occupants with the `units.view` scope.
- Migrations: none.
- Not verified: GitHub Actions (not pushed); any manual browser flow; the resident sub-scope (deferred, D7); PostgreSQL versions other than the local 18.4.

## Database and row-level security

No database change. Row-level security answers in every test (each signs in as a real role), so the checks that belong to layer 1 use users it would let through: administrator of both developments, data_entry of A with accountant of B.

## Deployment and setup notes

None for this PR. For the whole change: re-run `php bin/provision_db_roles.php` before migrating (PR 5a, `btree_gist`), then migrate; see `docs/release-checklist.md` for the evidence the change has and the evidence it lacks.

## Known limits and follow-ups

- Binding note of 5b, done: `UnitsController::payer` authorizes `changePayer` BEFORE `unit_set_payer`, so the super-administrator is refused on an archived development like staff (403), and a refusal that still reaches the database (42501: not allowed, missing or foreign unit) is one neutral message. `UnitsTable::setPayer()` re-checks the archived state under a lock as a second layer.
- Fix found by the first full-suite run: `OccupanciesAccess` built `DevelopmentScope::all()`, which the architecture test allows only in `src/Authorization`.
- Fix found by reading the race path: when somebody else ends an occupancy first, the database answers 23514; it is reported as `_ended` ("La ocupación ya terminó.") and not with the message of the period error. The model side of this fix is in the PR 5c-i round 1; this branch maps the message.
- The save scope never decides alone at controller level (the earlier checks refuse first); a listener test now pins that writes are saved under the manage scope.
- Not covered by this change, by design: the resident sub-scope and login lifecycle (D7), linking an existing person to another development (AD10), the payer snapshot on charges, deleting units, people or occupancies through the application.
- Not verified: GitHub Actions (not pushed); any manual browser flow (only the integration harness; the date input was not tried in real browsers); the independent security review of 4a to 5c is still pending.
- Size: about 650 non-test lines with docblocks and templates (`OccupanciesController` 286, `UnitsController` +162, `Units/view` +93, form 52, routes 22, small changes elsewhere) and about 1,200 test lines; over the 400-line budget, accepted as the second half of the split.

## Review round 1

No criticals and no warnings from the risk review; test gaps from the reliability review, closed in `test(occupancies): close the review gaps of the screens and mark the unit page for stable selectors` (form people narrowed to the URL development, manage save scope, responsible person, history order and unit filter, refusals after the checks, super-administrator create and end, new-row period check). The unit list and unit page gain `data-` attributes for selectors. The record of mutations is in `docs/test-results.md`; the save-scope mutation listed below as a survivor is now killed. S15 (optional) was not done.

Full suite after the round: `Tests: 2145, Assertions: 12497, Errors: 3`. NOT green: 3 errors in `RoleAssignmentManagerTest`, which this change does not touch (on `develop` since e6edee3): a frozen business day (2026-11-17) against an administrator seeded 30 days before the real today. They fail on any run after mid December 2026 and will also fail in GitHub Actions; fix them before merging.

## Checklist

- [ ] Tests written first and passing (3 date-dependent errors outside this change, see Review round 1)
- [x] Coding standard clean
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged
- [ ] GitHub Actions green (not pushed)

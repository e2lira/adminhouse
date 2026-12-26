# feat(developments): add the development detail page and limit bank data to administrators and accountants

Base branch: `develop`. Branch: `feat/du-6-development-detail`. Follow-up slice (PR 6) of the change `developments-units`.

## Summary

Closes verify findings C1 and W4 of `developments-units`. A new page, `GET /developments/{id}`, shows the profile of a development to everyone who can view it, and the bank name and account only to holders of the new permission `developments_bank.view` (administrator and accountant) and to the super-administrator. The list links each name to the page, and the page links to the units and people screens (design A8, confirmed by the user on 2026-12-24; tasks 15.1 to 15.6).

## What is included

| Area | Commits | Summary |
|---|---|---|
| Verification docs (already on the base branch of this work) | `d216b2f`, `90d436d` | Design amendments marked as confirmed and the verification report; not yet in `develop`, so this PR carries them. |
| Decision | `docs: amend developments-units with A8, the development detail page and bank data readers` | Amendment A8, spec scenarios, tasks. |
| Permission | `feat(developments): add the permission that reads development bank data` | Migration `20261224000001`, role matrix and rollback tests. |
| Page and links | `feat(developments): add the development detail page and link units and people` | Route, `view` action, `canView` and `canViewBank`, template, list links, tests. |
| Review round 1 | `fix(developments): read only the name of the development on the role assignment screens`, `test(developments): pin labelled values, assignment periods and followable links of the detail page` | See the section below. |
| Evidence | `docs: record developments-units PR 6`, `docs: record developments-units PR 6 review round 1` | Progress, tasks, change-log, test-results, release checklist, this description. |

## How to review

1. `openspec/changes/developments-units/design.md`, amendment A8.
2. `app/config/Migrations/20261224000001_SeedDevelopmentsBankViewPermission.php`.
3. `app/src/Controller/DevelopmentsController.php` (`view()`, `developmentFields()`) and `app/src/Policy/DevelopmentPolicy.php`.
4. `app/templates/Developments/view.php`.
5. `app/tests/TestCase/Controller/DevelopmentDetailControllerTest.php` and the walks in `DefaultDenyTest`.

## Verification

- `vendor/bin/phpunit` (run alone, real PostgreSQL): `OK (2188 tests, 13362 assertions)`
- `vendor/bin/phpcs`: clean on the touched files (two long lines in `config/routes.php` and one in `Developments/index.php` are older than this change)
- Migrations: rolled back and re-applied on the test database by `PermissionMigrationsRollbackTest`
- Security review: not done for this slice. Hand mutations of the authorization paths are recorded in `docs/test-results.md`; one survivor is equivalent (the entity `view` authorization repeats the scope check).
- Manual checks: none
- Not verified: GitHub Actions (not pushed); any browser flow; the migration on the development database.

## Database and row-level security

One permission (`developments_bank.view`) and two `role_permissions` rows. No table, policy or function change.

- [ ] New tables use `App\Database\RowLevelSecurity` helpers: not applicable, no new table
- [ ] Policy tests added under `app/tests/TestCase/Database/Rls`: not applicable, no policy change
- [ ] New `SECURITY DEFINER` functions: not applicable

## Deployment and setup notes

Run `bin/cake migrations migrate -c migrations`. Until then only the super-administrator sees bank data.

## Known limits and follow-ups

- The bank rule is enforced by the application only: at the database level `bank_name` and `bank_account` stay readable to any runtime session that may read the development row (coarse model, design A8).
- The permission is named `developments_bank.view` because only codes ending in `.view` are read permissions.
- The other verify findings (R1 to R11, W1 to W3, W5) are not addressed here.
- Size: about 220 non-test lines; about 670 test lines.

## Checklist

- [x] Tests written first and passing
- [x] Coding standard clean
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged
- [ ] GitHub Actions green (not pushed)

## Review round 1

Risk review: no criticals or warnings, 3 suggestions. Reliability review: 1 warning, 1 suggestion. The permission name `developments_bank.view` was accepted.

- Warning, closed: no test tied a value to its label. The page is now asserted label by label, with every field filled and with each nullable field empty in turn. Swapping phone and rfc, bank name and account, or section and number label in the template each turns 6 tests red.
- `RoleAssignmentsController` loaded every column of the development, bank ones included. It now selects the id and the name; RED first (3 failures) for `index`, a refused grant and `end`.
- The migration comment now says that `down()` removes the permission and every grant of it, including grants added by hand.
- Detail page: an accountant assignment that starts tomorrow or ended yesterday, next to a current data_entry one, gives no bank block and loads no bank column, with a positive control.
- Links: a read-only administrator and an archived development are added to the follow-every-link test, and the super-administrator to the archived bank-data case.
- `openspec/changes/developments-units/verify-report.md` carries a dated note: C1 and W4 are resolved by this PR.

Full suite after the round (run alone): `OK (2202 tests, 13556 assertions)`. phpcs clean on the touched files. Not verified: GitHub Actions, any browser flow, the migration on the development database.

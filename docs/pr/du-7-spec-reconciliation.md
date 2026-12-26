## Summary

Aligns the five `developments-units` specs with the decisions the user confirmed (design A1 to A9), so the change can be archived. It adds tests for scenarios that had none or were only partly asserted. No behavior change. Task DU-7.

## What is included

| Area | Commits | Summary |
|---|---|---|
| Specs and design | `docs(openspec): align ...`, `docs(openspec): tighten ...` | Verify items R1 to R12; new design amendment A9 |
| Tests | `test(people,units): ...` | Own data without the permission, a person shared with an archived development, the page of an inactive unit, payer history rows |
| Code comment | first commit | `DevelopmentScopeViolation` no longer says that controllers answer 404 |
| Records | `docs: record ...` | Verify report, tasks and docs |

Decisions in A9:

- Only active units carry the "no payer" flag.
- Editing one's own personal data has no screen for users without `people.manage`; it is deferred to the module with resident access.
- A `development_id` sent in a form is ignored; the development comes from the URL.
- Sections have no page of their own; a future one must answer 404 outside the scope.

## How to review

1. `openspec/changes/developments-units/design.md`, amendment A9.
2. The diff of the five specs.
3. The tests.

## Verification

- `PeopleControllerTest` and `UnitPayerControllerTest`: `OK (104 tests, 648 assertions)`
- Filtered evidence run of the re-verification: `OK (180 tests, 1165 assertions)`
- `vendor/bin/phpcs`: clean on touched files
- Migrations: none
- Security review: independent re-verification of the specs against the code, PASS WITH WARNINGS (no TDD evidence table in apply-progress)
- Manual checks: none
- Not verified: the full suite on this branch (GitHub Actions runs it); any browser flow

## Database and row-level security

No database change.

## Deployment and setup notes

None.

## Known limits and follow-ups

- Archive the change after this merge.
- Before promoting to `qa`: independent security review of PRs 4a to 5c and a browser check.

## Checklist

- [x] Tests passing (they describe existing behavior; proven by mutation)
- [x] Coding standard clean
- [x] `docs/change-log.md`, `docs/tasks.md`, `docs/progress.md`, `docs/test-results.md` updated (AGENTS.md)
- [x] No secrets committed (`app/config/app_local.php` stays ignored)
- [x] Legacy application at the repository root unchanged
- [ ] GitHub Actions green

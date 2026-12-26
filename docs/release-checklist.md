# Release Checklist

- [ ] All required tests pass
- [ ] Security baseline complete
- [ ] Rollback steps documented
- [ ] Monitoring configured
- [ ] Docs updated
- [ ] Final approval obtained

## developments-units (PRs 1a to 5c-ii): evidence recorded 2026-11-21

The general checklist above is for a release; this section records what the change has, and what it does not, so nobody ticks a box without evidence.

- [ ] All required tests pass. Evidence: full suite on the 5c-ii tip after the rebase on `develop` (2026-12-24) `OK (2145 tests, 12501 assertions)`, run alone against the real PostgreSQL test database, phpcs clean on touched files, every PR with its own RED-first and hand-mutation record in `docs/test-results.md`. NOT yet evidence: GitHub Actions (nothing is pushed) and PostgreSQL versions other than the local 18.4.
- [ ] Security baseline complete. Evidence: layer 1 (scope behavior, default-deny route walks, architecture audit), layer 2 (row-level security and definer functions, tested per role) and the hand mutations on every authorization path. NOT yet: the independent security review requested for 4a, 4a-ii, 4b, 5a, 5b and 5c (definer functions `person_create`, `person_in_permission_scope`, `unit_set_payer`; the through-mode write guard of `PeopleTable`).
- [x] Rollback steps documented. Evidence: every migration has a symmetric `down()` verified by migrate, rollback, migrate; `docs/runbooks/units-and-payer-history.md` (units become undeletable, lossy payer rollback) and `docs/runbooks/occupancies.md` (correcting a wrong occupancy); PR 5c adds no database change, so reverting it leaves the database layers inert. PR 6 adds migration `20261224000001` (two role rows and one permission); its `down()` is verified by a rollback and re-apply test.
- [ ] Monitoring configured. Not applicable to this change (no new job, queue or external call) and nothing was configured.
- [x] Docs updated. Evidence: spec, design (amendments A1 to A9), tasks, progress, change-log, test-results, one PR description per slice under `docs/pr/`, and the two runbooks.
- [ ] Final approval obtained. Pending: review of the stacked PRs by the maintainer.

Operational notes for the rollout: re-run `php bin/provision_db_roles.php` before migrating (it creates `btree_gist`, PR 5a); migrate in order; a unit can no longer be deleted once it has history (PR 5b); the resident sub-scope is deferred (D7), so residents have no access to units, people or occupancies in this change (AD13).

PR 6 (development detail page, 2026-12-24): full suite `OK (2188 tests, 13362 assertions)`, run alone; authorization mutations recorded in `docs/test-results.md`. Rollout: run `bin/cake migrations migrate -c migrations` to seed `developments_bank.view`; without it only the super-administrator sees bank data. GitHub Actions and a browser check are still pending.

PR 6 review round 1 (2026-12-24): full suite `OK (2202 tests, 13556 assertions)`, run alone. No database or rollout change.

Security review of developments-units 4a to 5c (2026-12-26): done by two independent reviewers, database and application. No critical, high or medium findings; five low, four fixed on `fix/security-review-4a-5c` and one accepted (archive race for staff, ADR-0005). Full suite `OK (2279 tests, 13822 assertions)`, run alone. Rollout: run `bin/cake migrations migrate -c migrations` (migration `20261226000001`). GitHub Actions and a browser check are still pending.

Security fixes review round 1 (2026-12-26): full suite `OK (2291 tests, 13909 assertions)`, run alone. Before the migration, re-enable the `kualitet_owner` login if it is NOLOGIN (`php bin/provision_db_roles.php --owner-login`), and set it back afterwards (`ALTER ROLE kualitet_owner NOLOGIN`).

Security fixes review round 2 (2026-12-26): full suite `OK (2297 tests, 13934 assertions)`, run alone. Release gate before production: AUTH-HARDEN-1 (password attempts have no limit, and three related sign-in weaknesses).

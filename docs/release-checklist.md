# Release Checklist

- [ ] All required tests pass
- [ ] Security baseline complete
- [ ] Rollback steps documented
- [ ] Monitoring configured
- [ ] Docs updated
- [ ] Final approval obtained

## developments-units (PRs 1a to 5c-ii): evidence recorded 2026-11-21

The general checklist above is for a release; this section records what the change has, and what it does not, so nobody ticks a box without evidence.

- [ ] All required tests pass. Evidence: full suite on the 5c-ii tip after review round 1 `Tests: 2145, Assertions: 12497, Errors: 3` (NOT green: 3 errors in `RoleAssignmentManagerTest`, which this change does not touch (on `develop` since e6edee3): a frozen business day (2026-11-17) against an administrator seeded 30 days before the real today. They fail on any run after mid December 2026 and will also fail in GitHub Actions; fix them before merging.) run alone against the real PostgreSQL test database, phpcs clean on touched files, every PR with its own RED-first and hand-mutation record in `docs/test-results.md`. NOT yet evidence: GitHub Actions (nothing is pushed) and PostgreSQL versions other than the local 18.4.
- [ ] Security baseline complete. Evidence: layer 1 (scope behavior, default-deny route walks, architecture audit), layer 2 (row-level security and definer functions, tested per role) and the hand mutations on every authorization path. NOT yet: the independent security review requested for 4a, 4a-ii, 4b, 5a, 5b and 5c (definer functions `person_create`, `person_in_permission_scope`, `unit_set_payer`; the through-mode write guard of `PeopleTable`).
- [x] Rollback steps documented. Evidence: every migration has a symmetric `down()` verified by migrate, rollback, migrate; `docs/runbooks/units-and-payer-history.md` (units become undeletable, lossy payer rollback) and `docs/runbooks/occupancies.md` (correcting a wrong occupancy); PR 5c adds no database change, so reverting it leaves the database layers inert.
- [ ] Monitoring configured. Not applicable to this change (no new job, queue or external call) and nothing was configured.
- [x] Docs updated. Evidence: spec, design (amendments A1 to A7), tasks, progress, change-log, test-results, one PR description per slice under `docs/pr/`, and the two runbooks.
- [ ] Final approval obtained. Pending: review of the stacked PRs by the maintainer.

Operational notes for the rollout: re-run `php bin/provision_db_roles.php` before migrating (it creates `btree_gist`, PR 5a); migrate in order; a unit can no longer be deleted once it has history (PR 5b); the resident sub-scope is deferred (D7), so residents have no access to units, people or occupancies in this change (AD13).

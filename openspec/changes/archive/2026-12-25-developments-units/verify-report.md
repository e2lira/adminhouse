# Verification Report: developments-units

Verified on 2026-12-25. The first run (2026-12-24) and its findings are kept in `verify-report-2026-12-24.md`.

Limited to C1, W1 to W4, A8 and R1 to R12, as the first run asked. Branch `docs/developments-units-spec-reconciliation`, first at `4f93d1b`, then at `2b0d3fc` (`develop` `d10aa5b` plus specs, tests and one docblock).

No blocking findings; 1 warning.

| Item | Result |
|---|---|
| C1, W4, R12 | Resolved by PR 6 (design A8): detail page, bank data by `developments_bank.view`, links by permission |
| R1 to R5, R7, R8 | Specs aligned with A1 to A7 |
| R6, R9 (W3), R10 (W1), R11 (W2) | Decided by the user on 2026-12-25; specs aligned, design A9 |
| W6 | Closed: the five specs match the confirmed design |

Findings of the first pass were fixed in `4372cd7` and `2b0d3fc` and confirmed by the second pass; they are recorded at the end of `verify-report-2026-12-24.md`.

Tests: first pass `OK (180 tests, 1165 assertions)` (filtered evidence run); second pass `OK (104 tests, 648 assertions)` (`PeopleControllerTest` and `UnitPayerControllerTest`). The full suite was not run locally on this branch; GitHub Actions passed it on `d10aa5b`.

Remaining: W5 (no TDD evidence table in apply-progress; the RED and GREEN evidence is in `docs/test-results.md`). Not a scenario and tested at table level only: a holder of `people.manage` editing their own shared record. The open items listed in the first run (security review of 4a to 5c, browser flow, E2E tool) stay open.

### Verdict

PASS WITH WARNINGS

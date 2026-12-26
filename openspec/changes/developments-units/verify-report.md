# Verification Report: developments-units

> Note (2026-12-24): C1 and W4 are resolved by PR 6 (`feat/du-6-development-detail`, design A8). The findings and the verdict below are kept as written at verification time. **Current verdict: PASS WITH WARNINGS**, see "Re-verification (2026-12-25)" at the end.

| Item | Value |
|---|---|
| Change | `developments-units` |
| Mode | openspec, Strict TDD |
| Verified | 2026-12-24, branch `docs/developments-units-verify` at `d216b2f` (docs only on top of `develop` `5fbd246`) |
| Scope | `app/` (the root legacy application is out of scope) |
| Verdict | **FAIL**: 1 CRITICAL, 6 WARNING, 3 SUGGESTION |

The single CRITICAL is one unmet spec clause (who sees the development profile fields). It can be closed by a user decision that amends the spec, or by code. No security isolation defect was found.

## Completeness

| Dimension | Result |
|---|---|
| Tasks | 111 checked, 0 unchecked |
| Artifacts read | proposal, design (with A1 to A7), five specs, tasks, apply-progress (engram #3396), `docs/test-results.md` |
| Requirements and scenarios | 82 scenarios: 78 compliant, 3 partial, 1 failing |

## Build, tests, coverage

| Check | Command | Result | Source |
|---|---|---|---|
| Full suite | `php vendor/bin/phpunit` | `OK (2145 tests, 12501 assertions)`, 24m47s, run alone | Orchestrator run on `09c5384`; `git diff 09c5384 5fbd246` is empty |
| Focused | `OccupanciesControllerTest.php` | `OK (55 tests, 316 assertions)` | This verification |
| Focused | `UnitPayerControllerTest.php` | `OK (38 tests, 205 assertions)` | This verification |
| Focused | `--filter` over the doubtful cross-development, development_id and edit-refusal cases | `OK (14 tests, 77 assertions)` | This verification |
| Coding standard | `php vendor/bin/phpcs` | exit 0 | This verification |
| CI | GitHub Actions, `develop` push of `5fbd246` (run 51625802781) | success | This verification |
| Coverage | none configured | skipped | `openspec/config.yaml` |
| Type check | none installed | skipped | `openspec/config.yaml` |

The full suite was not re-run, by instruction.

## Spec compliance matrix

Status: OK = implemented and covered by a test that passed; PARTIAL; FAIL. Paths are relative to `app/`; test classes are under `tests/TestCase/`.

### development-management

| Scenario | Code | Test | Status |
|---|---|---|---|
| Super-administrator creates | `DevelopmentsController::add` | `DevelopmentManagementControllerTest::testSuperCreatesADevelopmentWithEveryField`, `testACreatedDevelopmentIsVisibleToTheSuperAdministrator` | OK |
| Administrator tries to edit (incl. bank) | `DevelopmentPolicy::canEdit`, RLS on `developments` | `testNobodyButTheSuperAdministratorMayEditEvenTheirOwnDevelopment`; `Database/Rls/RlsTenancyPoliciesTest.php:84` | OK |
| data_entry or read-only tries | same, `DevelopmentsTablePolicy::canAdd` | `testNobodyButTheSuperAdministratorMayOpenOrSubmitTheAddForm`, `...MayArchiveOrUnarchive` | OK |
| Edit of another development | `DevelopmentsController::managedDevelopment` | `testEditingAnotherDevelopmentIsA404ThatLeaksNothing` | OK |
| Archiving | `changeArchiveState` | `testSuperArchivesADevelopmentAndKeepsItsData` | OK |
| Delete attempt | no route | `testNoRouteDeletesADevelopment` | OK |
| Writes in an archived development | `DevelopmentPolicy::canWriteDomain`, `RefusesArchivedDevelopmentTrait`, `permission_dev_ids` | `UnitsControllerTest::testEditInAnArchivedDevelopmentIsRefused`, `PeopleControllerTest::testEditInAnArchivedDevelopmentIsRefusedAndNothingChanges`, `OccupanciesControllerTest::testAnArchivedDevelopmentTakesNoOccupancyWriteNotEvenFromTheSuperAdministrator` | OK |
| Create without optional fields | `DevelopmentsTable::validationDefault` | `testSuperCreatesADevelopmentWithoutTheOptionalFields` | OK |
| Fields persisted and shown to viewers | stored; shown only on the super edit form | stored: `testSuperEditsEveryField`; viewers: none | **FAIL** (C1) |
| Block and Lot labels | `templates/Units/*.php` | `UnitsControllerTest::testScreensUseTheDevelopmentsOwnLabels` | OK |
| Listing | `DevelopmentsTablePolicy::scopeIndex` | `DevelopmentsControllerTest::testScopedUserOnlySeesTheirDevelopments` | OK |

### development-scope

| Scenario | Code | Test | Status |
|---|---|---|---|
| User sees only their development | `DevelopmentScopedBehavior::beforeFind` | `DevelopmentsTableTest::testAUserOfOneDevelopmentListsOnlyThatOne`, `UnitsTableTest::testAScopeNarrowsTheListToItsDevelopments`, `OccupanciesTableTest`, `PeopleTableTest` (same) | OK |
| Super-administrator sees everything | `DevelopmentScope` all | `DevelopmentsTableTest::testASuperAdministratorSeesEveryDevelopmentIncludingOneCreatedLater` | OK |
| Unscoped association | architecture audit | `ScopedTableArchitectureTest::testTheAssociationCheckFailsOnAnUnlistedEntryIntoAScopedTable` | OK |
| Reading another development's record | controllers, `recordId` | `UnitsControllerTest::testForeignUnitAnswersTheSame404AsAMissingOne` | OK |
| Every type is covered | units, people, occupancies, developments 404; sections have no read route | `...SameAnswer404` tests per controller | PARTIAL (W2) |
| Write into a foreign development | behavior throws; controllers drop the field first | `UnitsTableTest::testABodyNamingAnotherDevelopmentThrows`; `UnitsControllerTest::testABodyDevelopmentIdIsIgnored` | PARTIAL (W1) |
| Bulk update | `ScopedBulkOperationsTrait` | `ScopedBulkOperationsTest::testEveryBulkOperationOnAScopedTableThrowsAndNamesTheTable` | OK |
| No active scope | `beforeFind` throws | `DevelopmentScopedBehaviorReadTest::testAPrimaryFindWithoutScopeThrowsAndReturnsNothing` | OK |
| Empty scope at the ORM layer | `1 = 0`; `canIndex` | `testAnEmptyScopeMatchesNothing`; `DevelopmentsTableTest::testTheIndexPolicyListsNothingForAnEmptyScopeAndRefusesIt` | OK |
| Resident-only user | resident holds no code | `UnitsControllerTest::testResidentIsRefusedTheList`, `testResidentCannotOpenAUnit`, `PeopleControllerTest::testAResidentOrGuardIsRefusedTheListAndNeverSeesPersonalData`, `UnitPayerControllerTest::testTheResidentIsRefusedThePayerChangeAndTheUnitPage` | OK |
| Existing table is scoped | `DevelopmentsTable` (`field => id`) | `DevelopmentsTableTest::testAFindWithoutAScopeThrows` | OK |

### units

| Scenario | Code | Test | Status |
|---|---|---|---|
| Create section | `UnitsController::addSection` | `testAdministratorCreatesASectionInline` | OK |
| Cross-development section (request answers 404) | no route addresses a section | `testSectionOfAForeignDevelopmentIs404AndBodyDevelopmentIdIsIgnored` (create only), `testASectionOfAnotherDevelopmentIsRejectedLikeAMissingOne` | PARTIAL (W2) |
| Duplicate number without section | `IsUnique`, NULLS NOT DISTINCT | `testDuplicateNumberWithoutSectionIsRejectedAsAFieldError` | OK |
| Same number elsewhere | same | `testTheSameNumberInAnotherSectionOrDevelopmentIsAccepted` | OK |
| Section from another development | `ExistsIn`, composite FK | `testASectionOfAnotherDevelopmentOfTheSameUserIsRefusedByTheRuleNotTheDatabase` | OK |
| House, apartment and lot | `units.type` | `testAHouseAnApartmentAndALotLiveInOneDevelopment` | OK |
| Zero area / apartment without area / indiviso 120 | `UnitsTable::measurement` | `testInvalidValuesAreFieldErrorsInSpanishAndNothingIsStored`, `testApartmentWithoutAreaIsAccepted`, `UnitsTableTest` | OK |
| Deactivate | `setActive` | `testDeactivateAndReactivateKeepTheRow` | OK |
| Flagged unit | `UnitsTable::findWithoutPayer`, list template | `UnitPayerControllerTest::testAUnitWithNoOccupancyIsFlaggedAndOneWithAPrimaryOwnerIsNot` | OK under A7 |
| Creating an unowned unit | `UnitsController::add` | `testDataEntryCreatesAUnitWithoutAnyOccupancy` | OK |
| Labels | templates | `testScreensUseTheDevelopmentsOwnLabels` | OK |
| Resident read | `UnitsTablePolicy` | `testResidentIsRefusedTheList` | OK |
| data_entry writes | `UnitPolicy` | `testDataEntryEditsAUnit` | OK |
| Refused roles | same | `testRefusedRolesAreRefusedTheAddForm`, `testRefusedRolesCannotEdit` | OK |
| Foreign unit write | `unitOf` | `testEditOfAForeignUnitIs404LikeAMissingOne` | OK |
| Direct SQL | `managedDomainTable` | `RlsSectionsUnitsTest::testAdministratorAndDataEntryWriteInTheirDevelopmentOnly`, `testReadsFollowTheUnitsViewPermission` | OK |
| Direct delete | DELETE policy | `testOnlyTheSuperAdministratorDeletes` | OK (see reconciliation R7) |

### people

| Scenario | Code | Test | Status |
|---|---|---|---|
| Administrator / data_entry creates | `person_create`, `PeopleTable::createFor` | `RlsPeopleTest::testHoldersOfPeopleManageCreateThePersonAndTheLinkTogether`, `PeopleControllerTest::testWritersCreateAPersonLinkedToTheDevelopmentWithoutAnyAccount` | OK |
| Refused roles | same | `testEveryoneElseIsRefusedAndNothingIsStored` | OK |
| Foreign development | same | `testAnAdministratorOfAIsRefusedForBWithTheSameErrorAsForADevelopmentThatDoesNotExist` | OK |
| Direct insert | no INSERT policy | `testNoOneInsertsIntoPeopleDirectly` | OK |
| ORM insert | `PeopleTable::save` | `PeopleTableTest::testSavingANewEntityThrowsAndStoresNothing` | OK |
| Missing name | validation | `testAMissingNameIsAFieldErrorInSpanishAndNothingIsStored` | OK |
| No login side effect | `createFor` | `testWritersCreateAPersonLinkedToTheDevelopmentWithoutAnyAccount` | OK |
| Same email elsewhere | no unique key, no lookup | `testCreatingAPersonWhoseEmailOrRfcExistsElsewhereGivesTheSameOutcome` | OK |
| Foreign person | `personOf` | `testForeignAndMissingPeopleAnswerTheSame404` | OK |
| Resident reads person / RFC | `PeopleTablePolicy` | `testAResidentOrGuardIsRefusedTheListAndNeverSeesPersonalData` | OK |
| Administrator / data_entry edit | `PeopleController::edit`, people UPDATE policy | `testWritersOpenAndEditAPersonOfTheirDevelopment` | OK |
| Shared person | `person_in_permission_scope` | `testASharedPersonIsRefusedToAnEditorOfOneDevelopmentWithAMessageThatRevealsNothing` | OK |
| Refused roles edit | `PersonPolicy` | `testRefusedRolesAreRefusedTheEditAndNothingChanges` | OK |
| Unlinked editor | scoped read | `testForeignAndMissingPeopleAnswerTheSame404` | OK |

The requirement sentence "allowed to the person themself" (not a scenario) is only partly delivered (W3).

### occupancies

| Scenario | Code | Test | Status |
|---|---|---|---|
| Create owner occupancy | `OccupanciesController::add` | `testDataEntryCreatesAnOpenEndedOwnerOccupancyAndNoLoginComesWithIt` | OK |
| Different development / unlinked person | composite FK | `testAPersonOfAnotherDevelopmentAndAMissingOneGetTheSameAnswer`, `OccupanciesSchemaTest::testTheOccupantMustBeLinkedToTheDevelopmentOfTheUnit` | OK |
| Invalid period | CHECK, `_period` rule | `OccupanciesTableTest::testAnEndDateNotAfterTheStartIsAFieldError` | OK |
| No oracle on person ids | one constraint | `testAMissingPersonAndAPersonOfAnotherDevelopmentFailIdentically` | OK |
| Overlap / adjacent | gist exclusion | `testOverlappingPeriodsOfOnePersonAreRefusedButAdjacentOnesAreNot` | OK |
| Second primary / co-owner / owner and tenant | gist exclusion `WHERE is_primary` | `testASecondPrimaryOwnerIsRefusedButACoOwnerAndAPrimaryTenantAreNot` | OK |
| Other edits refused | `OccupanciesTable::save`, `occupancies_guard_update` | `testNoOtherFieldOfAnExistingOccupancyIsChanged`, `RlsOccupanciesTest::testNoRoleEditsAnythingButTheEndAndTheModificationTime` | OK |
| End a tenancy | `OccupanciesController::end` | `testEndingATenancySetsTheEndDateAndNothingElse` | OK |
| Current occupants / boundary day | `findCurrent` | `testCurrentOccupantsAreTheOwnerAndTheCurrentTenantNotThePastOne`, `testTheEndDayIsExcludedAndTheStartDayIsIncluded` | OK |
| Set payer / switch to tenant | `Unit::responsibleAmong`, `unit_set_payer` | `UnitPayerControllerTest::testTheCurrentPrimaryOwnerIsTheResponsibleOneNotTheEndedOne`, `testATenantPayerNamesThePrimaryTenantNotThePrimaryOwner` | OK |
| Unit without payer | `findWithoutPayer` | `testAUnitWhosePayerIsTheTenantNeedsAPrimaryTenant` | OK under A7 (active units only, R6) |
| Change logged | definer triggers | `testOnlyWritersChangeThePayerAndTheHistoryRecordsTheActingUser` | OK |
| Tampering | grants, append-only trigger | `UnitPayerSchemaTest::testNoRoleCanUpdateOrDeleteAHistoryRow` | OK |
| Resident read | `OccupanciesAccess` | `testTheResidentIsRefusedThePayerChangeAndTheUnitPage` | OK |
| data_entry writes / refused roles | policies | `OccupanciesControllerTest::testOnlyWritersSeeTheFormAndCreateOccupancies`, `UnitPayerControllerTest` (same actors) | OK |
| Foreign occupancy | scoped lookup | `testForeignAndMissingDevelopmentsAndUnitsAnswerTheSame404`, `testAnOccupancyIsLookedUpByItsUnitAndItsDevelopment`, `DefaultDenyTest::testEveryRoutedOccupancyActionAnswers404ToAnAdministratorOfAnotherDevelopment` | OK |
| Occupancy without login | `add` | `testDataEntryCreatesAnOpenEndedOwnerOccupancyAndNoLoginComesWithIt`, `testAnEndIsAlsoCleanOfNewUsersPeopleAndAssignments` | OK |
| Extension missing | `ExtensionGuard` | `ExtensionGuardTest::testTheOccupanciesMigrationFailsBeforeAnyStatementWhenTheExtensionIsMissing` | OK |

Permission seeds (no scenario): the five codes are seeded in their slices with scoped `down()`; matrix in `AccessControlTest`, rollback in `PermissionMigrationsRollbackTest`.

## Design coherence

| Decision | Result |
|---|---|
| AD1, AD2, AD3, AD4b, AD4c | Followed (`DevelopmentScopedBehavior`, bulk trait, architecture tests) |
| AD4 | Guards followed; "controller maps to 404" is not implemented (W1) |
| AD5 | Followed (component, table and entity policies, archived refusal) |
| AD6, AD7 (as amended by A1), AD8, AD9, AD11, AD12, AD13 | Followed in migrations `20261120000001` to `20261125000001` |
| AD10 | Followed: no link route, no `person_link` in the code |
| A1, A2, A3, A4, A5, A6, A7 | Implemented as written |
| Queries section | `findCurrent` and `findWithoutPayer` as designed (active units only) |

## Spec sentences to reconcile before archive

All amendments are confirmed by the user and override the spec. The files under `specs/` still say otherwise or say less.

| Id | Spec location | Sentence | Required change | Source |
|---|---|---|---|---|
| R1 | `development-scope/spec.md:72` | "Because database RLS cannot sub-scope residents (`dev_ids()` includes their developments) ... Tests SHALL document the coarse database behaviour." | The database now refuses residents on units, occupancies, history and other people; a resident reads only their own person | A1, A2, A5 |
| R2 | `occupancies/spec.md:138` | "Reading SHALL follow scope and require `units.view`, with occupant names shown under `people.view`" | Occupancy reads need both codes; writes need `occupancies.manage`, an unarchived development and imply both reads | A5, A7 |
| R3 | `occupancies/spec.md:171` | RLS "per role" | State the read codes: occupancies `people.view`, history `units.view` | A5, A6 |
| R4 | `occupancies/spec.md:117-120` | "a unit ... is flagged 'no payer'" | Only for users who read occupancies in that development | A7 |
| R5 | `units/spec.md:81-86` | "The UI SHALL flag units with no payer" | Same restriction | A7 |
| R6 | `units/spec.md:81`, `occupancies/spec.md:105` | every unit without a payer is flagged | Only active units are flagged | design Queries section (not one of A1 to A7) |
| R7 | `units/spec.md:104` | "at the database DELETE is allowed only to the super-administrator" | A unit cannot be deleted by anyone (history FK, 23001); sections keep the rule | A6 (1) |
| R8 | `development-management/spec.md:35` | writes to people of an archived development are refused | A person shared with an archived development can still be edited by the super-administrator through an active one | A3 |
| R9 | `people/spec.md:82` | "allowed to the person themself" | Database only; no application path for a user without `people.manage` (W3) | A3 (partly); needs a user decision |
| R10 | `development-scope/spec.md:44, 46-49` | "(answered as 404)"; "nothing is stored" | Screens ignore a body `development_id` and save in the URL development (W1) | none; needs a user decision |
| R11 | `development-scope/spec.md:37-40`, `units/spec.md:18-21` | a section of B answers 404 | No route addresses a section; a foreign `section_id` is a field error identical to a missing one (W2) | none; needs a user decision |
| R12 | `development-management/spec.md:62-64` | fields "shown to users who can view the development" | See C1 | none; needs a user decision |

## TDD compliance

| Check | Result | Details |
|---|---|---|
| TDD Cycle Evidence table | Missing | apply-progress has no table (W5) |
| RED recorded | Yes | `docs/test-results.md:105-176`, per slice; some later-slice and review-round tests passed on first run and were proven by hand mutation, as recorded |
| GREEN confirmed | Yes | full suite 2145/2145 on the same tree |
| Triangulation | Adequate | role, archived, cross-development and boundary cases use data providers and both outcomes |
| Safety net | Recorded as full-suite counts per slice, not per task | |

### Test layer distribution

Test files added or modified by the change (modified files include some earlier tests).

| Layer | Tests | Folders |
|---|---|---|
| Integration over HTTP | 417 | `Controller` |
| Integration with real PostgreSQL | 1473 | `Database` 733, `Model` 391, `Policy` 247, `Authorization` 103 (mostly database backed) |
| Architecture | 22 | `Architecture` |
| E2E | 0 | not available |

Changed file coverage: skipped, no coverage tool.

### Assertion quality

No tautology and no loop over a possibly empty result that carries the only assertion was found in the loops inspected. No CRITICAL or WARNING; see S1 and S2. The test files were inspected by pattern search and targeted reading, not line by line.

## Scope check

No code outside the proposal was found. Outside `app/{src,tests,config,templates}`, `docs/` and `openspec/`, the range `8e78e28..HEAD` changes only `.github/workflows/app-ci.yml` and `app/bin/provision_db_roles.php`, both required by AD12. The root legacy application is untouched. Dropped requirements: C1 and the partial items W2, W3.

## Findings

### CRITICAL

**C1. Development profile fields are not shown to users who can view the development.**
`development-management/spec.md:62-64` requires `bank_name` and `bank_account` to be stored and "shown to users who can view the development". Only the super-administrator edit form shows them (`app/templates/Developments/form.php:30-31`, reached through `app/src/Controller/DevelopmentsController.php:91`). The list selects `id, name, type, archived_at` only (`DevelopmentsController.php:45-48`), there is no view route, and `DevelopmentManagementControllerTest.php:819` asserts that bank data is never loaded. No test covers the viewer half of the scenario. The omission is recorded as "a pending product decision" (`tasks.md:143`, `docs/change-log.md`), not as a design amendment. Resolve with a confirmed amendment (who sees which fields) or an implementation.

### WARNING

**W1. A foreign `development_id` in a request body is silently ignored and nothing answers 404.**
`app/src/Controller/UnitsController.php:383` (and the equivalent field lists in the people and occupancy controllers) drop the key before marshalling, so `UnitsControllerTest.php:720` stores a unit in A. The ORM layer does throw (`DevelopmentScopedBehavior.php:115-116`), and nothing can reach B. `design.md:14` and `DevelopmentScopeViolation.php:9` say controllers answer 404; every controller catches it and shows a message instead.

**W2. No 404 behaviour exists for reading a section of another development.**
`app/config/routes.php:85-135` has no route that addresses a section. The isolation holds (create is 404, a foreign `section_id` is a field error identical to a missing one, RLS hides the row), but the scenarios `units/spec.md:18-21` and the section part of `development-scope/spec.md:37-40` are not met literally.

**W3. A person cannot edit their own data through the application.**
`people/spec.md:82` allows "the person themself". The database does (`RlsPeopleTest.php:626`), but `app/src/Policy/PersonPolicy.php:56` requires `people.manage`, so a resident or accountant has no path. Not covered by a clear amendment; A3 only describes a user who already passes layer 1.

**W4. The units and people screens are not reachable by navigation.**
No template outside `Units/`, `People/` and `Occupancies/` links to `/developments/{id}/units` or `/developments/{id}/people` (`app/templates/Developments/index.php` offers only role assignments, edit and archive). Users must type the URL. No spec scenario requires the link; a manual browser flow would have shown it.

**W5. The Strict TDD evidence table is missing from apply-progress.**
`strict-tdd-verify.md` asks for a "TDD Cycle Evidence" table and rates its absence CRITICAL. It is downgraded here because RED and GREEN evidence exists per slice in `docs/test-results.md:105-176`. The caller may apply the stricter rating.

**W6. The specs do not match the confirmed design.**
R1 to R12 above must be settled before `sdd-archive` copies these specs into `openspec/specs/`. R6, R9 to R12 have no explicit confirmed amendment.

### SUGGESTION

**S1.** `DevelopmentManagementControllerTest.php:805` is named `...AndNoBankData` but asserts no bank value; the guarantee rests on the test at line 819.

**S2.** A few tests are structural checks of source or schema rather than behaviour (`OccupanciesTableTest.php:235`, `ExtensionGuardTest` provisioning and CI text checks, `PeopleControllerTest.php:797`). Keep them, but do not count them as behavioural coverage.

**S3.** Stale records: `tasks.md` still lists pushing, PRs and GitHub Actions as pending and repeats the 3b-i implementation note inside the PR 4b section; engram `apply-progress` still says A7 awaits confirmation.

## Open items (already known, not counted above)

- Independent security review of PRs 4a to 5c: not done. It covers definer functions and policies and should precede promotion to `qa`.
- No manual browser flow.
- `AGENTS.md` expects E2E for critical journeys; no E2E tool exists.
- Resident sub-scope and login lifecycle deferred (D7).
- One earlier unexplained failure of a filtered `UnitPayerControllerTest` run; the class passed 38/38 here. Not diagnosed.
- `openspec/config.yaml` asks verify to record evidence in `docs/test-results.md`; not done, because this run was limited to writing this report.
- GitHub Actions for `5fbd246` is no longer open: it succeeded.

## Verdict

**FAIL** on C1 only. The isolation, permission and data-integrity requirements are implemented and covered by passing tests. Once C1 and the unconfirmed reconciliation items (R6, R9 to R12) are decided and the specs updated, a re-verification limited to those points should suffice.

## Re-verification (2026-12-25)

Limited to C1, W1 to W4, A8 and R1 to R12, as the verdict above asked. Branch `docs/developments-units-spec-reconciliation`, first at `4f93d1b`, then at `2b0d3fc` (`develop` `d10aa5b` plus specs, tests and one docblock).

**Verdict: PASS WITH WARNINGS** (0 CRITICAL, 1 WARNING).

| Item | Result |
|---|---|
| C1, W4, R12 | Resolved by PR 6 (design A8): detail page, bank data by `developments_bank.view`, links by permission |
| R1 to R5, R7, R8 | Specs aligned with A1 to A7 |
| R6, R9 (W3), R10 (W1), R11 (W2) | Decided by the user on 2026-12-25; specs aligned, design A9 |
| W6 | Closed: the five specs match the confirmed design |

The first pass failed on one CRITICAL: the new scenario "Own data without the permission" had no test. It also gave three warnings (own shared record not stated, two scenarios partly asserted). The fixes are in `4372cd7` and `2b0d3fc`, and the second pass confirmed them.

Tests: first pass `OK (180 tests, 1165 assertions)` (filtered evidence run); second pass `OK (104 tests, 648 assertions)` (`PeopleControllerTest` and `UnitPayerControllerTest`). The full suite was not run locally on this branch; GitHub Actions passed it on `d10aa5b`.

Remaining: W5 (no TDD evidence table in apply-progress; the RED and GREEN evidence is in `docs/test-results.md`). Not a scenario and tested at table level only: a holder of `people.manage` editing their own shared record. The open items listed above (security review of 4a to 5c, browser flow, E2E tool) stay open.

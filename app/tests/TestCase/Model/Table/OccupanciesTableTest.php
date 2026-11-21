<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Authorization\DevelopmentScope;
use App\Model\Entity\Occupancy;
use App\Model\Exception\DevelopmentScopeViolation;
use App\Model\Exception\MissingDevelopmentScopeException;
use App\Model\Table\OccupanciesTable;
use App\Test\Support\DatabaseTestCase;
use Cake\Chronos\Chronos;
use Cake\I18n\Date;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Occupancies under layer 1: scoped reads and writes, bulk statements refused, "current occupants" on the half-open
 * period `[starts_on, ends_on)` with today taken from the business clock, validation that mirrors the database, and
 * the database refusals (foreign key, overlap, one primary) shown as field errors that reveal nothing (design AD9).
 *
 * The session is a super-administrator's unless a test says otherwise. Row-level security still applies to the runtime
 * role, so PostgreSQL hides the DETAIL of its errors, as in production.
 */
class OccupanciesTableTest extends DatabaseTestCase
{
    private OccupanciesTable $occupancies;
    private int $devA;
    private int $devB;
    private int $unitA;
    private int $unitB;
    private int $ana;
    private int $beto;
    private int $onlyB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->clear();
        $this->occupancies = $this->getTableLocator()->get('Occupancies');
        $this->devA = $this->createDevelopment('Norte');
        $this->devB = $this->createDevelopment('Sur');
        $this->unitA = $this->seedUnit($this->devA, null, '101');
        $this->unitB = $this->seedUnit($this->devB, null, '201');
        $this->ana = $this->createPerson('Ana', [$this->devA]);
        $this->beto = $this->createPerson('Beto', [$this->devA]);
        $this->onlyB = $this->createPerson('Solo B', [$this->devB]);
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
        $this->getTableLocator()->clear();
        parent::tearDown();
    }

    private function actAsSuperAdministrator(): void
    {
        $root = $this->createUser('root');
        $this->assignRole($root, 'super_administrator', null);
        $this->actAs($root);
    }

    /**
     * @return array<string, mixed> Save options for the development A.
     */
    private function saveInA(): array
    {
        return ['developmentScope' => DevelopmentScope::only([$this->devA]), 'developmentId' => $this->devA];
    }

    /**
     * Insert an occupancy with the owner login, for the reads.
     *
     * @param int $person Person id.
     * @param string $role Role.
     * @param string $starts Start day.
     * @param string|null $ends End day (exclusive), null when open-ended.
     * @param bool $primary Whether it is the primary one.
     * @return int Occupancy id.
     */
    private function seed(int $person, string $role, string $starts, ?string $ends = null, bool $primary = true): int
    {
        $this->db()->execute(
            'INSERT INTO occupancies (development_id, unit_id, person_id, role, is_primary, starts_on, ends_on, created, modified)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$this->devA, $this->unitA, $person, $role, $primary, $starts, $ends],
            ['integer', 'integer', 'integer', 'string', 'boolean', 'string', 'string'],
        );

        return (int)$this->db()->execute('SELECT max(id) FROM occupancies')->fetch()[0];
    }

    /**
     * @param array<string, mixed> $override Fields to replace.
     * @return array<string, mixed> A valid payload.
     */
    private function payload(array $override = []): array
    {
        return $override + [
            'person_id' => $this->ana, 'role' => 'owner', 'is_primary' => true, 'starts_on' => '2026-01-01',
        ];
    }

    /**
     * Commit the session of the code under test and count what it stored, as the owner sees it.
     *
     * @return int
     */
    private function storedCount(): int
    {
        $this->commitSession();

        return (int)$this->db()->execute('SELECT COUNT(*) FROM occupancies')->fetch()[0];
    }

    private function read(int $id): Occupancy
    {
        /** @var \App\Model\Entity\Occupancy */
        return $this->occupancies
            ->find('all', developmentScope: DevelopmentScope::only([$this->devA]))
            ->where(['Occupancies.id' => $id])
            ->firstOrFail();
    }

    /**
     * @param array<string, mixed> $data Request data.
     * @param int|null $unit Unit of the occupancy; the unit of development A by default.
     * @return \App\Model\Entity\Occupancy Saved, or carrying the errors.
     */
    private function create(array $data, ?int $unit = null): Occupancy
    {
        /** @var \App\Model\Entity\Occupancy $occupancy */
        $occupancy = $this->occupancies->newEntity($data);
        $occupancy->unit_id = $unit ?? $this->unitA;
        $this->occupancies->save($occupancy, $this->saveInA());

        return $occupancy;
    }

    public function testAFindWithoutAScopeThrows(): void
    {
        $this->actAsSuperAdministrator();

        $this->expectException(MissingDevelopmentScopeException::class);

        $this->occupancies->find()->all();
    }

    public function testAScopeNarrowsTheListToItsDevelopments(): void
    {
        $this->db()->execute(
            "INSERT INTO occupancies (development_id, unit_id, person_id, role, starts_on, created, modified)
             VALUES (?, ?, ?, 'owner', '2026-01-01', NOW(), NOW()), (?, ?, ?, 'owner', '2026-01-01', NOW(), NOW())",
            [$this->devA, $this->unitA, $this->ana, $this->devB, $this->unitB, $this->onlyB],
        );
        $this->actAsSuperAdministrator();

        $people = $this->occupancies->find('all', developmentScope: DevelopmentScope::only([$this->devB]))
            ->all()->extract('person_id')->toList();

        $this->assertSame([$this->onlyB], $people);
    }

    public function testTheTableRefusesBulkStatementsAndDeletes(): void
    {
        $id = $this->seed($this->ana, 'owner', '2026-01-01');
        $this->actAsSuperAdministrator();

        foreach (
            [
            fn() => $this->occupancies->updateAll(['role' => 'tenant'], ['id >' => 0]),
            fn() => $this->occupancies->deleteAll(['id >' => 0]),
            fn() => $this->occupancies->delete($this->read($id), ['developmentScope' => DevelopmentScope::all()]),
            ] as $statement
        ) {
            try {
                $statement();
                $this->fail('Expected a LogicException.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, $this->storedCount());
    }

    // --- current occupants ---------------------------------------------------------------------------------------

    public function testCurrentOccupantsAreTheOwnerAndTheCurrentTenantNotThePastOne(): void
    {
        $this->seed($this->ana, 'owner', '2020-01-01');
        $this->seed($this->beto, 'tenant', '2026-03-01');
        $past = $this->seed($this->ana, 'tenant', '2024-01-01', '2025-01-01');
        $future = $this->seed($this->beto, 'owner', '2027-01-01', null, false);
        $this->actAsSuperAdministrator();

        $found = $this->occupancies
            ->find('current', on: new Date('2026-06-15'), developmentScope: DevelopmentScope::all())
            ->all()->extract('person_id')->toList();

        $this->assertEqualsCanonicalizing([$this->ana, $this->beto], $found);
        $this->assertNotContains($past, $this->occupancies->find('current', on: new Date('2026-06-15'), developmentScope: DevelopmentScope::all())->all()->extract('id')->toList());
        $this->assertNotContains($future, $this->occupancies->find('current', on: new Date('2026-06-15'), developmentScope: DevelopmentScope::all())->all()->extract('id')->toList());
    }

    public function testTheEndDayIsExcludedAndTheStartDayIsIncluded(): void
    {
        $ends = $this->seed($this->ana, 'tenant', '2026-01-01', '2026-06-01');
        $starts = $this->seed($this->beto, 'tenant', '2026-06-01');
        $this->actAsSuperAdministrator();
        $current = fn(string $day): array => $this->occupancies
            ->find('current', on: new Date($day), developmentScope: DevelopmentScope::all())
            ->all()->extract('id')->toList();

        $this->assertSame([$ends], $current('2026-05-31'));
        $this->assertSame([$starts], $current('2026-06-01'));
        $this->assertSame([$starts], $current('2030-01-01'));
    }

    public function testTodayComesFromTheBusinessClockNotFromTheDatabaseOrThePhpZone(): void
    {
        $this->seed($this->ana, 'owner', '2026-01-01', '2026-06-02');
        $this->actAsSuperAdministrator();
        $current = fn(): int => $this->occupancies
            ->find('current', developmentScope: DevelopmentScope::all())->count();

        // 2026-06-02 03:00 UTC is still 2026-06-01 in Mexico City (UTC-6): the last day of the period.
        Chronos::setTestNow('2026-06-02 03:00:00');
        $this->assertSame(1, $current());
        // 07:00 UTC is 01:00 on 2026-06-02 there: the end day, which is free.
        Chronos::setTestNow('2026-06-02 07:00:00');
        $this->assertSame(0, $current());
    }

    public function testNoHalfOpenPeriodClassExists(): void
    {
        // The conversion belongs to the deferred resident lifecycle change (D7); here it is one SQL expression.
        $this->assertFalse(class_exists('App\Model\HalfOpenPeriod'));
        $this->assertFalse(class_exists('App\Clock\HalfOpenPeriod'));
        $this->assertSame([], glob(dirname(__DIR__, 4) . '/src/{,*/,*/*/}HalfOpenPeriod*.php', GLOB_BRACE));
    }

    // --- create --------------------------------------------------------------------------------------------------

    public function testAnOpenEndedOwnerOccupancyIsStoredWithItsDevelopment(): void
    {
        $this->actAsSuperAdministrator();

        $occupancy = $this->create($this->payload());

        $this->assertSame([], $occupancy->getErrors());
        $this->commitSession();
        $row = $this->db()->execute('SELECT * FROM occupancies WHERE id = ?', [$occupancy->id])->fetch('assoc');
        $this->assertSame([$this->devA, $this->unitA, $this->ana, 'owner', true, '2026-01-01', null], [
            (int)$row['development_id'], (int)$row['unit_id'], (int)$row['person_id'], $row['role'],
            (bool)$row['is_primary'], $row['starts_on'], $row['ends_on'],
        ]);
    }

    public function testTheKeyAndTheDevelopmentAreNotAssignableFromData(): void
    {
        $this->actAsSuperAdministrator();

        $occupancy = $this->occupancies->newEntity($this->payload(['id' => 99, 'development_id' => $this->devB, 'unit_id' => $this->unitB]));

        $this->assertNull($occupancy->id);
        $this->assertNull($occupancy->development_id);
        $this->assertNull($occupancy->unit_id);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidData(): array
    {
        return [
            'no person' => [['person_id' => null], 'person_id'],
            'person is not a number' => [['person_id' => 'abc'], 'person_id'],
            'unknown role' => [['role' => 'guest'], 'role'],
            'no start' => [['starts_on' => ''], 'starts_on'],
            'start is not a date' => [['starts_on' => 'tomorrow'], 'starts_on'],
            'end equal to start' => [['ends_on' => '2026-01-01'], 'ends_on'],
            'end before start' => [['ends_on' => '2025-12-31'], 'ends_on'],
            'end is not a date' => [['ends_on' => 'soon'], 'ends_on'],
            'start year the database cannot store' => [['starts_on' => '0000-01-01'], 'starts_on'],
            'end year beyond any sane date' => [['ends_on' => '9999-12-31'], 'ends_on'],
        ];
    }

    /**
     * @param array<string, mixed> $override Invalid fields.
     */
    #[DataProvider('invalidData')]
    public function testInvalidDataIsAFieldErrorAndNothingIsStored(array $override, string $field): void
    {
        $this->actAsSuperAdministrator();

        $occupancy = $this->create($this->payload($override));

        $this->assertArrayHasKey($field, $occupancy->getErrors());
        $this->assertSame(0, $this->storedCount());
    }

    public function testAnEndDateAfterTheStartIsAccepted(): void
    {
        $this->actAsSuperAdministrator();

        $occupancy = $this->create($this->payload(['role' => 'tenant', 'ends_on' => '2026-01-02']));

        $this->assertSame([], $occupancy->getErrors());
    }

    // --- what the database refuses ----------------------------------------------------------------------------

    public function testAUnitOfAnotherDevelopmentIsOneGenericError(): void
    {
        $this->actAsSuperAdministrator();

        $foreignUnit = $this->create($this->payload(), $this->unitB);
        $missingUnit = $this->create($this->payload(), 999999);

        $this->assertSame(['unit_id'], array_keys($foreignUnit->getErrors()));
        $this->assertSame($missingUnit->getErrors(), $foreignUnit->getErrors());
    }

    public function testAMissingPersonAndAPersonOfAnotherDevelopmentFailIdentically(): void
    {
        $this->actAsSuperAdministrator();

        $foreign = $this->create($this->payload(['person_id' => $this->onlyB]));
        $missing = $this->create($this->payload(['person_id' => 999999]));

        $this->assertSame(['person_id'], array_keys($foreign->getErrors()));
        $this->assertSame(['_existsIn'], array_keys($foreign->getError('person_id')));
        $this->assertSame($missing->getErrors(), $foreign->getErrors());
        $this->assertSame(0, $this->storedCount());
    }

    public function testTheSamePersonCannotHoldOverlappingPeriodsOfOneRole(): void
    {
        $this->seed($this->ana, 'owner', '2026-01-01', '2026-06-01');
        $this->actAsSuperAdministrator();

        $overlap = $this->create($this->payload(['starts_on' => '2026-05-01', 'is_primary' => false]));
        $adjacent = $this->create($this->payload(['starts_on' => '2026-06-01', 'is_primary' => false]));

        $this->assertSame(['starts_on'], array_keys($overlap->getErrors()));
        $this->assertSame(['_exclusion'], array_keys($overlap->getError('starts_on')));
        $this->assertSame([], $adjacent->getErrors());
    }

    public function testASecondPrimaryOfTheSameRoleIsRefusedButCoOwnersAndOtherRolesAreNot(): void
    {
        $this->seed($this->ana, 'owner', '2026-01-01');
        $this->actAsSuperAdministrator();

        $second = $this->create($this->payload(['person_id' => $this->beto]));
        $coOwner = $this->create($this->payload(['person_id' => $this->beto, 'is_primary' => false]));
        $tenant = $this->create($this->payload(['person_id' => $this->beto, 'role' => 'tenant']));

        $this->assertSame(['is_primary'], array_keys($second->getErrors()));
        $this->assertSame([], $coOwner->getErrors());
        $this->assertSame([], $tenant->getErrors());
    }

    public function testASaveScopeThatDoesNotReachTheDevelopmentIsAViolationAndStoresNothing(): void
    {
        $this->actAsSuperAdministrator();
        $occupancy = $this->occupancies->newEntity($this->payload());
        $occupancy->unit_id = $this->unitA;

        try {
            $this->occupancies->save($occupancy, [
                'developmentScope' => DevelopmentScope::only([$this->devB]),
                'developmentId' => $this->devA,
            ]);
            $this->fail('Expected a violation.');
        } catch (DevelopmentScopeViolation) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->storedCount());
    }

    public function testAnArchivedDevelopmentTakesNoOccupancyNotEvenFromTheSuperAdministrator(): void
    {
        $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$this->devA]);
        $this->actAsSuperAdministrator();

        $occupancy = $this->create($this->payload());

        $this->assertArrayHasKey('development_id', $occupancy->getErrors());
        $this->assertSame(0, $this->storedCount());
    }

    public function testADatabaseRefusalOfTheActorIsAScopeViolation(): void
    {
        // The application scope says yes; row-level security does not (an accountant holds no `occupancies.manage`).
        $user = $this->createUser('ann');
        $this->assignRole($user, 'accountant', $this->devA);
        $this->actAs($user);

        $this->expectException(DevelopmentScopeViolation::class);

        $this->create($this->payload());
    }

    // --- ending ----------------------------------------------------------------------------------------------

    public function testEndingSetsTheEndDateAndNothingElse(): void
    {
        $id = $this->seed($this->ana, 'tenant', '2026-01-01');
        $this->actAsSuperAdministrator();
        $scope = DevelopmentScope::only([$this->devA]);
        $occupancy = $this->read($id);

        $occupancy->ends_on = new Date('2026-09-01');
        $this->occupancies->save($occupancy, ['developmentScope' => $scope]);

        $this->assertSame([], $occupancy->getErrors());
        $this->commitSession();
        $row = $this->db()->execute('SELECT role, is_primary, starts_on, ends_on FROM occupancies WHERE id = ?', [$id])->fetch('assoc');
        $this->assertSame(['tenant', true, '2026-01-01', '2026-09-01'], [$row['role'], (bool)$row['is_primary'], $row['starts_on'], $row['ends_on']]);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function otherEdits(): array
    {
        return [
            'role' => ['role', 'owner'],
            'primary flag' => ['is_primary', false],
            'person' => ['person_id', 999],
            'start' => ['starts_on', '2025-01-01'],
            'unit' => ['unit_id', 999],
        ];
    }

    #[DataProvider('otherEdits')]
    public function testNoOtherFieldOfAnExistingOccupancyIsChanged(string $field, mixed $value): void
    {
        $id = $this->seed($this->ana, 'tenant', '2026-01-01');
        $this->actAsSuperAdministrator();
        $scope = DevelopmentScope::only([$this->devA]);
        $occupancy = $this->read($id);
        $occupancy->set($field, $value);

        try {
            $this->occupancies->save($occupancy, ['developmentScope' => $scope]);
            $this->fail('Expected a LogicException.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        $this->commitSession();
        $row = $this->db()->execute('SELECT role, is_primary, person_id, starts_on, ends_on FROM occupancies WHERE id = ?', [$id])->fetch('assoc');
        $this->assertSame(
            ['tenant', true, $this->ana, '2026-01-01', null],
            [$row['role'], (bool)$row['is_primary'], (int)$row['person_id'], $row['starts_on'], $row['ends_on']],
        );
    }

    public function testAnEndSetMeanwhileByAnotherSessionIsAFieldErrorNotAnException(): void
    {
        $id = $this->seed($this->ana, 'tenant', '2026-01-01');
        $this->actAsSuperAdministrator();
        $occupancy = $this->read($id);
        // Somebody else ended it after this session read it: the end is set once, the database says so.
        $this->db()->execute("UPDATE occupancies SET ends_on = '2026-03-01' WHERE id = ?", [$id]);

        $occupancy->ends_on = new Date('2026-09-01');
        $saved = $this->occupancies->save($occupancy, ['developmentScope' => DevelopmentScope::only([$this->devA])]);

        $this->assertFalse($saved);
        $this->assertSame(['_ended'], array_keys($occupancy->getError('ends_on')));
        $this->commitSession();
        $this->assertSame('2026-03-01', $this->db()->execute('SELECT ends_on FROM occupancies WHERE id = ?', [$id])->fetch()[0]);
    }

    public function testTheDatabasePeriodCheckIsThePeriodErrorNotTheAlreadyEndedOne(): void
    {
        $id = $this->seed($this->ana, 'tenant', '2026-01-01');
        $this->actAsSuperAdministrator();
        $occupancy = $this->read($id);

        // Rules skipped on purpose, so that the database check is the one that answers.
        $occupancy->ends_on = new Date('2026-01-01');
        $saved = $this->occupancies->save(
            $occupancy,
            ['developmentScope' => DevelopmentScope::only([$this->devA]), 'checkRules' => false],
        );

        $this->assertFalse($saved);
        $this->assertSame(['_period'], array_keys($occupancy->getError('ends_on')));
    }

    public function testANewRowThatReachesThePeriodCheckIsAFieldErrorNotAServerError(): void
    {
        $this->actAsSuperAdministrator();
        $occupancy = $this->occupancies->newEntity($this->payload(['ends_on' => '2026-01-01']));
        $occupancy->unit_id = $this->unitA;

        // Rules skipped on purpose, so that the database check is the one that answers.
        $saved = $this->occupancies->save($occupancy, $this->saveInA() + ['checkRules' => false]);

        $this->assertFalse($saved);
        $this->assertSame(['_period'], array_keys($occupancy->getError('ends_on')));
    }

    public function testAnEndDateNotAfterTheStartIsAFieldError(): void
    {
        $id = $this->seed($this->ana, 'tenant', '2026-01-01');
        $this->actAsSuperAdministrator();
        $scope = DevelopmentScope::only([$this->devA]);
        $occupancy = $this->read($id);

        $occupancy->ends_on = new Date('2026-01-01');
        $this->occupancies->save($occupancy, ['developmentScope' => $scope]);

        $this->assertArrayHasKey('ends_on', $occupancy->getErrors());
    }
}

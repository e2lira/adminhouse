<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Authorization\DevelopmentScope;
use App\Model\Entity\Occupancy;
use App\Model\Entity\Unit;
use App\Model\Exception\DevelopmentScopeViolation;
use App\Model\Exception\MissingDevelopmentScopeException;
use App\Model\Table\UnitPayerChangesTable;
use App\Model\Table\UnitsTable;
use App\Test\Support\DatabaseTestCase;
use Cake\I18n\Date;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The payer of a unit: who is without one (`findWithoutPayer`), how it is changed (`setPayer`, through the definer
 * function only) and its read-only history (`UnitPayerChangesTable`). Spec occupancies: "Responsible payer" and
 * "Payer change history"; spec units: "Units without a payer"; design AD11, A5, A6.
 */
class UnitPayerTableTest extends DatabaseTestCase
{
    private UnitsTable $units;
    private UnitPayerChangesTable $history;
    private int $devA;
    private int $devB;
    private int $unitA;
    private int $unitB;
    private int $ana;
    private int $beto;
    private ?int $root = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->clear();
        $this->units = $this->getTableLocator()->get('Units');
        $this->history = $this->getTableLocator()->get('UnitPayerChanges');
        $this->devA = $this->createDevelopment('Norte');
        $this->devB = $this->createDevelopment('Sur');
        $this->unitA = $this->seedUnit($this->devA, null, '101');
        $this->unitB = $this->seedUnit($this->devB, null, '201');
        $this->ana = $this->createPerson('Ana', [$this->devA, $this->devB]);
        $this->beto = $this->createPerson('Beto', [$this->devA]);
    }

    protected function tearDown(): void
    {
        $this->getTableLocator()->clear();
        parent::tearDown();
    }

    private function actAsSuperAdministrator(): int
    {
        if ($this->root === null) {
            $this->root = $this->createUser('root');
            $this->assignRole($this->root, 'super_administrator', null);
        }
        $this->actAs($this->root);

        return $this->root;
    }

    private function actAsRole(string $role, ?int $development = null): int
    {
        $user = $this->createUser('ann');
        $this->assignRole($user, $role, $development ?? $this->devA);
        $this->actAs($user);

        return $user;
    }

    private function occupy(
        int $unit,
        int $person,
        string $role,
        string $starts,
        ?string $ends = null,
        bool $primary = true,
        ?int $development = null,
    ): void {
        $this->db()->execute(
            'INSERT INTO occupancies (development_id, unit_id, person_id, role, is_primary, starts_on, ends_on, created, modified)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$development ?? $this->devA, $unit, $person, $role, $primary, $starts, $ends],
            ['integer', 'integer', 'integer', 'string', 'boolean', 'string', 'string'],
        );
    }

    /**
     * Change a payer through the function, as the super-administrator of the open session.
     */
    private function setPayerOf(int $unit, string $payer): void
    {
        $this->appDb()->execute('SELECT public.unit_set_payer(?, ?)', [$unit, $payer])->fetchAll();
    }

    /**
     * @param \App\Authorization\DevelopmentScope $occupancyScope Where occupancies are readable.
     * @param string $on Day to ask about.
     * @return list<string> Numbers of the flagged units, sorted.
     */
    private function withoutPayer(DevelopmentScope $occupancyScope, string $on = '2026-06-15'): array
    {
        $numbers = $this->units
            ->find('withoutPayer', occupancyScope: $occupancyScope, on: new Date($on), developmentScope: DevelopmentScope::all())
            ->all()->extract('number')->toList();
        sort($numbers);

        return $numbers;
    }

    // --- findWithoutPayer ----------------------------------------------------------------------------------------

    public function testAUnitWithNoOccupancyIsWithoutPayer(): void
    {
        $this->actAsSuperAdministrator();

        $this->assertSame(['101', '201'], $this->withoutPayer(DevelopmentScope::all()));
    }

    public function testACurrentPrimaryOwnerIsThePayerOfAnOwnerPayerUnit(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', '2020-01-01');
        $this->actAsSuperAdministrator();

        $this->assertSame(['201'], $this->withoutPayer(DevelopmentScope::all()));
    }

    public function testATenantPayerUnitNeedsACurrentPrimaryTenant(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', '2020-01-01');
        $this->actAsSuperAdministrator();
        $this->setPayerOf($this->unitA, 'tenant');
        $this->assertSame(['101', '201'], $this->withoutPayer(DevelopmentScope::all()));

        $this->commitSession();
        $this->occupy($this->unitA, $this->beto, 'tenant', '2026-03-01');
        $this->actAsSuperAdministrator();

        $this->assertSame(['201'], $this->withoutPayer(DevelopmentScope::all()));
    }

    /**
     * @return array<string, array{string, string|null, bool, string}> Start, end, primary, day: the unit is flagged.
     */
    public static function notPayers(): array
    {
        return [
            'not primary' => ['2020-01-01', null, false, '2026-06-15'],
            'ended before' => ['2020-01-01', '2026-06-01', true, '2026-06-15'],
            'ends on the day (end excluded)' => ['2020-01-01', '2026-06-15', true, '2026-06-15'],
            'not started yet' => ['2026-06-16', null, true, '2026-06-15'],
        ];
    }

    #[DataProvider('notPayers')]
    public function testOnlyACurrentPrimaryOccupancyIsAPayer(string $starts, ?string $ends, bool $primary, string $day): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', $starts, $ends, $primary);
        $this->actAsSuperAdministrator();

        $this->assertContains('101', $this->withoutPayer(DevelopmentScope::all(), $day));
    }

    public function testTheStartDayIsAlreadyCurrent(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', '2026-06-15');
        $this->actAsSuperAdministrator();

        $this->assertNotContains('101', $this->withoutPayer(DevelopmentScope::all(), '2026-06-15'));
    }

    public function testAnInactiveUnitIsNeverListed(): void
    {
        $this->db()->execute('UPDATE units SET is_active = false WHERE id = ?', [$this->unitA]);
        $this->actAsSuperAdministrator();

        $this->assertSame(['201'], $this->withoutPayer(DevelopmentScope::all()));
    }

    public function testAnOccupancyOfAnotherDevelopmentNeverMakesAUnitPaid(): void
    {
        // Same person, same role, other development: the correlation is on the development and on the unit.
        $this->occupy($this->unitB, $this->ana, 'owner', '2020-01-01', development: $this->devB);
        $this->actAsSuperAdministrator();

        $this->assertSame(['101'], $this->withoutPayer(DevelopmentScope::all()));
    }

    public function testNoFlagIsRaisedWhereOccupanciesCannotBeRead(): void
    {
        // The scope is where the actor reads occupancies: a unit outside it is never reported, so reading none never
        // looks like having none. (The scope is also the filter, so this pins the empty and narrowed cases.)
        $this->occupy($this->unitA, $this->ana, 'owner', '2020-01-01');
        $this->actAsSuperAdministrator();

        $this->assertSame([], $this->withoutPayer(DevelopmentScope::none()));
        $this->assertSame(['201'], $this->withoutPayer(DevelopmentScope::only([$this->devB])));
        $this->assertSame(['101'], $this->withoutPayer(DevelopmentScope::only([$this->devA]), '2019-01-01'));
    }

    public function testResponsibleIsTheCurrentPrimaryOfThePayerRole(): void
    {
        $owner = new Occupancy(['person_id' => 1, 'role' => 'owner', 'is_primary' => true]);
        $coOwner = new Occupancy(['person_id' => 2, 'role' => 'owner', 'is_primary' => false]);
        $tenant = new Occupancy(['person_id' => 3, 'role' => 'tenant', 'is_primary' => true]);
        $unit = new Unit(['payer' => 'owner']);

        $this->assertSame($owner, $unit->responsibleAmong([$coOwner, $tenant, $owner]));
        $unit->payer = 'tenant';
        $this->assertSame($tenant, $unit->responsibleAmong([$coOwner, $tenant, $owner]));
        $this->assertNull($unit->responsibleAmong([$coOwner, $owner]));
    }

    // --- setPayer --------------------------------------------------------------------------------------------

    private function unit(int $id): Unit
    {
        /** @var \App\Model\Entity\Unit */
        return $this->units->find('all', developmentScope: DevelopmentScope::all())->where(['Units.id' => $id])->firstOrFail();
    }

    public function testDataEntryChangesThePayerAndTheHistoryRecordsIt(): void
    {
        $user = $this->actAsRole('data_entry');

        $changed = $this->units->setPayer($this->unit($this->unitA), 'tenant', DevelopmentScope::only([$this->devA]));

        $this->assertTrue($changed);
        $this->commitSession();
        $this->assertSame('tenant', $this->db()->execute('SELECT payer FROM units WHERE id = ?', [$this->unitA])->fetch()[0]);
        $rows = $this->db()->execute(
            'SELECT payer, changed_by_user_id FROM unit_payer_changes WHERE unit_id = ? ORDER BY id',
            [$this->unitA],
        )->fetchAll('assoc');
        $this->assertSame(['owner', 'tenant'], array_column($rows, 'payer'));
        $this->assertSame($user, (int)$rows[1]['changed_by_user_id']);
    }

    public function testAnInvalidPayerChangesNothing(): void
    {
        $this->actAsRole('data_entry');

        $this->assertFalse($this->units->setPayer($this->unit($this->unitA), 'landlord', DevelopmentScope::only([$this->devA])));

        $this->commitSession();
        $this->assertSame('owner', $this->db()->execute('SELECT payer FROM units WHERE id = ?', [$this->unitA])->fetch()[0]);
    }

    public function testAScopeThatDoesNotReachTheDevelopmentIsAViolation(): void
    {
        $this->actAsRole('data_entry');

        $this->expectException(DevelopmentScopeViolation::class);

        $this->units->setPayer($this->unit($this->unitA), 'tenant', DevelopmentScope::only([$this->devB]));
    }

    public function testAMissingAndAForeignUnitAreTheSameRefusalForALegitimateWriter(): void
    {
        // A data_entry of A passes every application check; only the function tells the units apart, and it does not.
        $this->actAsRole('data_entry');
        $stored = fn(int $id, int $development): Unit => new Unit(
            ['id' => $id, 'development_id' => $development],
            ['markClean' => true, 'markNew' => false],
        );
        $messages = [];
        foreach ([$stored($this->unitB, $this->devA), $stored(999999, $this->devA)] as $unit) {
            try {
                $this->units->setPayer($unit, 'tenant', DevelopmentScope::only([$this->devA]));
                $this->fail('Expected a violation.');
            } catch (DevelopmentScopeViolation $e) {
                $messages[] = get_class($e) . $e->getMessage();
            }
        }

        $this->assertCount(1, array_unique($messages));
        $this->commitSession();
        $this->assertSame(0, (int)$this->db()->execute("SELECT COUNT(*) FROM units WHERE payer = 'tenant'")->fetch()[0]);
    }

    public function testTheDatabaseRefusalOfAnAccountantIsTheSameAnswerForEveryUnit(): void
    {
        // An accountant is let through by a lax scope and refused by the function whatever the unit: one answer.
        $this->actAsRole('accountant');
        $refused = [];
        $stored = fn(int $id, int $development): Unit => new Unit(
            ['id' => $id, 'development_id' => $development],
            ['markClean' => true, 'markNew' => false],
        );
        // Not permitted, of another development and missing: the same answer for a user the function refuses.
        foreach (
            [
            $this->unit($this->unitA),
            $stored($this->unitB, $this->devA),
            $stored(999999, $this->devA),
            ] as $unit
        ) {
            try {
                $this->units->setPayer($unit, 'tenant', DevelopmentScope::all());
                $this->fail('Expected a violation.');
            } catch (DevelopmentScopeViolation $e) {
                $refused[] = get_class($e) . $e->getMessage();
            }
        }

        $this->assertCount(1, array_unique($refused));
        $this->commitSession();
        $this->assertSame(0, (int)$this->db()->execute("SELECT COUNT(*) FROM units WHERE payer = 'tenant'")->fetch()[0]);
    }

    public function testAnArchivedDevelopmentTakesNoPayerChangeNotEvenFromTheSuperAdministrator(): void
    {
        $this->actAsSuperAdministrator();
        $unit = $this->unit($this->unitA);
        $this->endSession();
        $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$this->devA]);
        $this->actAsSuperAdministrator();

        try {
            $this->units->setPayer($unit, 'tenant', DevelopmentScope::all());
            $this->fail('Expected a violation.');
        } catch (DevelopmentScopeViolation) {
            $this->addToAssertionCount(1);
        }

        $this->commitSession();
        $this->assertSame('owner', $this->db()->execute('SELECT payer FROM units WHERE id = ?', [$this->unitA])->fetch()[0]);
    }

    public function testSettingTheCurrentValueAgainAddsNoHistory(): void
    {
        $this->actAsRole('data_entry');

        $this->assertTrue($this->units->setPayer($this->unit($this->unitA), 'owner', DevelopmentScope::only([$this->devA])));

        $this->commitSession();
        $this->assertSame(1, (int)$this->db()->execute('SELECT COUNT(*) FROM unit_payer_changes WHERE unit_id = ?', [$this->unitA])->fetch()[0]);
    }

    // --- history -----------------------------------------------------------------------------------------------

    public function testTheHistoryNeedsAScopeAndShowsTheUnitsChangesNewestFirst(): void
    {
        $otherUnit = $this->seedUnit($this->devA, null, '102');
        $this->actAsSuperAdministrator();
        $this->setPayerOf($this->unitA, 'tenant');
        $this->setPayerOf($otherUnit, 'tenant');
        $this->setPayerOf($this->unitA, 'owner');

        $this->assertSame(
            ['tenant', 'owner'],
            $this->history
                ->find('forUnit', unitId: $otherUnit, developmentScope: DevelopmentScope::only([$this->devA]))
                ->all()->extract('payer')->toList(),
        );
        $payers = $this->history
            ->find('forUnit', unitId: $this->unitA, developmentScope: DevelopmentScope::only([$this->devA]))
            ->all()->extract('payer')->toList();

        $this->assertSame(['owner', 'tenant', 'owner'], $payers);
        $this->assertSame(
            [],
            $this->history->find('forUnit', unitId: $this->unitA, developmentScope: DevelopmentScope::only([$this->devB]))->all()->toList(),
        );
        $this->expectException(MissingDevelopmentScopeException::class);
        $this->history->find('forUnit', unitId: $this->unitA)->all();
    }

    public function testTheHistoryTableIsReadOnly(): void
    {
        $this->actAsSuperAdministrator();
        $row = $this->history->find('all', developmentScope: DevelopmentScope::all())->firstOrFail();

        foreach (
            [
            fn() => $this->history->save($row, ['developmentScope' => DevelopmentScope::all()]),
            fn() => $this->history->delete($row, ['developmentScope' => DevelopmentScope::all()]),
            fn() => $this->history->updateAll(['payer' => 'tenant'], ['id >' => 0]),
            fn() => $this->history->deleteAll(['id >' => 0]),
            ] as $write
        ) {
            try {
                $write();
                $this->fail('Expected a LogicException.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

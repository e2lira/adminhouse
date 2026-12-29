<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Table\DevelopmentsTable;
use App\Test\Support\ComparesResponsesTrait;
use App\Test\Support\DatabaseTestCase;
use App\Test\Support\SignsInTrait;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\ORM\Query\SelectQuery;
use Cake\TestSuite\IntegrationTestTrait;
use DOMNode;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The payer on the unit screens (spec units: "Units without a payer"; spec occupancies: "Responsible payer", "Payer
 * change history", "Who may read and write"; design AD11, A5, A6): the "no payer" flag of the list, the unit page with
 * its occupants and history, and the payer change.
 *
 * The flag depends on reading occupancies, which needs `people.view` as well as `units.view` (design A5): a user who
 * lacks it must see no flag at all, never a false one. No seeded role holds `units.view` without `people.view`, so the
 * tests use a probe role. Layer-1 checks use users that row-level security alone would let through.
 */
class UnitPayerControllerTest extends DatabaseTestCase
{
    use ComparesResponsesTrait;
    use IntegrationTestTrait;
    use SignsInTrait;

    private const FLAG = 'Sin pagador';

    private int $devA;
    private int $devB;
    private int $unitA;
    private int $unitB;
    private int $ana;
    private int $beto;
    private mixed $debugBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->devA = $this->createDevelopment('Residencial Norte');
        $this->devB = $this->createDevelopment('Residencial Sur');
        $this->unitA = $this->seedUnit($this->devA, null, '101');
        $this->unitB = $this->seedUnit($this->devB, null, '201');
        $this->ana = $this->createPerson('Ana Pérez', [$this->devA, $this->devB]);
        $this->beto = $this->createPerson('Beto Ruiz', [$this->devA]);
        $this->debugBefore = Configure::read('debug');
        Configure::write('debug', false);
    }

    protected function tearDown(): void
    {
        Configure::write('debug', $this->debugBefore);
        $this->db()->execute("DELETE FROM role_assignments WHERE role_id IN (SELECT id FROM roles WHERE code LIKE 'probe_%')");
        $this->db()->execute("DELETE FROM roles WHERE code LIKE 'probe_%'");
        parent::tearDown();
    }

    private function base(int|string $development): string
    {
        return '/developments/' . $development . '/units';
    }

    private function signInWith(string $role, bool $readOnly = false): int
    {
        $userId = $this->signInAs('ann');
        $this->assignRole($userId, $role, $this->devA, readOnly: $readOnly);

        return $userId;
    }

    /**
     * @param list<string> $permissions Permissions of a role that exists for this test only.
     * @return int User id, signed in with that role in development A.
     */
    private function signInWithProbe(array $permissions): int
    {
        $this->db()->execute("INSERT INTO roles (code, name) VALUES ('probe_role', 'probe_role')");
        foreach ($permissions as $permission) {
            $this->db()->execute(
                "INSERT INTO role_permissions (role_id, permission_id)
                 SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'probe_role' AND p.code = ?",
                [$permission],
            );
        }
        $userId = $this->signInAs('probe_user');
        $this->assignRole($userId, 'probe_role', $this->devA);

        return $userId;
    }

    private function occupy(
        int $unit,
        int $person,
        string $role = 'owner',
        string $starts = '2020-01-01',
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

    private function payerOf(int $unit): string
    {
        return (string)$this->db()->execute('SELECT payer FROM units WHERE id = ?', [$unit])->fetch()[0];
    }

    private function historyOf(int $unit): int
    {
        return (int)$this->db()->execute('SELECT COUNT(*) FROM unit_payer_changes WHERE unit_id = ?', [$unit])->fetch()[0];
    }

    private function flags(): int
    {
        return count($this->htmlNodes('//*[@data-no-payer]'));
    }

    // --- the flag on the list ------------------------------------------------------------------------------------

    public function testAUnitWithNoOccupancyIsFlaggedAndOneWithAPrimaryOwnerIsNot(): void
    {
        $paid = $this->seedUnit($this->devA, null, '102');
        $this->occupy($paid, $this->ana);
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA));

        $this->assertResponseOk();
        $this->assertSame(1, $this->flags());
        $this->assertMatchesRegularExpression('#101.*?' . self::FLAG . '.*?102#s', (string)$this->_response->getBody());
    }

    public function testAUnitWhosePayerIsTheTenantNeedsAPrimaryTenant(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner');
        $this->signInWith('administrator');
        $this->enableCsrfToken();
        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);

        $this->get($this->base($this->devA));
        $this->assertSame(1, $this->flags(), 'a tenant payer with no primary tenant');

        $this->occupy($this->unitA, $this->beto, 'tenant', '2020-01-01');
        $this->get($this->base($this->devA));
        $this->assertSame(0, $this->flags(), 'a current primary tenant');
    }

    /**
     * @return array<string, array{string, string|null, bool}> Start, end, primary: the unit stays flagged.
     */
    public static function notPayers(): array
    {
        return [
            'not primary' => ['2020-01-01', null, false],
            'ended' => ['2020-01-01', '2021-01-01', true],
            'not started yet' => ['2999-01-01', null, true],
        ];
    }

    #[DataProvider('notPayers')]
    public function testOnlyACurrentPrimaryOccupancyStopsTheFlag(string $starts, ?string $ends, bool $primary): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', $starts, $ends, $primary);
        $this->signInWith('accountant');

        $this->get($this->base($this->devA));

        $this->assertSame(1, $this->flags());
    }

    public function testAnInactiveUnitIsNotFlagged(): void
    {
        $this->db()->execute('UPDATE units SET is_active = false WHERE id = ?', [$this->unitA]);
        $this->signInWith('accountant');

        $this->get($this->base($this->devA));

        $this->assertResponseOk();
        $this->assertResponseContains('Inactiva');
        $this->assertSame(0, $this->flags());
    }

    public function testThePageOfAnInactiveUnitShowsNoFlag(): void
    {
        $this->signInWith('accountant');
        $this->get($this->base($this->devA) . '/' . $this->unitA);
        // The control: the same unit, still active, is flagged.
        $this->assertSame(1, $this->flags());

        $this->db()->execute('UPDATE units SET is_active = false WHERE id = ?', [$this->unitA]);
        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertResponseOk();
        $this->assertResponseContains('Inactiva');
        $this->assertSame(0, $this->flags());
    }

    public function testAUserWhoCannotReadOccupanciesSeesNoFlagAtAll(): void
    {
        // Unit 101 has a current owner and 102 has none, but this user reads no occupancy: no flag, true or false.
        $this->occupy($this->unitA, $this->ana);
        $this->seedUnit($this->devA, null, '102');
        $this->signInWithProbe(['units.view']);

        $this->get($this->base($this->devA));

        $this->assertResponseOk();
        $this->assertCount(1, $this->unitsShown('101'));
        $this->assertCount(1, $this->unitsShown('102'));
        $this->assertSame(0, $this->flags());
        $this->assertResponseNotContains('Pagador');
    }

    public function testAUserWhoReadsPeopleButNotUnitsIsRefusedTheList(): void
    {
        $this->signInWithProbe(['people.view']);

        $this->get($this->base($this->devA));

        $this->assertResponseCode(403);
    }

    public function testTheFlagsOfTheUrlDevelopmentOnlyAreComputedForAUserOfBoth(): void
    {
        $user = $this->signInWith('administrator');
        $this->assignRole($user, 'administrator', $this->devB);
        $this->occupy($this->unitB, $this->ana, 'owner', '2020-01-01', null, true, $this->devB);

        $this->get($this->base($this->devA));
        $this->assertSame(1, $this->flags());
        $this->assertCount(0, $this->unitsShown('201'));
        $this->get($this->base($this->devB));
        $this->assertSame(0, $this->flags());
    }

    // --- the unit page -------------------------------------------------------------------------------------------

    public function testTheUnitPageShowsThePayerTheResponsiblePersonTheOccupantsAndTheHistory(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner');
        $this->occupy($this->unitA, $this->beto, 'tenant', '2021-01-01', '2022-01-01');
        $this->occupy($this->unitB, $this->ana, 'owner', '2020-01-01', null, true, $this->devB);
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertResponseOk();
        $this->assertResponseContains('Propietario');
        $this->assertResponseContains('Responsable: Ana Pérez');
        $this->assertResponseContains('Beto Ruiz');
        $this->assertResponseContains('2022-01-01');
        $this->assertResponseContains('Historial del pagador');
        $this->assertResponseContains('Cambiar pagador');
        $this->assertResponseContains('Agregar ocupante');
        $this->assertSame(0, $this->flags());
        // Only the open occupancy can be ended.
        $this->assertCount(1, $this->htmlNodes('//form[@data-end-form]'));
    }

    public function testAUnitWithoutAPayerSaysSoOnItsPage(): void
    {
        $this->signInWith('accountant');

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertResponseOk();
        $this->assertSame(1, $this->flags());
        $this->assertResponseNotContains('Cambiar pagador');
        $this->assertResponseNotContains('Agregar ocupante');
    }

    public function testAUserWhoCannotReadOccupanciesSeesNoOccupantAndNoResponsiblePerson(): void
    {
        $this->occupy($this->unitA, $this->ana);
        $this->signInWithProbe(['units.view']);

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertResponseOk();
        $this->assertResponseContains('Propietario');
        $this->assertResponseContains('Historial del pagador');
        $this->assertResponseContains('data-payer-change="owner"');
        $this->assertResponseNotContains('Ana Pérez');
        $this->assertResponseNotContains('Ocupantes');
        $this->assertResponseNotContains('Responsable');
        $this->assertSame(0, $this->flags());
    }

    public function testTheOccupantsOfTheStoredPeopleAreEscaped(): void
    {
        $this->db()->execute("UPDATE people SET name = '<script>x</script>' WHERE id = ?", [$this->ana]);
        $this->occupy($this->unitA, $this->ana);
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertResponseNotContains('<script>x</script>');
        $this->assertResponseContains('&lt;script&gt;x&lt;/script&gt;');
    }

    // --- changing the payer --------------------------------------------------------------------------------------

    /**
     * @return array<string, array{string, bool, bool}> Role, read-only flag, whether it may change the payer.
     */
    public static function actors(): array
    {
        return [
            'administrator' => ['administrator', false, true],
            'data_entry' => ['data_entry', false, true],
            'accountant' => ['accountant', false, false],
            'supervisor' => ['supervisor', false, false],
            'resident' => ['resident', false, false],
            'read-only administrator' => ['administrator', true, false],
            'read-only data_entry' => ['data_entry', true, false],
        ];
    }

    #[DataProvider('actors')]
    public function testOnlyWritersChangeThePayerAndTheHistoryRecordsTheActingUser(string $role, bool $readOnly, bool $canWrite): void
    {
        $user = $this->signInWith($role, $readOnly);
        $this->enableCsrfToken();

        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);

        if ($canWrite) {
            $this->assertRedirect($this->base($this->devA) . '/' . $this->unitA);
            $this->assertFlashMessage('Pagador actualizado.');
            $this->assertSame('tenant', $this->payerOf($this->unitA));
            $changes = $this->db()->execute(
                'SELECT payer, changed_by_user_id FROM unit_payer_changes WHERE unit_id = ? ORDER BY id',
                [$this->unitA],
            )->fetchAll('assoc');
            $this->assertSame(['owner', 'tenant'], array_column($changes, 'payer'));
            $this->assertSame($user, (int)$changes[1]['changed_by_user_id']);
        } else {
            $this->assertResponseCode(403);
            $this->assertSame('owner', $this->payerOf($this->unitA));
            $this->assertSame(1, $this->historyOf($this->unitA));
        }
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function invalidPayers(): array
    {
        return [
            'unknown role' => [['payer' => 'landlord']],
            'empty' => [['payer' => '']],
            'missing' => [[]],
            'upper case' => [['payer' => 'TENANT']],
            'list' => [['payer' => ['tenant']]],
        ];
    }

    /**
     * @param array<string, mixed> $data Request data.
     */
    #[DataProvider('invalidPayers')]
    public function testAnInvalidPayerChangesNothing(array $data): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', $data);

        $this->assertRedirect($this->base($this->devA) . '/' . $this->unitA);
        $this->assertFlashMessage('Elige un pagador válido: propietario o inquilino.');
        $this->assertSame('owner', $this->payerOf($this->unitA));
        $this->assertSame(1, $this->historyOf($this->unitA));
    }

    public function testSettingTheCurrentPayerAgainAddsNoHistory(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'owner']);

        $this->assertFlashMessage('Pagador actualizado.');
        $this->assertSame(1, $this->historyOf($this->unitA));
    }

    public function testAForeignOrMissingUnitAnswersTheSame404EvenForAUserOfBoth(): void
    {
        $user = $this->signInWith('administrator');
        $this->assignRole($user, 'administrator', $this->devB);
        $this->enableCsrfToken();

        $this->post($this->base($this->devA) . '/' . $this->unitB . '/payer', ['payer' => 'tenant']);
        $viaOtherDevelopment = $this->outcome();
        $this->post($this->base($this->devA) . '/' . ($this->unitB + 1000) . '/payer', ['payer' => 'tenant']);
        $missing = $this->outcome();
        $this->post($this->base($this->devB) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);
        $ownViaForeignPath = $this->outcome();

        $this->assertSame(404, $viaOtherDevelopment[0]);
        $this->assertSame($missing, $viaOtherDevelopment);
        $this->assertSame($missing, $ownViaForeignPath);
        $this->assertSame('owner', $this->payerOf($this->unitB));
        $this->assertSame('owner', $this->payerOf($this->unitA));
    }

    public function testAWriterOfOneDevelopmentWhoOnlyReadsAnotherCannotChangeThePayerThere(): void
    {
        $user = $this->signInWith('data_entry');
        $this->assignRole($user, 'accountant', $this->devB);
        $this->enableCsrfToken();

        $this->post($this->base($this->devB) . '/' . $this->unitB . '/payer', ['payer' => 'tenant']);

        $this->assertResponseCode(403);
        $this->assertSame('owner', $this->payerOf($this->unitB));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function archivedActors(): array
    {
        return ['administrator' => ['administrator'], 'data_entry' => ['data_entry'], 'super_administrator' => ['super_administrator']];
    }

    #[DataProvider('archivedActors')]
    public function testAnArchivedDevelopmentTakesNoPayerChangeNotEvenFromTheSuperAdministrator(string $role): void
    {
        $user = $this->signInAs('ann');
        $this->assignRole($user, $role, $role === 'super_administrator' ? null : $this->devA);
        $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$this->devA]);
        $this->enableCsrfToken();

        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);

        $this->assertResponseCode(403);
        $this->assertSame('owner', $this->payerOf($this->unitA));
        $this->assertSame(1, $this->historyOf($this->unitA));
    }

    public function testThePayerRouteAcceptsPostOnly(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->get($this->base($this->devA) . '/' . $this->unitA . '/payer');
        $this->assertResponseCode(404);
        $this->delete($this->base($this->devA) . '/' . $this->unitA . '/payer');
        $this->assertResponseCode(404);
        $this->assertSame('owner', $this->payerOf($this->unitA));
    }

    public function testTheResidentIsRefusedThePayerChangeAndTheUnitPage(): void
    {
        $this->signInWith('resident');
        $this->enableCsrfToken();

        $this->get($this->base($this->devA) . '/' . $this->unitA);
        $this->assertResponseCode(403);
        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);
        $this->assertResponseCode(403);
    }

    // --- review round 1 ------------------------------------------------------------------------------------------

    /**
     * @return array<int, string> The ids of the people named as responsible on the page.
     */
    private function responsibles(): array
    {
        return array_map(fn(DOMNode $node): string => (string)$node->attributes->getNamedItem('data-responsible')->nodeValue, $this->htmlNodes('//*[@data-responsible]'));
    }

    public function testAPayerWhoseOnlyOwnerEndedHasNoResponsiblePersonAndIsFlagged(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', '2020-01-01', '2021-01-01');
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertSame([], $this->responsibles());
        $this->assertSame(1, $this->flags());
    }

    public function testTheCurrentPrimaryOwnerIsTheResponsibleOneNotTheEndedOne(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', '2020-01-01', '2021-01-01');
        $this->occupy($this->unitA, $this->beto, 'owner', '2021-01-01');
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertSame([(string)$this->beto], $this->responsibles());
        $this->assertSame(0, $this->flags());
    }

    public function testATenantPayerNamesThePrimaryTenantNotThePrimaryOwner(): void
    {
        $this->occupy($this->unitA, $this->ana, 'owner', '2021-01-01');
        $this->occupy($this->unitA, $this->beto, 'tenant', '2020-01-01');
        $this->db()->execute("UPDATE units SET payer = 'tenant' WHERE id = ?", [$this->unitA]);
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $this->assertSame([(string)$this->beto], $this->responsibles());
    }

    public function testThePageListsTheChangesOfThisUnitNewestFirstAndNoneOfAnotherUnit(): void
    {
        $other = $this->seedUnit($this->devA, null, '102');
        $this->db()->execute("UPDATE units SET payer = 'tenant' WHERE id = ?", [$other]);
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);

        $this->get($this->base($this->devA) . '/' . $this->unitA);

        $payers = array_map(
            fn(DOMNode $row): string => (string)$row->attributes->getNamedItem('data-payer-change')->nodeValue,
            $this->htmlNodes('//tr[@data-payer-change]'),
        );
        $this->assertSame(['tenant', 'owner'], $payers);
    }

    public function testADevelopmentArchivedAfterThePolicyCheckIsOneNeutralMessageAndNothingChanges(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $listener = function (EventInterface $event, SelectQuery $query): void {
            // The locked read of the development that `setPayer` makes (the only one with an epilog).
            if ($event->getSubject() instanceof DevelopmentsTable && $query->clause('epilog') !== null) {
                $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$this->devA]);
            }
        };
        EventManager::instance()->on('Model.beforeFind', ['priority' => 100], $listener);

        try {
            $this->post($this->base($this->devA) . '/' . $this->unitA . '/payer', ['payer' => 'tenant']);
        } finally {
            EventManager::instance()->off('Model.beforeFind', $listener);
        }

        $this->assertRedirect($this->base($this->devA) . '/' . $this->unitA);
        $this->assertFlashMessage('No se pudo cambiar el pagador de esta unidad.');
        $this->assertSame('owner', $this->payerOf($this->unitA));
        $this->assertSame(1, $this->historyOf($this->unitA));
    }
}

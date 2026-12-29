<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Table\OccupanciesTable;
use App\Test\Support\ComparesResponsesTrait;
use App\Test\Support\DatabaseTestCase;
use App\Test\Support\SignsInTrait;
use ArrayObject;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\TestSuite\IntegrationTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The screens that create and end occupancies of a unit (spec occupancies: "Occupancy records", "Person linked to the
 * development", "No overlapping occupancies", "One primary owner and one primary tenant", "History is kept", "Who may
 * read and write", "No resident login lifecycle"; design AD9, A5, D7).
 *
 * Every test signs in as a real role so that row-level security answers too; the checks that must hold because of
 * layer 1 (the scope the controller resolves, the development of the URL) use users that row-level security alone would
 * let through (the same user in both developments).
 */
class OccupanciesControllerTest extends DatabaseTestCase
{
    use ComparesResponsesTrait;
    use IntegrationTestTrait;
    use SignsInTrait;

    private const NOT_VALID_PERSON = 'La persona elegida no es válida para este desarrollo.';

    private int $devA;
    private int $devB;
    private int $unitA;
    private int $unitB;
    private int $ana;
    private int $beto;
    private int $onlyB;
    private mixed $debugBefore = null;
    /**
     * @var list<callable>
     */
    private array $listeners = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->devA = $this->createDevelopment('Residencial Norte');
        $this->devB = $this->createDevelopment('Residencial Sur');
        $this->unitA = $this->seedUnit($this->devA, null, '101');
        $this->unitB = $this->seedUnit($this->devB, null, '201');
        $this->ana = $this->createPerson('Ana Pérez', [$this->devA]);
        $this->beto = $this->createPerson('Beto Ruiz', [$this->devA]);
        $this->onlyB = $this->createPerson('Solo Sur', [$this->devB]);
        $this->debugBefore = Configure::read('debug');
        Configure::write('debug', false);
    }

    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            EventManager::instance()->off('Model.beforeSave', $listener);
        }
        Configure::write('debug', $this->debugBefore);
        parent::tearDown();
    }

    private function base(int|string $development, int|string $unit): string
    {
        return '/developments/' . $development . '/units/' . $unit . '/occupancies';
    }

    /**
     * @return int User id, signed in with the role in development A.
     */
    private function signInWith(string $role, bool $readOnly = false): int
    {
        $userId = $this->signInAs('ann');
        $this->assignRole($userId, $role, $this->devA, readOnly: $readOnly);

        return $userId;
    }

    /**
     * @param array<string, mixed> $overrides Fields to change.
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'person_id' => (string)$this->ana, 'role' => 'owner', 'is_primary' => '1', 'starts_on' => '2026-01-01',
            'ends_on' => '',
        ];
    }

    private function seedOccupancy(
        int $person,
        string $role = 'owner',
        string $starts = '2026-01-01',
        ?string $ends = null,
        bool $primary = true,
        ?int $unit = null,
        ?int $development = null,
    ): int {
        $this->db()->execute(
            'INSERT INTO occupancies (development_id, unit_id, person_id, role, is_primary, starts_on, ends_on, created, modified)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$development ?? $this->devA, $unit ?? $this->unitA, $person, $role, $primary, $starts, $ends],
            ['integer', 'integer', 'integer', 'string', 'boolean', 'string', 'string'],
        );

        return (int)$this->db()->execute('SELECT max(id) FROM occupancies')->fetch()[0];
    }

    private function occupancyCount(): int
    {
        return (int)$this->db()->execute('SELECT COUNT(*) FROM occupancies')->fetch()[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        return (array)$this->db()->execute('SELECT * FROM occupancies WHERE id = ?', [$id])->fetch('assoc');
    }

    /**
     * @return array{int, int, int} Users, role assignments and people: what an occupancy must never create.
     */
    private function identityCounts(): array
    {
        $count = fn(string $table): int => (int)$this->db()->execute('SELECT COUNT(*) FROM ' . $table)->fetch()[0];

        return [$count('users'), $count('role_assignments'), $count('people')];
    }

    private function archive(int $development): void
    {
        $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$development]);
    }

    /**
     * @return array<string, array{string, bool, bool}> Role, read-only flag, whether it may write.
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

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->get($this->base($this->devA, $this->unitA) . '/add');

        $this->assertRedirectContains('/login');
    }

    // --- add ---------------------------------------------------------------------------------------------------

    #[DataProvider('actors')]
    public function testOnlyWritersSeeTheFormAndCreateOccupancies(string $role, bool $readOnly, bool $canWrite): void
    {
        $this->signInWith($role, $readOnly);
        $this->enableCsrfToken();

        $this->get($this->base($this->devA, $this->unitA) . '/add');
        $form = $this->_response->getStatusCode();
        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload());

        if ($canWrite) {
            $this->assertSame(200, $form);
            $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
            $this->assertSame(1, $this->occupancyCount());
        } else {
            $this->assertSame(403, $form);
            $this->assertResponseCode(403);
            $this->assertSame(0, $this->occupancyCount());
        }
    }

    public function testTheFormOffersOnlyThePeopleOfThisDevelopment(): void
    {
        $this->signInWith('data_entry');

        $this->get($this->base($this->devA, $this->unitA) . '/add');

        $this->assertResponseOk();
        $this->assertResponseContains('Ana Pérez');
        $this->assertResponseContains('Beto Ruiz');
        $this->assertResponseNotContains('Solo Sur');
        $this->assertResponseContains('Departamento 101');
    }

    public function testDataEntryCreatesAnOpenEndedOwnerOccupancyAndNoLoginComesWithIt(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $before = $this->identityCounts();

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload());

        $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
        $this->assertFlashMessage('Ocupación registrada.');
        $row = $this->row(1);
        $this->assertSame(
            [$this->devA, $this->unitA, $this->ana, 'owner', true, '2026-01-01', null],
            [(int)$row['development_id'], (int)$row['unit_id'], (int)$row['person_id'], $row['role'], (bool)$row['is_primary'], $row['starts_on'], $row['ends_on']],
        );
        $this->assertSame($before, $this->identityCounts());
    }

    public function testTheUnitAndTheDevelopmentComeFromTheUrlNeverFromTheForm(): void
    {
        $other = $this->seedUnit($this->devA, null, '102');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload([
            'unit_id' => (string)$other, 'development_id' => (string)$this->devB, 'id' => '77',
        ]));

        $row = $this->row(1);
        $this->assertSame([$this->devA, $this->unitA], [(int)$row['development_id'], (int)$row['unit_id']]);
        $this->assertSame(1, $this->occupancyCount());
    }

    public function testAPersonOfAnotherDevelopmentAndAMissingOneGetTheSameAnswer(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload(['person_id' => (string)$this->onlyB]));
        $foreign = $this->outcome();
        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload(['person_id' => '999999']));
        $missing = $this->outcome();

        $this->assertSame(200, $foreign[0]);
        $this->assertStringContainsString(self::NOT_VALID_PERSON, $foreign[1]);
        $this->assertSame($missing, $foreign);
        $this->assertStringNotContainsString('Solo Sur', $foreign[1]);
        $this->assertSame(0, $this->occupancyCount());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'end equal to start' => [['ends_on' => '2026-01-01'], 'La fecha de término debe ser posterior a la de inicio.'],
            'end before start' => [['ends_on' => '2025-06-01'], 'La fecha de término debe ser posterior a la de inicio.'],
            'no start' => [['starts_on' => ''], 'Escribe la fecha de inicio.'],
            'start is not a date' => [['starts_on' => 'mañana'], 'Escribe la fecha de inicio.'],
            'end is not a date' => [['ends_on' => 'pronto'], 'Escribe una fecha de término válida.'],
            'NUL in the start' => [['starts_on' => "2026-01-01\0"], 'Escribe la fecha de inicio.'],
            'start is not UTF-8' => [['starts_on' => "2026-01-\xC3\x28"], 'Escribe la fecha de inicio.'],
            'NUL in the end' => [['ends_on' => "2026-09-01\0"], 'Escribe una fecha de término válida.'],
            'end is not UTF-8' => [['ends_on' => "2026-09-\xC3\x28"], 'Escribe una fecha de término válida.'],
            'no person' => [['person_id' => ''], 'Elige una persona.'],
            'person is not a number' => [['person_id' => 'abc'], 'Elige una persona.'],
            'unknown role' => [['role' => 'guest'], 'Elige si es propietario o inquilino.'],
        ];
    }

    /**
     * @param array<string, string> $input Fields to override.
     */
    #[DataProvider('invalidInputs')]
    public function testInvalidValuesAreFieldErrorsInSpanishAndNothingIsStored(array $input, string $message): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload($input));

        $this->assertResponseOk();
        $this->assertResponseContains($message);
        $this->assertResponseContains('No se pudo guardar la ocupación.');
        $this->assertSame(0, $this->occupancyCount());
    }

    public function testOverlappingPeriodsOfOnePersonAreRefusedButAdjacentOnesAreNot(): void
    {
        $this->seedOccupancy($this->ana, 'tenant', '2026-01-01', '2026-06-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $url = $this->base($this->devA, $this->unitA) . '/add';

        $this->post($url, $this->payload(['role' => 'tenant', 'is_primary' => '0', 'starts_on' => '2026-05-01']));
        $this->assertResponseOk();
        $this->assertResponseContains('Esa persona ya tiene una ocupación con ese rol que se traslapa con el periodo.');
        $this->assertSame(1, $this->occupancyCount());

        $this->post($url, $this->payload(['role' => 'tenant', 'is_primary' => '0', 'starts_on' => '2026-06-01']));
        $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
        $this->assertSame(2, $this->occupancyCount());
    }

    public function testASecondPrimaryOwnerIsRefusedButACoOwnerAndAPrimaryTenantAreNot(): void
    {
        $this->seedOccupancy($this->ana, 'owner', '2026-01-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $url = $this->base($this->devA, $this->unitA) . '/add';

        $this->post($url, $this->payload(['person_id' => (string)$this->beto]));
        $this->assertResponseOk();
        $this->assertResponseContains('La unidad ya tiene un titular principal con ese rol en ese periodo.');
        $this->assertSame(1, $this->occupancyCount());

        $this->post($url, $this->payload(['person_id' => (string)$this->beto, 'is_primary' => '0']));
        $this->assertResponseCode(302);
        $this->post($url, $this->payload(['person_id' => (string)$this->beto, 'role' => 'tenant']));
        $this->assertResponseCode(302);
        $this->assertSame(3, $this->occupancyCount());
    }

    public function testTheFormKeepsWhatWasTypedAndEscapesIt(): void
    {
        $this->db()->execute("UPDATE people SET name = '<b>Ana</b>' WHERE id = ?", [$this->ana]);
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload(['ends_on' => '2025-01-01']));

        $this->assertResponseContains('value="2026-01-01"');
        $this->assertResponseContains('&lt;b&gt;Ana&lt;/b&gt;');
        $this->assertResponseNotContains('<b>Ana</b>');
    }

    // --- scope ---------------------------------------------------------------------------------------------------

    public function testAUnitIsNeverReachedThroughAnotherDevelopmentOfTheSameUser(): void
    {
        $user = $this->signInWith('administrator');
        $this->assignRole($user, 'administrator', $this->devB);
        $this->enableCsrfToken();
        $ended = $this->seedOccupancy($this->onlyB, 'owner', '2026-01-01', null, true, $this->unitB, $this->devB);

        $this->get($this->base($this->devA, $this->unitB) . '/add');
        $this->assertResponseCode(404);
        $this->post($this->base($this->devA, $this->unitB) . '/add', $this->payload());
        $this->assertResponseCode(404);
        $this->post($this->base($this->devA, $this->unitB) . '/' . $ended . '/end', ['ends_on' => '2026-09-01']);
        $this->assertResponseCode(404);
        $this->post($this->base($this->devB, $this->unitA) . '/add', $this->payload());
        $this->assertResponseCode(404);

        $this->assertNull($this->row($ended)['ends_on']);
        $this->assertSame(1, $this->occupancyCount());
        $this->get($this->base($this->devB, $this->unitB) . '/add');
        $this->assertResponseOk();
    }

    public function testAnOccupancyIsLookedUpByItsUnitAndItsDevelopment(): void
    {
        $user = $this->signInWith('administrator');
        $this->assignRole($user, 'administrator', $this->devB);
        $otherUnit = $this->seedUnit($this->devA, null, '102');
        $occupancy = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01', null, true, $otherUnit);
        $this->enableCsrfToken();

        // The occupancy exists and the user may end it, but it belongs to another unit than the one of the URL.
        $this->post($this->base($this->devA, $this->unitA) . '/' . $occupancy . '/end', ['ends_on' => '2026-09-01']);
        $viaOtherUnit = $this->outcome();
        $this->post($this->base($this->devA, $this->unitA) . '/' . ($occupancy + 1000) . '/end', ['ends_on' => '2026-09-01']);
        $missing = $this->outcome();

        $this->assertSame(404, $viaOtherUnit[0]);
        $this->assertSame($missing, $viaOtherUnit);
        $this->assertNull($this->row($occupancy)['ends_on']);
    }

    public function testForeignAndMissingDevelopmentsAndUnitsAnswerTheSame404(): void
    {
        $this->signInWith('administrator');

        $this->get($this->base($this->devB, $this->unitB) . '/add');
        $foreign = $this->outcome();
        $this->get($this->base(999999999, $this->unitA) . '/add');
        $missingDevelopment = $this->outcome();
        $this->get($this->base($this->devA, 999999999) . '/add');
        $missingUnit = $this->outcome();
        $this->get($this->base($this->devA, '99999999999999999999') . '/add');
        $overflow = $this->outcome();

        $this->assertSame(404, $foreign[0]);
        $this->assertSame($foreign, $missingDevelopment);
        $this->assertSame($foreign, $missingUnit);
        $this->assertSame($foreign, $overflow);
    }

    public function testAWriterOfOneDevelopmentWhoOnlyReadsAnotherCannotWriteThere(): void
    {
        $user = $this->signInWith('data_entry');
        $this->assignRole($user, 'accountant', $this->devB);
        $this->enableCsrfToken();

        $this->get($this->base($this->devB, $this->unitB) . '/add');
        $this->assertResponseCode(404);
        $this->post($this->base($this->devB, $this->unitB) . '/add', $this->payload(['person_id' => (string)$this->onlyB]));
        $this->assertResponseCode(404);
        $this->assertSame(0, $this->occupancyCount());
    }

    // --- ending --------------------------------------------------------------------------------------------------

    public function testEndingATenancySetsTheEndDateAndNothingElse(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', [
            'ends_on' => '2026-09-01', 'role' => 'owner', 'is_primary' => '0', 'person_id' => (string)$this->beto,
            'starts_on' => '2020-01-01', 'unit_id' => '999', 'development_id' => (string)$this->devB,
        ]);

        $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
        $this->assertFlashMessage('Ocupación terminada.');
        $row = $this->row($id);
        $this->assertSame(
            ['tenant', true, $this->ana, '2026-01-01', '2026-09-01', $this->unitA, $this->devA],
            [$row['role'], (bool)$row['is_primary'], (int)$row['person_id'], $row['starts_on'], $row['ends_on'], (int)$row['unit_id'], (int)$row['development_id']],
        );
    }

    public function testEndingACurrentOccupancyOnTheBoundaryDayKeepsTheRowInTheHistory(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('administrator');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-01-02']);

        $this->assertSame('2026-01-02', $this->row($id)['ends_on']);
        $this->assertSame(1, $this->occupancyCount());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function badEnds(): array
    {
        return [
            'on the start day' => [['ends_on' => '2026-01-01'], 'La fecha de término debe ser posterior a la de inicio.'],
            'before the start' => [['ends_on' => '2025-01-01'], 'La fecha de término debe ser posterior a la de inicio.'],
            'not a date' => [['ends_on' => 'pronto'], 'Escribe una fecha de término válida.'],
            'impossible date' => [['ends_on' => '2026-02-30'], 'Escribe una fecha de término válida.'],
            'empty' => [['ends_on' => ''], 'Escribe una fecha de término válida.'],
            'NUL byte' => [['ends_on' => "2026-09-01\0"], 'Escribe una fecha de término válida.'],
            'only a NUL byte' => [['ends_on' => "\0"], 'Escribe una fecha de término válida.'],
            'not UTF-8' => [['ends_on' => "2026-09-\xC3\x28"], 'Escribe una fecha de término válida.'],
            'trailing line break' => [['ends_on' => "2026-09-01\n"], 'Escribe una fecha de término válida.'],
            'missing' => [[], 'Escribe una fecha de término válida.'],
        ];
    }

    /**
     * @param array<string, string> $data Request data.
     */
    #[DataProvider('badEnds')]
    public function testAnInvalidEndDateChangesNothing(array $data, string $message): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', $data);

        $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
        $this->assertFlashMessage($message);
        $this->assertNull($this->row($id)['ends_on']);
    }

    public function testAnOccupancyThatAlreadyEndedIsNotEndedAgain(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01', '2026-03-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);

        $this->assertFlashMessage('La ocupación ya terminó.');
        $this->assertSame('2026-03-01', $this->row($id)['ends_on']);
    }

    #[DataProvider('actors')]
    public function testOnlyWritersEndOccupancies(string $role, bool $readOnly, bool $canWrite): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith($role, $readOnly);
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);

        if ($canWrite) {
            $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
            $this->assertSame('2026-09-01', $this->row($id)['ends_on']);
        } else {
            $this->assertResponseCode(403);
            $this->assertNull($this->row($id)['ends_on']);
        }
    }

    public function testThereIsNoRouteToDeleteOrEditAnOccupancy(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('administrator');
        $this->enableCsrfToken();
        $base = $this->base($this->devA, $this->unitA) . '/' . $id;

        foreach (['/delete', '/edit', ''] as $suffix) {
            $this->post($base . $suffix, ['ends_on' => '2026-09-01']);
            $this->assertResponseCode(404);
            $this->delete($base . $suffix);
            $this->assertResponseCode(404);
        }
        $this->get($base . '/end');
        $this->assertResponseCode(404);
        $this->assertSame(1, $this->occupancyCount());
        $this->assertNull($this->row($id)['ends_on']);
    }

    // --- archived developments ---------------------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function archivedActors(): array
    {
        return ['administrator' => ['administrator'], 'data_entry' => ['data_entry'], 'super_administrator' => ['super_administrator']];
    }

    #[DataProvider('archivedActors')]
    public function testAnArchivedDevelopmentTakesNoOccupancyWriteNotEvenFromTheSuperAdministrator(string $role): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $user = $this->signInAs('ann');
        $this->assignRole($user, $role, $role === 'super_administrator' ? null : $this->devA);
        $this->archive($this->devA);
        $this->enableCsrfToken();

        $this->get($this->base($this->devA, $this->unitA) . '/add');
        $this->assertResponseCode(403);
        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload(['person_id' => (string)$this->beto, 'role' => 'tenant', 'is_primary' => '0']));
        $this->assertResponseCode(403);
        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);
        $this->assertResponseCode(403);

        $this->assertSame(1, $this->occupancyCount());
        $this->assertNull($this->row($id)['ends_on']);
    }

    // --- review round 1 ------------------------------------------------------------------------------------------

    public function testTheFormOfOneDevelopmentNeverListsThePeopleOfAnotherOfTheSameUser(): void
    {
        $user = $this->signInWith('administrator');
        $this->assignRole($user, 'administrator', $this->devB);

        $this->get($this->base($this->devA, $this->unitA) . '/add');
        $this->assertResponseOk();
        $this->assertResponseContains('Ana Pérez');
        $this->assertResponseNotContains('Solo Sur');

        $this->get($this->base($this->devB, $this->unitB) . '/add');
        $this->assertResponseContains('Solo Sur');
        $this->assertResponseNotContains('Ana Pérez');
    }

    /**
     * Listen to every occupancy save, after the archived-development guard of the table (priority 10).
     *
     * @param callable(\Cake\Event\EventInterface, \Cake\Datasource\EntityInterface, \ArrayObject): void $callback Listener.
     * @return void
     */
    private function afterGuard(callable $callback): void
    {
        $listener = function (EventInterface $event, EntityInterface $entity, ArrayObject $options) use ($callback): void {
            if ($event->getSubject() instanceof OccupanciesTable) {
                $callback($event, $entity, $options);
            }
        };
        EventManager::instance()->on('Model.beforeSave', ['priority' => 100], $listener);
        $this->listeners[] = $listener;
    }

    public function testWritesAreSavedUnderTheManageScopeNotTheViewScope(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $user = $this->signInWith('data_entry');
        // Reads in B too (both views), so the view scope reaches B while the manage scope never does.
        $this->assignRole($user, 'accountant', $this->devB);
        $this->enableCsrfToken();
        $seen = [];
        $this->afterGuard(function (EventInterface $event, EntityInterface $entity, ArrayObject $options) use (&$seen): void {
            $seen[] = $options['developmentScope'];
        });

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload(['person_id' => (string)$this->beto]));
        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);

        $this->assertCount(2, $seen, 'one save for the create and one for the end');
        foreach ($seen as $scope) {
            $this->assertTrue($scope->allows($this->devA));
            $this->assertFalse($scope->allows($this->devB));
        }
    }

    public function testAnEndIsAlsoCleanOfNewUsersPeopleAndAssignments(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $before = $this->identityCounts();

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);

        $this->assertSame('2026-09-01', $this->row($id)['ends_on']);
        $this->assertSame($before, $this->identityCounts());
    }

    public function testTheSuperAdministratorCreatesAndEndsOccupancies(): void
    {
        $user = $this->signInAs('root');
        $this->assignRole($user, 'super_administrator', null);
        $this->enableCsrfToken();

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload(['role' => 'tenant']));
        $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
        $this->assertSame(1, $this->occupancyCount());

        $this->post($this->base($this->devA, $this->unitA) . '/1/end', ['ends_on' => '2026-09-01']);
        $this->assertFlashMessage('Ocupación terminada.');
        $this->assertSame('2026-09-01', $this->row(1)['ends_on']);
    }

    public function testADevelopmentArchivedAfterTheChecksIsOneNeutralMessageAndNothingIsStored(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $this->afterGuard(function (): void {
            $this->archive($this->devA);
        });

        $this->post($this->base($this->devA, $this->unitA) . '/add', $this->payload());

        $this->assertResponseOk();
        $this->assertResponseContains('El desarrollo no admite cambios en este momento.');
        $this->assertSame(0, $this->occupancyCount());
    }

    public function testAnEndRefusedByTheDatabaseAfterTheChecksChangesNothing(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $this->afterGuard(function (): void {
            $this->archive($this->devA);
        });

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);

        $this->assertRedirect('/developments/' . $this->devA . '/units/' . $this->unitA);
        $this->assertNull($this->row($id)['ends_on']);
    }

    public function testAnEndSetByAnotherSessionMeanwhileIsTheAlreadyEndedMessage(): void
    {
        $id = $this->seedOccupancy($this->ana, 'tenant', '2026-01-01');
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $this->afterGuard(function () use ($id): void {
            $this->db()->execute("UPDATE occupancies SET ends_on = '2026-03-01' WHERE id = ?", [$id]);
        });

        $this->post($this->base($this->devA, $this->unitA) . '/' . $id . '/end', ['ends_on' => '2026-09-01']);

        $this->assertFlashMessage('La ocupación ya terminó.');
        $this->assertSame('2026-03-01', $this->row($id)['ends_on']);
    }

    public function testDatesTheDatabaseCannotStoreAreFieldErrorsNotServerErrors(): void
    {
        $this->signInWith('data_entry');
        $this->enableCsrfToken();
        $url = $this->base($this->devA, $this->unitA) . '/add';

        $this->post($url, $this->payload(['starts_on' => '0000-01-01']));
        $this->assertResponseOk();
        $this->assertResponseContains('Escribe la fecha de inicio.');
        $this->post($url, $this->payload(['ends_on' => '9999-12-31']));
        $this->assertResponseOk();
        $this->assertResponseContains('Escribe una fecha de término válida.');
        $this->assertSame(0, $this->occupancyCount());
    }
}

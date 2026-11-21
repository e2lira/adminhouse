<?php
declare(strict_types=1);

namespace App\Test\TestCase\Policy;

use App\Model\Entity\Occupancy;
use App\Model\Entity\Unit;
use App\Policy\OccupanciesTablePolicy;
use App\Policy\OccupancyPolicy;
use App\Policy\UnitPolicy;
use App\Test\Support\DatabaseTestCase;
use Authentication\Identity;
use Authorization\AuthorizationService;
use Authorization\AuthorizationServiceInterface;
use Authorization\IdentityDecorator;
use Authorization\IdentityInterface;
use Authorization\Policy\OrmResolver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may read and write occupancies and change a payer (spec occupancies: "Who may read and write"; design A5, A6).
 *
 * Reading needs BOTH `units.view` (the screens sit under units) and `people.view` (the database reads occupancies on
 * it only, and an occupancy says who lives where). Writing needs `occupancies.manage` and a development that is not
 * archived, the super-administrator included, and implies the read.
 *
 * The user's session is open while the policy runs, as in a request, so the development is read under row-level
 * security as that user.
 */
class OccupanciesPoliciesTest extends DatabaseTestCase
{
    private int $development;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->clear();
        $this->development = $this->createDevelopment('Norte');
    }

    protected function tearDown(): void
    {
        $this->getTableLocator()->clear();
        $this->db()->execute("DELETE FROM role_assignments WHERE role_id IN (SELECT id FROM roles WHERE code LIKE 'probe_%')");
        $this->db()->execute("DELETE FROM roles WHERE code LIKE 'probe_%'");
        parent::tearDown();
    }

    private function identity(int $userId): IdentityInterface
    {
        return new IdentityDecorator($this->createStub(AuthorizationServiceInterface::class), new Identity(['id' => $userId]));
    }

    /**
     * @param string|null $role Role in the development (`super_administrator` is global); null for no assignment.
     * @param bool $readOnly Whether the assignment is read-only.
     * @return \Authorization\IdentityInterface The user, with a request session open.
     */
    private function userWith(?string $role, bool $readOnly = false): IdentityInterface
    {
        $user = $this->createUser('ann');
        foreach ($role === null ? [] : explode('+', $role) as $code) {
            $this->assignRole($user, $code, $code === 'super_administrator' ? null : $this->development, readOnly: $readOnly);
        }
        $this->actAs($user);

        return $this->identity($user);
    }

    /**
     * @param list<string> $permissions Permission codes of a role that exists for this test only.
     * @return \Authorization\IdentityInterface The user holding that role in the development, session open.
     */
    private function probeUser(array $permissions): IdentityInterface
    {
        $this->db()->execute("INSERT INTO roles (code, name) VALUES ('probe_role', 'probe_role')");
        foreach ($permissions as $permission) {
            $this->db()->execute(
                "INSERT INTO role_permissions (role_id, permission_id)
                 SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'probe_role' AND p.code = ?",
                [$permission],
            );
        }
        $user = $this->createUser('probe_user');
        $this->assignRole($user, 'probe_role', $this->development);
        $this->actAs($user);

        return $this->identity($user);
    }

    private function archive(): void
    {
        $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$this->development]);
    }

    private function occupancy(): Occupancy
    {
        return new Occupancy(['id' => 1, 'development_id' => $this->development]);
    }

    private function unit(): Unit
    {
        return new Unit(['id' => 1, 'development_id' => $this->development]);
    }

    /**
     * @return array<string, array{string|null, bool, bool, bool}> Role, read-only, may read, may write.
     */
    public static function actors(): array
    {
        return [
            'super_administrator' => ['super_administrator', false, true, true],
            'administrator' => ['administrator', false, true, true],
            'data_entry' => ['data_entry', false, true, true],
            'read-only administrator' => ['administrator', true, true, false],
            'accountant' => ['accountant', false, true, false],
            'supervisor' => ['supervisor', false, true, false],
            'resident' => ['resident', false, false, false],
            'guard' => ['guard', false, false, false],
            'read-only super_administrator' => ['super_administrator', true, true, false],
            'resident and data_entry' => ['resident+data_entry', false, true, true],
            'resident and accountant' => ['resident+accountant', false, true, false],
            'no assignment' => [null, false, false, false],
        ];
    }

    #[DataProvider('actors')]
    public function testAnOccupancyIsReadWithBothViewPermissionsAndWrittenWithOccupanciesManage(
        ?string $role,
        bool $readOnly,
        bool $mayRead,
        bool $mayWrite,
    ): void {
        $user = $this->userWith($role, $readOnly);
        $policy = new OccupancyPolicy();

        $this->assertSame($mayRead, $policy->canView($user, $this->occupancy()), 'view');
        $this->assertSame($mayWrite, $policy->canAdd($user, $this->occupancy()), 'add');
        $this->assertSame($mayWrite, $policy->canEnd($user, $this->occupancy()), 'end');
        $this->assertSame($mayWrite, (new UnitPolicy())->canChangePayer($user, $this->unit()), 'payer');
    }

    #[DataProvider('actors')]
    public function testTheTableIsListedAndOfferedForAddingByTheSameRules(
        ?string $role,
        bool $readOnly,
        bool $mayRead,
        bool $mayWrite,
    ): void {
        $user = $this->userWith($role, $readOnly);
        $policy = new OccupanciesTablePolicy();

        $this->assertSame($mayRead, $policy->canIndex($user, null), 'index');
        $this->assertSame($mayWrite, $policy->canAdd($user, null), 'add');
    }

    public static function archivedRoles(): array
    {
        return ['super_administrator' => ['super_administrator'], 'administrator' => ['administrator'], 'data_entry' => ['data_entry']];
    }

    #[DataProvider('archivedRoles')]
    public function testAnArchivedDevelopmentKeepsReadsButRefusesEveryWrite(string $role): void
    {
        $this->archive();
        $user = $this->userWith($role);
        $policy = new OccupancyPolicy();

        $this->assertTrue($policy->canView($user, $this->occupancy()));
        $this->assertFalse($policy->canAdd($user, $this->occupancy()));
        $this->assertFalse($policy->canEnd($user, $this->occupancy()));
        $this->assertFalse((new UnitPolicy())->canChangePayer($user, $this->unit()));
    }

    public function testAnAdministratorOfAnotherDevelopmentIsRefusedEverything(): void
    {
        $other = $this->createDevelopment('Sur');
        $user = $this->createUser('bob');
        $this->assignRole($user, 'administrator', $other);
        $this->actAs($user);
        $identity = $this->identity($user);
        $policy = new OccupancyPolicy();

        $this->assertFalse($policy->canView($identity, $this->occupancy()));
        $this->assertFalse($policy->canAdd($identity, $this->occupancy()));
        $this->assertFalse($policy->canEnd($identity, $this->occupancy()));
        $this->assertFalse((new UnitPolicy())->canChangePayer($identity, $this->unit()));
    }

    public function testAnOccupancyWithoutADevelopmentIsRefusedEverything(): void
    {
        $root = $this->userWith('super_administrator');
        $policy = new OccupancyPolicy();

        $this->assertFalse($policy->canView($root, new Occupancy([])));
        $this->assertFalse($policy->canAdd($root, new Occupancy([])));
        $this->assertFalse($policy->canEnd($root, new Occupancy([])));
        $this->assertFalse((new UnitPolicy())->canChangePayer($root, new Unit([])));
    }

    /**
     * The row is judged by the development it is stored in, not by one set in memory afterwards.
     */
    public function testAStoredOccupancyIsJudgedByItsStoredDevelopment(): void
    {
        $other = $this->createDevelopment('Sur');
        $user = $this->createUser('bob');
        $this->assignRole($user, 'administrator', $other);
        $this->actAs($user);
        $stored = new Occupancy(['id' => 1, 'development_id' => $this->development]);
        $stored->setNew(false);
        $stored->clean();
        $stored->development_id = $other;

        $this->assertFalse((new OccupancyPolicy())->canEnd($this->identity($user), $stored));
    }

    public function testTheAuthorizationServiceDeniesDeletionToEveryone(): void
    {
        $service = new AuthorizationService(new OrmResolver());
        $root = $this->createUser('root');
        $this->assignRole($root, 'super_administrator', null);
        $this->actAs($root);
        $identity = new IdentityDecorator($service, new Identity(['id' => $root]));
        $row = $this->occupancy();
        $row->setNew(false);
        $row->clean();

        $this->assertTrue($service->can($identity, 'end', $row), 'control: the same resolver allows ending');
        $this->assertFalse($service->can($identity, 'delete', $row));
    }

    /**
     * No seeded role holds one view permission without the other, so a probe role proves both are needed (A5).
     *
     * @return array<string, array{list<string>, bool, bool}> Permissions of the role, may read, may write.
     */
    public static function probes(): array
    {
        return [
            'units.view only' => [['units.view'], false, false],
            'people.view only' => [['people.view'], false, false],
            'both views' => [['units.view', 'people.view'], true, false],
            'occupancies.manage only' => [['occupancies.manage'], false, false],
            'manage and people.view' => [['occupancies.manage', 'people.view'], false, false],
            'manage and both views' => [['occupancies.manage', 'units.view', 'people.view'], true, true],
            // The other manage codes of the domain do not open occupancy writes or the payer.
            'units.manage and both views' => [['units.manage', 'units.view', 'people.view'], true, false],
            'people.manage and both views' => [['people.manage', 'units.view', 'people.view'], true, false],
        ];
    }

    /**
     * @param list<string> $permissions Permissions of the probe role.
     */
    #[DataProvider('probes')]
    public function testReadingNeedsBothViewsAndWritingImpliesTheRead(array $permissions, bool $mayRead, bool $mayWrite): void
    {
        $user = $this->probeUser($permissions);
        $policy = new OccupancyPolicy();

        $this->assertSame($mayRead, $policy->canView($user, $this->occupancy()), 'view');
        $this->assertSame($mayWrite, $policy->canAdd($user, $this->occupancy()), 'add');
        $this->assertSame($mayWrite, $policy->canEnd($user, $this->occupancy()), 'end');
        $this->assertSame($mayWrite, (new UnitPolicy())->canChangePayer($user, $this->unit()), 'payer');
        $this->assertSame($mayRead, (new OccupanciesTablePolicy())->canIndex($user, null), 'index');
    }

    public function testTheListIsNarrowedToTheDevelopmentsTheUserMayRead(): void
    {
        $other = $this->createDevelopment('Sur');
        $mine = $this->seedUnit($this->development, null, 'mine');
        $theirs = $this->seedUnit($other, null, 'theirs');
        $person = $this->createPerson('Ana', [$this->development, $other]);
        foreach ([[$this->development, $mine], [$other, $theirs]] as [$development, $unit]) {
            $this->db()->execute(
                "INSERT INTO occupancies (development_id, unit_id, person_id, role, starts_on, created, modified)
                 VALUES (?, ?, ?, 'owner', '2026-01-01', NOW(), NOW())",
                [$development, $unit, $person],
            );
        }
        $user = $this->userWith('accountant');
        // The same user holds only `people.view` in a third development, where an occupancy exists too.
        $third = $this->createDevelopment('Oriente');
        $thirdUnit = $this->seedUnit($third, null, 'third');
        $thirdPerson = $this->createPerson('Beto', [$third]);
        $this->db()->execute("INSERT INTO roles (code, name) VALUES ('probe_people_only', 'probe_people_only')");
        $this->db()->execute(
            "INSERT INTO role_permissions (role_id, permission_id)
             SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'probe_people_only' AND p.code = 'people.view'",
        );
        $this->assignRole($user->getIdentifier(), 'probe_people_only', $third);
        $this->db()->execute(
            "INSERT INTO occupancies (development_id, unit_id, person_id, role, starts_on, created, modified)
             VALUES (?, ?, ?, 'owner', '2026-01-01', NOW(), NOW())",
            [$third, $thirdUnit, $thirdPerson],
        );
        $query = $this->getTableLocator()->get('Occupancies')->find('all');

        $rows = (new OccupanciesTablePolicy())->scopeIndex($user, $query)->all()->extract('unit_id')->toList();

        $this->assertSame([$mine], $rows);
    }
}

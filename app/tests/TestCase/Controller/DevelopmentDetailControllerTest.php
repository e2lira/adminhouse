<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\Support\ComparesResponsesTrait;
use App\Test\Support\DatabaseTestCase;
use App\Test\Support\SignsInTrait;
use ArrayObject;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\ORM\Query\SelectQuery;
use Cake\TestSuite\IntegrationTestTrait;
use Closure;
use DOMElement;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The development detail page (spec development-management: "Profile fields", "Visibility"; design A8): who sees the
 * profile, who also sees the bank data, and which links each viewer is offered.
 *
 * Layer-1 checks give one user rights in two developments, so row-level security alone would let them through.
 */
class DevelopmentDetailControllerTest extends DatabaseTestCase
{
    use ComparesResponsesTrait;
    use IntegrationTestTrait;
    use SignsInTrait;

    private const PUBLIC_A = ['Av. Norte 100', '5550000001', 'NOR010101AA1'];
    private const BANK_A = ['Banco del Norte', '012180000000000001'];
    private const PUBLIC_B = ['Av. Sur 200', '5550000002', 'SUR020202BB2'];
    private const BANK_B = ['Banco del Sur', '014180000000000002'];

    private int $devA;
    private int $devB;
    private mixed $debugBefore = null;
    private ?Closure $findListener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->devA = $this->createDevelopment('Residencial Norte');
        $this->devB = $this->createDevelopment('Residencial Sur');
        $this->store($this->devA, self::PUBLIC_A, self::BANK_A);
        $this->store($this->devB, self::PUBLIC_B, self::BANK_B);
        $this->debugBefore = Configure::read('debug');
        Configure::write('debug', false);
    }

    protected function tearDown(): void
    {
        if ($this->findListener !== null) {
            EventManager::instance()->off('Model.beforeFind', $this->findListener);
        }
        Configure::write('debug', $this->debugBefore);
        $this->db()->execute("DELETE FROM role_assignments WHERE role_id IN (SELECT id FROM roles WHERE code LIKE 'probe_%')");
        $this->db()->execute("DELETE FROM roles WHERE code LIKE 'probe_%'");
        parent::tearDown();
    }

    /**
     * @param int $development Development id.
     * @param list<string> $public Address, phone and RFC.
     * @param list<string> $bank Bank name and account.
     * @return void
     */
    private function store(int $development, array $public, array $bank): void
    {
        $this->db()->execute(
            'UPDATE developments SET address = ?, phone = ?, rfc = ?, bank_name = ?, bank_account = ? WHERE id = ?',
            [...$public, ...$bank, $development],
        );
    }

    private function url(int|string $development): string
    {
        return '/developments/' . $development;
    }

    private function archive(int $development): void
    {
        $this->db()->execute('UPDATE developments SET archived_at = NOW() WHERE id = ?', [$development]);
    }

    private function signInWith(string $role, ?int $development = null, bool $readOnly = false): int
    {
        $userId = $this->signInAs('ann');
        $this->assignRole(
            $userId,
            $role,
            $role === 'super_administrator' ? null : $development ?? $this->devA,
            readOnly: $readOnly,
        );

        return $userId;
    }

    /**
     * @param int $userId User.
     * @param string $code Code of a role that exists for this test only.
     * @param list<string> $permissions Its permissions.
     * @param int $development Development of the assignment.
     * @return void
     */
    private function assignProbe(int $userId, string $code, array $permissions, int $development): void
    {
        $this->db()->execute('INSERT INTO roles (code, name) VALUES (?, ?)', [$code, $code]);
        foreach ($permissions as $permission) {
            $this->db()->execute(
                'INSERT INTO role_permissions (role_id, permission_id)
                 SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = ? AND p.code = ?',
                [$code, $permission],
            );
        }
        $this->assignRole($userId, $code, $development);
    }

    /**
     * @param list<string> $values Stored values.
     * @return void
     */
    private function assertShows(array $values): void
    {
        foreach ($values as $value) {
            $this->assertResponseContains($value);
        }
    }

    /**
     * @param list<string> $values Stored values.
     * @return void
     */
    private function assertHides(array $values): void
    {
        foreach ($values as $value) {
            $this->assertResponseNotContains($value);
        }
    }

    /**
     * Columns of `developments` that any entity handed to the view has loaded.
     *
     * @return list<string>
     */
    private function loadedFields(): array
    {
        $fields = [];
        foreach (['development', 'bank'] as $variable) {
            $entity = $this->viewVariable($variable);
            if ($entity !== null) {
                $fields = [...$fields, ...array_keys($entity->toArray())];
            }
        }

        return $fields;
    }

    private function assertBankShown(array $bank): void
    {
        $this->assertShows($bank);
        $this->assertResponseContains('Datos bancarios');
        $this->assertContains('bank_name', $this->loadedFields());
        $this->assertContains('bank_account', $this->loadedFields());
    }

    private function assertBankOmitted(array $bank): void
    {
        $this->assertHides($bank);
        // No block at all: an empty one would read as "this development has no bank data".
        $this->assertResponseNotContains('Datos bancarios');
        $this->assertResponseNotContains('Cuenta bancaria');
        $this->assertContains('address', $this->loadedFields());
        $this->assertNotContains('bank_name', $this->loadedFields());
        $this->assertNotContains('bank_account', $this->loadedFields());
    }

    /**
     * Every `developments` query of the requests made after this call.
     *
     * @return \ArrayObject<int, \Cake\ORM\Query\SelectQuery<mixed>>
     */
    private function recordDevelopmentQueries(): ArrayObject
    {
        $queries = new ArrayObject();
        $this->findListener = function (EventInterface $event, SelectQuery $query) use ($queries): void {
            if ($query->getRepository()->getAlias() === 'Developments') {
                $queries->append($query);
            }
        };
        EventManager::instance()->on('Model.beforeFind', $this->findListener);

        return $queries;
    }

    /**
     * @return array<string, array{string, bool}> Role and whether it reads bank data.
     */
    public static function viewers(): array
    {
        return [
            'administrator' => ['administrator', true],
            'accountant' => ['accountant', true],
            'data_entry' => ['data_entry', false],
            'supervisor' => ['supervisor', false],
        ];
    }

    #[DataProvider('viewers')]
    public function testEachViewerRoleSeesTheProfileAndOnlySomeTheBankData(string $role, bool $readsBank): void
    {
        $this->signInWith($role);

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertShows(['Residencial Norte', 'Condominio', 'Torre', 'Departamento', 'Activo', ...self::PUBLIC_A]);
        $this->assertHides([...self::PUBLIC_B, ...self::BANK_B]);
        $readsBank ? $this->assertBankShown(self::BANK_A) : $this->assertBankOmitted(self::BANK_A);
    }

    #[DataProvider('viewers')]
    public function testTheBankColumnsAreSelectedOnlyForThoseWhoReadThem(string $role, bool $readsBank): void
    {
        $this->signInWith($role);
        $queries = $this->recordDevelopmentQueries();

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertGreaterThan(0, count($queries));
        $selected = [];
        foreach ($queries as $query) {
            $select = $query->clause('select');
            // An empty select clause means every column.
            $this->assertNotSame([], $select);
            $selected = [...$selected, ...array_values($select)];
        }
        $bank = array_values(array_intersect($selected, ['Developments.bank_name', 'Developments.bank_account']));
        $this->assertSame($readsBank ? ['Developments.bank_name', 'Developments.bank_account'] : [], $bank);
    }

    public function testBankDataFollowsThePermissionInTheDevelopmentOfTheUrl(): void
    {
        $user = $this->signInWith('accountant');
        $this->assignRole($user, 'data_entry', $this->devB);

        $this->get($this->url($this->devA));
        $this->assertResponseOk();
        $this->assertBankShown(self::BANK_A);
        $this->assertHides(self::BANK_B);
        $this->carrySession();

        $this->get($this->url($this->devB));
        $this->assertResponseOk();
        $this->assertShows(['Residencial Sur', ...self::PUBLIC_B]);
        $this->assertBankOmitted(self::BANK_B);
    }

    public function testAReadOnlyAccountantStillSeesBankData(): void
    {
        $this->signInWith('accountant', readOnly: true);

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertBankShown(self::BANK_A);
    }

    /**
     * @return array<string, array{int, int|null}> Offsets of an assignment that does not cover today.
     */
    public static function periodsNotCoveringToday(): array
    {
        return ['starts tomorrow' => [1, null], 'ended yesterday' => [-60, -1]];
    }

    #[DataProvider('periodsNotCoveringToday')]
    public function testAnAccountantAssignmentGivesBankDataOnlyWhileInForce(int $starts, ?int $ends): void
    {
        $user = $this->signInWith('data_entry');
        $this->assignRole($user, 'accountant', $this->devA, $starts, $ends);

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertBankOmitted(self::BANK_A);
        $this->carrySession();

        // Control: the same assignment, once in force today, shows the bank data.
        $this->db()->execute(
            'UPDATE role_assignments SET starts_on = ?, ends_on = NULL WHERE user_id = ? AND role_id = ?',
            [$this->businessDay(), $user, $this->roleId('accountant')],
        );

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertBankShown(self::BANK_A);
    }

    public function testTheSuperAdministratorSeesEverything(): void
    {
        $this->signInWith('super_administrator');

        $this->get($this->url($this->devB));

        $this->assertResponseOk();
        $this->assertShows(self::PUBLIC_B);
        $this->assertBankShown(self::BANK_B);
    }

    /**
     * @return array<string, array{string, bool}> Role and whether it reads bank data.
     */
    public static function archivedViewers(): array
    {
        return self::viewers() + ['super_administrator' => ['super_administrator', true]];
    }

    #[DataProvider('archivedViewers')]
    public function testAnArchivedDevelopmentIsShownWithTheSameRules(string $role, bool $readsBank): void
    {
        $this->archive($this->devA);
        $this->signInWith($role);

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertShows(['Archivado', ...self::PUBLIC_A]);
        $readsBank ? $this->assertBankShown(self::BANK_A) : $this->assertBankOmitted(self::BANK_A);
    }

    public function testEmptyFieldsAreShownAsMissingNotHidden(): void
    {
        $empty = $this->createDevelopment('Vacio');
        $this->signInWith('accountant', $empty);

        $this->get($this->url($empty));

        $this->assertResponseOk();
        $this->assertResponseContains('Datos bancarios');
        // Address, phone, RFC, bank name and bank account.
        $this->assertSame(5, substr_count((string)$this->_response->getBody(), 'Sin dato'));
    }

    /**
     * @return array<string, string> Every label of the page and the text of the value next to it.
     */
    private function labelledValues(): array
    {
        $values = [];
        foreach ($this->htmlNodes('//dt') as $label) {
            $name = trim($label->textContent);
            $value = $this->htmlNodes('//dt[.="' . $name . '"]/following-sibling::dd[1]');
            $this->assertCount(1, $value, $name);
            $values[$name] = trim($value[0]->textContent);
        }

        return $values;
    }

    /**
     * @return array<string, string> Label and value of the page of development A with every field filled.
     */
    private function filledPage(): array
    {
        return [
            'Tipo' => 'Condominio',
            'Nombre de la sección' => 'Torre',
            'Nombre del número' => 'Departamento',
            'Dirección' => self::PUBLIC_A[0],
            'Teléfono' => self::PUBLIC_A[1],
            'RFC' => self::PUBLIC_A[2],
            'Estado' => 'Activo',
            'Banco' => self::BANK_A[0],
            'Cuenta bancaria' => self::BANK_A[1],
        ];
    }

    public function testEveryValueIsShownUnderItsOwnLabel(): void
    {
        $this->signInWith('accountant');

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertSame($this->filledPage(), $this->labelledValues());
    }

    /**
     * @return array<string, array{string, string}> Column and its label.
     */
    public static function nullableFields(): array
    {
        return [
            'address' => ['address', 'Dirección'],
            'phone' => ['phone', 'Teléfono'],
            'rfc' => ['rfc', 'RFC'],
            'bank_name' => ['bank_name', 'Banco'],
            'bank_account' => ['bank_account', 'Cuenta bancaria'],
        ];
    }

    #[DataProvider('nullableFields')]
    public function testOnlyTheEmptyFieldIsShownAsMissing(string $column, string $label): void
    {
        $this->db()->execute('UPDATE developments SET ' . $column . ' = NULL WHERE id = ?', [$this->devA]);
        $this->signInWith('accountant');

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        $this->assertSame(array_replace($this->filledPage(), [$label => 'Sin dato']), $this->labelledValues());
    }

    public function testStoredValuesAreEscaped(): void
    {
        $this->db()->execute(
            "UPDATE developments SET name = '<b>n</b>', type = 'subdivision', section_label = '<b>s</b>',
                 number_label = '<b>u</b>' WHERE id = ?",
            [$this->devA],
        );
        $this->store($this->devA, ['<b>a</b>', '<b>p</b>', '<b>r</b>'], ['<b>k</b>', '<b>c</b>']);
        $this->signInWith('accountant');

        $this->get($this->url($this->devA));

        $this->assertResponseOk();
        foreach (['n', 's', 'u', 'a', 'p', 'r', 'k', 'c'] as $letter) {
            $this->assertResponseNotContains('<b>' . $letter . '</b>');
            $this->assertResponseContains('&lt;b&gt;' . $letter . '&lt;/b&gt;');
        }
        $this->assertResponseContains('Fraccionamiento');
    }

    // --- refusals ---------------------------------------------------------------------------------------------

    public function testAForeignAndAMissingDevelopmentAnswerTheSame404(): void
    {
        $this->signInWith('administrator');

        $this->get($this->url($this->devB));
        $foreign = $this->outcome();
        $this->assertHides(['Residencial Sur', ...self::PUBLIC_B, ...self::BANK_B]);
        $this->carrySession();
        $this->get($this->url(999999));
        $missing = $this->outcome();
        $this->carrySession();
        $this->get($this->url('99999999999999999999'));

        $this->assertSame(404, $foreign[0]);
        $this->assertSame($missing, $foreign);
        $this->assertSame($missing, $this->outcome());
    }

    public function testADevelopmentWhereTheUserHasNoViewPermissionIsA404EvenWithTheBankCode(): void
    {
        $user = $this->signInWith('administrator');
        $this->assignProbe($user, 'probe_bank', ['developments_bank.view'], $this->devB);

        $this->get($this->url($this->devB));

        $this->assertResponseCode(404);
        $this->assertHides(self::BANK_B);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutTheViewPermission(): array
    {
        return ['guard' => ['guard'], 'resident' => ['resident']];
    }

    #[DataProvider('rolesWithoutTheViewPermission')]
    public function testARoleWithoutTheViewPermissionIsForbidden(string $role): void
    {
        $this->signInWith($role);

        $this->get($this->url($this->devA));

        $this->assertResponseCode(403);
        $this->assertHides(['Residencial Norte', ...self::PUBLIC_A, ...self::BANK_A]);
    }

    public function testAnExpiredAssignmentIsForbidden(): void
    {
        $user = $this->signInAs('ann');
        $this->assignRole($user, 'accountant', $this->devA, -60, -1);

        $this->get($this->url($this->devA));

        $this->assertResponseCode(403);
        $this->assertHides(self::BANK_A);
    }

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->get($this->url($this->devA));

        $this->assertRedirectContains('/login');
    }

    public function testOnlyGetIsRouted(): void
    {
        $this->signInWith('super_administrator');
        $this->enableCsrfToken();

        $this->post($this->url($this->devA), []);

        $this->assertResponseCode(404);
    }

    // --- links ------------------------------------------------------------------------------------------------

    /**
     * @return list<string> Targets of the links of the last response that lead under a development, sorted.
     */
    private function developmentLinks(): array
    {
        $links = [];
        foreach ($this->htmlNodes('//a[starts-with(@href, "/developments/")]') as $node) {
            if ($node instanceof DOMElement) {
                $links[] = $node->getAttribute('href');
            }
        }
        sort($links);

        return $links;
    }

    /**
     * @param int $development Development id.
     * @param list<string> $suffixes Screens of that development.
     * @return list<string>
     */
    private function linksTo(int $development, array $suffixes): array
    {
        $links = array_map(
            fn(string $suffix): string => $suffix === 'add' ? '/developments/add' : $this->url($development) . $suffix,
            $suffixes,
        );
        sort($links);

        return $links;
    }

    public function testTheListLinksEveryNameToItsDetailPage(): void
    {
        $user = $this->signInWith('data_entry');
        $this->assignRole($user, 'supervisor', $this->devB);

        $this->get('/developments');

        $this->assertResponseOk();
        $names = [];
        foreach ($this->htmlNodes('//td/a[not(contains(substring-after(@href, "/developments/"), "/"))]') as $node) {
            $this->assertInstanceOf(DOMElement::class, $node);
            $names[$node->getAttribute('href')] = trim($node->textContent);
        }
        $this->assertSame(
            [$this->url($this->devA) => 'Residencial Norte', $this->url($this->devB) => 'Residencial Sur'],
            $names,
        );
    }

    /**
     * @return array<string, array{string, bool, bool, list<string>}> Role, read-only assignment, archived development
     *  and the screens the detail page links.
     */
    public static function linksByRole(): array
    {
        $all = ['/units', '/people', '/edit', '/role-assignments'];
        $administrator = ['/units', '/people', '/role-assignments'];
        $readers = ['/units', '/people'];

        return [
            'super_administrator' => ['super_administrator', false, false, $all],
            'administrator' => ['administrator', false, false, $administrator],
            // Role assignments are a write code, which a read-only assignment does not keep.
            'read-only administrator' => ['administrator', true, false, $readers],
            'administrator, archived development' => ['administrator', false, true, $administrator],
            'accountant' => ['accountant', false, false, $readers],
            'data_entry' => ['data_entry', false, false, $readers],
            'supervisor' => ['supervisor', false, false, $readers],
        ];
    }

    /**
     * @param string $role Role code.
     * @param bool $readOnly Whether the assignment is read-only.
     * @param bool $archived Whether the development is archived.
     * @param list<string> $screens Screens linked.
     * @return void
     */
    #[DataProvider('linksByRole')]
    public function testEachRoleIsOfferedOnlyLinksItMayFollow(
        string $role,
        bool $readOnly,
        bool $archived,
        array $screens,
    ): void {
        if ($archived) {
            $this->archive($this->devA);
        }
        $this->signInWith($role, readOnly: $readOnly);

        $this->get($this->url($this->devA));

        $links = $this->developmentLinks();
        $this->assertSame($this->linksTo($this->devA, $screens), $links);
        foreach ($links as $link) {
            $this->carrySession();
            $this->get($link);
            $this->assertResponseOk($link);
        }
    }

    public function testEveryLinkOfAnArchivedDevelopmentCanBeFollowed(): void
    {
        $this->archive($this->devA);
        $this->signInWith('super_administrator');

        $this->get($this->url($this->devA));

        $links = $this->developmentLinks();
        $this->assertCount(4, $links);
        foreach ($links as $link) {
            $this->carrySession();
            $this->get($link);
            $this->assertResponseOk($link);
        }
    }

    /**
     * No seeded role lacks `units.view` or `people.view` while holding `developments.view`, so probe roles prove that
     * each link follows its own permission, in the development of the URL.
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    public static function partialViewers(): array
    {
        return [
            'developments only' => [[], []],
            'units only' => [['units.view'], ['/units']],
            'people only' => [['people.view'], ['/people']],
        ];
    }

    /**
     * @param list<string> $extra Permissions in B besides developments.view.
     * @param list<string> $screens Screens linked in B.
     * @return void
     */
    #[DataProvider('partialViewers')]
    public function testEachLinkFollowsItsOwnPermissionInThatDevelopment(array $extra, array $screens): void
    {
        $user = $this->signInWith('administrator');
        $this->assignProbe($user, 'probe_viewer', ['developments.view', ...$extra], $this->devB);

        $this->get($this->url($this->devB));

        $this->assertResponseOk();
        $this->assertSame($this->linksTo($this->devB, $screens), $this->developmentLinks());
        $this->assertBankOmitted(self::BANK_B);
    }
}

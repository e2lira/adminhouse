<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Application;
use App\Controller\AppController;
use App\Test\Support\DatabaseTestCase;
use App\Test\Support\ProbeApplication;
use App\Test\Support\SignsInTrait;
use Authentication\Middleware\AuthenticationMiddleware;
use Authorization\Middleware\AuthorizationMiddleware;
use Cake\Core\Configure;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;

/**
 * RB-R6: an action that does not authorize (or explicitly skip) is refused.
 */
class DefaultDenyTest extends DatabaseTestCase
{
    use IntegrationTestTrait;
    use SignsInTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configApplication(ProbeApplication::class, [dirname(__DIR__, 3) . '/config']);
        $this->enableCsrfToken();
    }

    public function testAuthorizationMiddlewareRequiresACheckOnEveryRequest(): void
    {
        $app = new Application(dirname(__DIR__, 3) . '/config');
        $queue = $app->middleware(new MiddlewareQueue());

        $found = null;
        foreach ($queue as $middleware) {
            if ($middleware instanceof AuthorizationMiddleware) {
                $found = $middleware;
            }
        }

        $this->assertNotNull($found, 'AuthorizationMiddleware must be in the queue');
        $this->assertTrue($found->getConfig('requireAuthorizationCheck'));
    }

    public function testAuthorizationRunsAfterAuthentication(): void
    {
        $app = new Application(dirname(__DIR__, 3) . '/config');
        $queue = $app->middleware(new MiddlewareQueue());

        $order = [];
        foreach ($queue as $middleware) {
            $order[] = $middleware::class;
        }

        $this->assertGreaterThan(
            array_search(AuthenticationMiddleware::class, $order, true),
            array_search(AuthorizationMiddleware::class, $order, true),
        );
    }

    public function testActionThatNeverAuthorizesIsRefused(): void
    {
        $this->signInAs('ann');
        Configure::write('debug', false);

        $this->get('/__probe/unchecked');

        $this->assertResponseCode(500);
        $this->assertResponseNotContains('unchecked ran');
    }

    public function testActionThatSkipsExplicitlyIsAllowed(): void
    {
        $this->signInAs('ann');

        $this->get('/__probe/skipped');

        $this->assertResponseOk();
        $this->assertResponseContains('skipped ok');
    }

    public function testAnonymousRequestToAnyProtectedActionGoesToLogin(): void
    {
        $this->get('/__probe/unchecked');

        $this->assertRedirectContains('/login');
    }

    public function testEveryRoutedControllerExtendsAppController(): void
    {
        $this->get('/login');

        $controllers = [];
        foreach (Router::routes() as $route) {
            $controller = $route->defaults['controller'] ?? null;
            // Plugin routes (DebugKit in debug mode) are not ours to police.
            if (is_string($controller) && empty($route->defaults['plugin'])) {
                $controllers[$controller] = true;
            }
        }

        $this->assertNotEmpty($controllers);
        foreach (array_keys($controllers) as $name) {
            $class = Configure::read('App.namespace') . '\\Controller\\' . $name . 'Controller';
            $this->assertTrue(
                is_subclass_of($class, AppController::class),
                $class . ' must extend AppController to inherit authentication and authorization',
            );
        }
    }

    /**
     * Walk every routed Developments action with a fresh development per request (no state carried between
     * actions) and check the exact status. An action that never authorizes answers 500 and fails here.
     *
     * @param array<string, int> $expected Status per `action METHOD`.
     * @param callable(int): void $prepare Called with each fresh development id before its request.
     * @return void
     */
    private function walkDevelopmentRoutes(array $expected, callable $prepare): void
    {
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $walked = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'Developments') {
                    continue;
                }
                foreach ((array)($route->defaults['_method'] ?? ['GET']) as $method) {
                    $key = $route->defaults['action'] . ' ' . $method;
                    $dev = $this->createDevelopment('Walk ' . count($walked));
                    $prepare($dev);
                    $url = str_replace('{id}', (string)$dev, $route->template);
                    $method === 'POST' ? $this->post($url, []) : $this->get($url);
                    $walked[$key] = $this->_response->getStatusCode();
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        ksort($walked);
        ksort($expected);
        $this->assertSame($expected, $walked);
    }

    public function testEveryRoutedDevelopmentActionAnswersTheSuperAdministratorWithItsExactStatus(): void
    {
        $root = $this->signInAs('root');
        $this->assignRole($root, 'super_administrator', null);

        $this->walkDevelopmentRoutes([
            'index GET' => 200, 'view GET' => 200, 'add GET' => 200, 'add POST' => 200, 'edit GET' => 200,
            'edit POST' => 302, 'archive POST' => 302, 'unarchive POST' => 302,
        ], fn(int $dev) => null);
    }

    public function testEveryRoutedDevelopmentActionRefusesAnAdministratorOfThatDevelopment(): void
    {
        $user = $this->signInAs('ann');

        $this->walkDevelopmentRoutes([
            'index GET' => 200, 'view GET' => 200, 'add GET' => 403, 'add POST' => 403, 'edit GET' => 404,
            'edit POST' => 404, 'archive POST' => 404, 'unarchive POST' => 404,
        ], fn(int $dev) => $this->assignRole($user, 'administrator', $dev));
    }

    public function testEveryRoutedDevelopmentActionRefusesAnAdministratorOfAnotherDevelopment(): void
    {
        $user = $this->signInAs('ann');
        $this->assignRole($user, 'administrator', $this->createDevelopment('Elsewhere'));

        $this->walkDevelopmentRoutes([
            'index GET' => 200, 'view GET' => 404, 'add GET' => 403, 'add POST' => 403, 'edit GET' => 404,
            'edit POST' => 404, 'archive POST' => 404, 'unarchive POST' => 404,
        ], fn(int $dev) => null);
    }

    public function testEveryRoutedDevelopmentActionRefusesAUserWithoutAnAssignment(): void
    {
        $this->signInAs('nobody');

        $this->walkDevelopmentRoutes([
            'index GET' => 403, 'view GET' => 403, 'add GET' => 403, 'add POST' => 403, 'edit GET' => 404,
            'edit POST' => 404, 'archive POST' => 404, 'unarchive POST' => 404,
        ], fn(int $dev) => null);
    }

    /**
     * Walk every routed Units action with a fresh development and unit per request, and check the exact status.
     *
     * @param array<string, int> $expected Status per `action METHOD`.
     * @param callable(int): void $prepare Called with each fresh development id before its request.
     * @return void
     */
    private function walkUnitRoutes(array $expected, callable $prepare): void
    {
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $walked = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'Units') {
                    continue;
                }
                foreach ((array)($route->defaults['_method'] ?? ['GET']) as $method) {
                    $key = $route->defaults['action'] . ' ' . $method;
                    $dev = $this->createDevelopment('Walk ' . count($walked));
                    $unit = $this->seedUnit($dev, null, '1');
                    $prepare($dev);
                    $url = str_replace(['{developmentId}', '{id}'], [(string)$dev, (string)$unit], $route->template);
                    $method === 'POST' ? $this->post($url, []) : $this->get($url);
                    $walked[$key] = $this->_response->getStatusCode();
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        ksort($walked);
        ksort($expected);
        $this->assertSame($expected, $walked);
    }

    public function testEveryRoutedUnitActionAnswersWritersWithItsExactStatus(): void
    {
        $user = $this->signInAs('ann');

        $this->walkUnitRoutes([
            'index GET' => 200, 'view GET' => 200, 'add GET' => 200, 'add POST' => 200, 'edit GET' => 200,
            'edit POST' => 302, 'activate POST' => 302, 'deactivate POST' => 302, 'addSection POST' => 302,
            'payer POST' => 302,
        ], fn(int $dev) => $this->assignRole($user, 'data_entry', $dev));
    }

    public function testEveryRoutedUnitActionLetsAReaderReadAndRefusesItTheWrites(): void
    {
        $user = $this->signInAs('ann');

        $this->walkUnitRoutes([
            'index GET' => 200, 'view GET' => 200, 'add GET' => 403, 'add POST' => 403, 'edit GET' => 403,
            'edit POST' => 403, 'activate POST' => 403, 'deactivate POST' => 403, 'addSection POST' => 403,
            'payer POST' => 403,
        ], fn(int $dev) => $this->assignRole($user, 'accountant', $dev));
    }

    public function testEveryRoutedUnitActionRefusesAResident(): void
    {
        $user = $this->signInAs('ann');

        $this->walkUnitRoutes(array_fill_keys([
            'index GET', 'view GET', 'add GET', 'add POST', 'edit GET', 'edit POST', 'activate POST',
            'deactivate POST', 'addSection POST', 'payer POST',
        ], 403), fn(int $dev) => $this->assignRole($user, 'resident', $dev));
    }

    public function testEveryRoutedUnitActionAnswers404ToAnAdministratorOfAnotherDevelopment(): void
    {
        $user = $this->signInAs('ann');
        $other = $this->createDevelopment('Other');
        $this->assignRole($user, 'administrator', $other);

        $this->walkUnitRoutes(array_fill_keys([
            'index GET', 'view GET', 'add GET', 'add POST', 'edit GET', 'edit POST', 'activate POST',
            'deactivate POST', 'addSection POST', 'payer POST',
        ], 404), fn(int $dev) => null);
    }

    public function testEveryRoutedUnitActionRefusesAUserWithNoAssignment(): void
    {
        $this->signInAs('ann');

        $this->walkUnitRoutes(array_fill_keys([
            'index GET', 'view GET', 'add GET', 'add POST', 'edit GET', 'edit POST', 'activate POST',
            'deactivate POST', 'addSection POST', 'payer POST',
        ], 403), fn(int $dev) => null);
    }

    public function testEveryRoutedUnitActionAnswersTheSuperAdministratorWithItsExactStatus(): void
    {
        $root = $this->signInAs('root');
        $this->assignRole($root, 'super_administrator', null);

        $this->walkUnitRoutes([
            'index GET' => 200, 'view GET' => 200, 'add GET' => 200, 'add POST' => 200, 'edit GET' => 200,
            'edit POST' => 302, 'activate POST' => 302, 'deactivate POST' => 302, 'addSection POST' => 302,
            'payer POST' => 302,
        ], fn(int $dev) => null);
    }

    /**
     * Every unit route refused for the method it does not accept, as an administrator who could use the right one: the
     * exact status, and no state changed (a GET must never activate, deactivate or create anything).
     */
    public function testEveryUnitRouteRefusesTheMethodItDoesNotAccept(): void
    {
        $user = $this->signInAs('ann');
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $statuses = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'Units') {
                    continue;
                }
                $accepted = (array)($route->defaults['_method'] ?? ['GET']);
                foreach (array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $accepted) as $method) {
                    $dev = $this->createDevelopment('Opposite ' . count($statuses));
                    $this->assignRole($user, 'administrator', $dev);
                    $unit = $this->seedUnit($dev, null, '1');
                    $url = str_replace(['{developmentId}', '{id}'], [(string)$dev, (string)$unit], $route->template);
                    $this->_sendRequest($url, $method, []);
                    $statuses[$route->defaults['action'] . ' ' . $method] = $this->_response->getStatusCode();
                    $this->assertSame(
                        1,
                        (int)$this->db()->execute('SELECT COUNT(*) FROM units WHERE development_id = ? AND is_active', [$dev])->fetch()[0],
                    );
                    $this->assertSame(
                        1,
                        (int)$this->db()->execute('SELECT COUNT(*) FROM units WHERE development_id = ?', [$dev])->fetch()[0],
                    );
                    $this->assertSame(
                        0,
                        (int)$this->db()->execute('SELECT COUNT(*) FROM sections WHERE development_id = ?', [$dev])->fetch()[0],
                    );
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        $this->assertNotEmpty($statuses);
        $this->assertSame([404], array_values(array_unique($statuses)), json_encode($statuses));
        // POST-only routes were reached with GET, and the GET-only ones with POST: both are in the walk.
        $this->assertArrayHasKey('deactivate GET', $statuses);
        $this->assertArrayHasKey('addSection GET', $statuses);
        $this->assertArrayHasKey('index POST', $statuses);
    }

    /**
     * Walk every routed People action with a fresh development and person per request, and check the exact status.
     *
     * @param array<string, int> $expected Status per `action METHOD`.
     * @param callable(int): void $prepare Called with each fresh development id before its request.
     * @return void
     */
    private function walkPeopleRoutes(array $expected, callable $prepare): void
    {
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $walked = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'People') {
                    continue;
                }
                foreach ((array)($route->defaults['_method'] ?? ['GET']) as $method) {
                    $key = $route->defaults['action'] . ' ' . $method;
                    $dev = $this->createDevelopment('Walk ' . count($walked));
                    $person = $this->createPerson('Persona ' . count($walked), [$dev]);
                    $prepare($dev);
                    $url = str_replace(['{developmentId}', '{id}'], [(string)$dev, (string)$person], $route->template);
                    $method === 'POST' ? $this->post($url, []) : $this->get($url);
                    $walked[$key] = $this->_response->getStatusCode();
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        ksort($walked);
        ksort($expected);
        $this->assertSame($expected, $walked);
    }

    public function testEveryRoutedPeopleActionAnswersWritersWithItsExactStatus(): void
    {
        $user = $this->signInAs('ann');

        $this->walkPeopleRoutes([
            'index GET' => 200, 'add GET' => 200, 'add POST' => 200, 'edit GET' => 200, 'edit POST' => 302,
        ], fn(int $dev) => $this->assignRole($user, 'data_entry', $dev));
    }

    public function testEveryRoutedPeopleActionLetsAReaderReadAndRefusesItTheWrites(): void
    {
        $user = $this->signInAs('ann');

        $this->walkPeopleRoutes([
            'index GET' => 200, 'add GET' => 403, 'add POST' => 403, 'edit GET' => 403, 'edit POST' => 403,
        ], fn(int $dev) => $this->assignRole($user, 'accountant', $dev));
    }

    public function testEveryRoutedPeopleActionRefusesAResident(): void
    {
        $user = $this->signInAs('ann');

        $this->walkPeopleRoutes(
            array_fill_keys(['index GET', 'add GET', 'add POST', 'edit GET', 'edit POST'], 403),
            fn(int $dev) => $this->assignRole($user, 'resident', $dev),
        );
    }

    public function testEveryRoutedPeopleActionAnswers404ToAnAdministratorOfAnotherDevelopment(): void
    {
        $user = $this->signInAs('ann');
        $other = $this->createDevelopment('Other');
        $this->assignRole($user, 'administrator', $other);

        $this->walkPeopleRoutes(
            array_fill_keys(['index GET', 'add GET', 'add POST', 'edit GET', 'edit POST'], 404),
            fn(int $dev) => null,
        );
    }

    public function testEveryRoutedPeopleActionRefusesAUserWithNoAssignment(): void
    {
        $this->signInAs('ann');

        $this->walkPeopleRoutes(
            array_fill_keys(['index GET', 'add GET', 'add POST', 'edit GET', 'edit POST'], 403),
            fn(int $dev) => null,
        );
    }

    public function testEveryRoutedPeopleActionAnswersTheSuperAdministratorWithItsExactStatus(): void
    {
        $root = $this->signInAs('root');
        $this->assignRole($root, 'super_administrator', null);

        $this->walkPeopleRoutes([
            'index GET' => 200, 'add GET' => 200, 'add POST' => 200, 'edit GET' => 200, 'edit POST' => 302,
        ], fn(int $dev) => null);
    }

    /**
     * Every people route refused for the method it does not accept, as an administrator who could use the right one:
     * the exact status, and no state changed (a GET must never create or change anyone).
     */
    public function testEveryPeopleRouteRefusesTheMethodItDoesNotAccept(): void
    {
        $user = $this->signInAs('ann');
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $statuses = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'People') {
                    continue;
                }
                $accepted = (array)($route->defaults['_method'] ?? ['GET']);
                foreach (array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $accepted) as $method) {
                    $dev = $this->createDevelopment('Opposite ' . count($statuses));
                    $this->assignRole($user, 'administrator', $dev);
                    $person = $this->createPerson('Persona ' . count($statuses), [$dev]);
                    $url = str_replace(['{developmentId}', '{id}'], [(string)$dev, (string)$person], $route->template);
                    $this->_sendRequest($url, $method, ['name' => 'Cambiada']);
                    $statuses[$route->defaults['action'] . ' ' . $method] = $this->_response->getStatusCode();
                    $this->assertSame(
                        [['Persona ' . (count($statuses) - 1)]],
                        $this->db()->execute('SELECT name FROM people WHERE id = ?', [$person])->fetchAll(),
                    );
                    $this->assertSame(
                        1,
                        (int)$this->db()->execute('SELECT COUNT(*) FROM person_developments WHERE development_id = ?', [$dev])->fetch()[0],
                    );
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        $this->assertNotEmpty($statuses);
        $this->assertSame([404], array_values(array_unique($statuses)), json_encode($statuses));
        $this->assertArrayHasKey('index POST', $statuses);
        $this->assertArrayHasKey('add DELETE', $statuses);
        $this->assertArrayHasKey('edit PUT', $statuses);
    }

    /**
     * Walk every routed Occupancies action with a fresh development, unit and occupancy per request, and check the
     * exact status.
     *
     * @param array<string, int> $expected Status per `action METHOD`.
     * @param callable(int): void $prepare Called with each fresh development id before its request.
     * @return void
     */
    private function walkOccupancyRoutes(array $expected, callable $prepare): void
    {
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $walked = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'Occupancies') {
                    continue;
                }
                foreach ((array)($route->defaults['_method'] ?? ['GET']) as $method) {
                    $key = $route->defaults['action'] . ' ' . $method;
                    [$dev, $unit, $occupancy] = $this->seedOccupancyIn('Walk ' . count($walked));
                    $prepare($dev);
                    $url = str_replace(
                        ['{developmentId}', '{unitId}', '{id}'],
                        [(string)$dev, (string)$unit, (string)$occupancy],
                        $route->template,
                    );
                    $method === 'POST' ? $this->post($url, []) : $this->get($url);
                    $walked[$key] = $this->_response->getStatusCode();
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        ksort($walked);
        ksort($expected);
        $this->assertSame($expected, $walked);
    }

    /**
     * @param string $name Development name.
     * @return array{int, int, int} Development, unit and open occupancy ids.
     */
    private function seedOccupancyIn(string $name): array
    {
        $dev = $this->createDevelopment($name);
        $unit = $this->seedUnit($dev, null, '1');
        $person = $this->createPerson('Persona ' . $name, [$dev]);
        $this->db()->execute(
            "INSERT INTO occupancies (development_id, unit_id, person_id, role, starts_on, created, modified)
             VALUES (?, ?, ?, 'tenant', '2026-01-01', NOW(), NOW())",
            [$dev, $unit, $person],
        );

        return [$dev, $unit, (int)$this->db()->execute('SELECT max(id) FROM occupancies')->fetch()[0]];
    }

    public function testEveryRoutedOccupancyActionAnswersWritersWithItsExactStatus(): void
    {
        $user = $this->signInAs('ann');

        $this->walkOccupancyRoutes(
            ['add GET' => 200, 'add POST' => 200, 'end POST' => 302],
            fn(int $dev) => $this->assignRole($user, 'data_entry', $dev),
        );
    }

    public function testEveryRoutedOccupancyActionRefusesAReader(): void
    {
        $user = $this->signInAs('ann');

        $this->walkOccupancyRoutes(
            array_fill_keys(['add GET', 'add POST', 'end POST'], 403),
            fn(int $dev) => $this->assignRole($user, 'accountant', $dev),
        );
    }

    public function testEveryRoutedOccupancyActionRefusesAResident(): void
    {
        $user = $this->signInAs('ann');

        $this->walkOccupancyRoutes(
            array_fill_keys(['add GET', 'add POST', 'end POST'], 403),
            fn(int $dev) => $this->assignRole($user, 'resident', $dev),
        );
    }

    public function testEveryRoutedOccupancyActionAnswers404ToAnAdministratorOfAnotherDevelopment(): void
    {
        $user = $this->signInAs('ann');
        $other = $this->createDevelopment('Other');
        $this->assignRole($user, 'administrator', $other);

        $this->walkOccupancyRoutes(array_fill_keys(['add GET', 'add POST', 'end POST'], 404), fn(int $dev) => null);
    }

    public function testEveryRoutedOccupancyActionRefusesAUserWithNoAssignment(): void
    {
        $this->signInAs('ann');

        $this->walkOccupancyRoutes(array_fill_keys(['add GET', 'add POST', 'end POST'], 403), fn(int $dev) => null);
    }

    public function testEveryRoutedOccupancyActionAnswersTheSuperAdministratorWithItsExactStatus(): void
    {
        $root = $this->signInAs('root');
        $this->assignRole($root, 'super_administrator', null);

        $this->walkOccupancyRoutes(['add GET' => 200, 'add POST' => 200, 'end POST' => 302], fn(int $dev) => null);
    }

    /**
     * Every occupancy route refused for the method it does not accept, as an administrator who could use the right one:
     * the exact status, and no state changed (a GET must never create or end anything).
     */
    public function testEveryOccupancyRouteRefusesTheMethodItDoesNotAccept(): void
    {
        $user = $this->signInAs('ann');
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        $statuses = [];
        try {
            foreach (Router::routes() as $route) {
                if (($route->defaults['controller'] ?? null) !== 'Occupancies') {
                    continue;
                }
                $accepted = (array)($route->defaults['_method'] ?? ['GET']);
                foreach (array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $accepted) as $method) {
                    [$dev, $unit, $occupancy] = $this->seedOccupancyIn('Opposite ' . count($statuses));
                    $this->assignRole($user, 'administrator', $dev);
                    $url = str_replace(
                        ['{developmentId}', '{unitId}', '{id}'],
                        [(string)$dev, (string)$unit, (string)$occupancy],
                        $route->template,
                    );
                    $this->_sendRequest($url, $method, ['ends_on' => '2026-09-01']);
                    $statuses[$route->defaults['action'] . ' ' . $method] = $this->_response->getStatusCode();
                    $this->assertSame(
                        [[null, 1]],
                        $this->db()->execute(
                            'SELECT ends_on, COUNT(*) FROM occupancies WHERE development_id = ? GROUP BY ends_on',
                            [$dev],
                        )->fetchAll(),
                    );
                }
            }
        } finally {
            Configure::write('debug', $debug);
        }

        $this->assertNotEmpty($statuses);
        $this->assertSame([404], array_values(array_unique($statuses)), json_encode($statuses));
        $this->assertArrayHasKey('end GET', $statuses);
        $this->assertArrayHasKey('add DELETE', $statuses);
    }
}

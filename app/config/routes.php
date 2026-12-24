<?php
/**
 * Routes configuration.
 *
 * In this file, you set up routes to your controllers and their actions.
 * Routes are very important mechanism that allows you to freely connect
 * different URLs to chosen controllers and their actions (functions).
 *
 * It's loaded within the context of `Application::routes()` method which
 * receives a `RouteBuilder` instance `$routes` as method argument.
 *
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @license       https://opensource.org/licenses/mit-license.php MIT License
 */

use Cake\Routing\Route\DashedRoute;
use Cake\Routing\RouteBuilder;

/*
 * This file is loaded in the context of the `Application` class.
 * So you can use `$this` to reference the application class instance
 * if required.
 */
return function (RouteBuilder $routes): void {
    /*
     * The default class to use for all routes
     *
     * The following route classes are supplied with CakePHP and are appropriate
     * to set as the default:
     *
     * - Route
     * - InflectedRoute
     * - DashedRoute
     *
     * If no call is made to `Router::defaultRouteClass()`, the class used is
     * `Route` (`Cake\Routing\Route\Route`)
     *
     * Note that `Route` does not do any inflections on URLs which will result in
     * inconsistently cased URLs when used with `{plugin}`, `{controller}` and
     * `{action}` markers.
     */
    $routes->setRouteClass(DashedRoute::class);

    // Only explicit routes exist: there are no fallback routes, so a new controller is unreachable until it is routed.
    $routes->scope('/', function (RouteBuilder $builder): void {
        $builder->connect('/', ['controller' => 'Home', 'action' => 'index']);
        $builder->connect('/login', ['controller' => 'Users', 'action' => 'login']);
        $builder->connect('/login/verify', ['controller' => 'Users', 'action' => 'verify', '_method' => ['GET', 'POST']]);
        $builder->connect('/login/enroll', ['controller' => 'Users', 'action' => 'enroll', '_method' => ['GET', 'POST']]);
        $builder->connect('/logout', ['controller' => 'Users', 'action' => 'logout']);
        $builder->connect('/developments', ['controller' => 'Developments', 'action' => 'index', '_method' => 'GET']);

        // Development management: super-administrator only. There is deliberately no delete route (archive instead).
        $builder->connect(
            '/developments/add',
            ['controller' => 'Developments', 'action' => 'add', '_method' => ['GET', 'POST']],
        );
        $managed = ['id' => '[0-9]+', 'pass' => ['id']];
        $builder->connect(
            '/developments/{id}',
            ['controller' => 'Developments', 'action' => 'view', '_method' => 'GET'],
            $managed,
        );
        $builder->connect(
            '/developments/{id}/edit',
            ['controller' => 'Developments', 'action' => 'edit', '_method' => ['GET', 'POST']],
            $managed,
        );
        $builder->connect(
            '/developments/{id}/archive',
            ['controller' => 'Developments', 'action' => 'archive', '_method' => 'POST'],
            $managed,
        );
        $builder->connect(
            '/developments/{id}/unarchive',
            ['controller' => 'Developments', 'action' => 'unarchive', '_method' => 'POST'],
            $managed,
        );

        // Units and their sections (sections are created inline). There is deliberately no delete route for either:
        // a unit is deactivated, and only the super-administrator deletes rows, at the database.
        $units = '/developments/{developmentId}/units';
        $inDevelopment = ['developmentId' => '[0-9]+', 'id' => '[0-9]+'];
        $development = $inDevelopment + ['pass' => ['developmentId']];
        $unit = $inDevelopment + ['pass' => ['developmentId', 'id']];
        $builder->connect($units, ['controller' => 'Units', 'action' => 'index', '_method' => 'GET'], $development);
        $builder->connect(
            $units . '/add',
            ['controller' => 'Units', 'action' => 'add', '_method' => ['GET', 'POST']],
            $development,
        );
        $builder->connect(
            $units . '/sections',
            ['controller' => 'Units', 'action' => 'addSection', '_method' => 'POST'],
            $development,
        );
        $builder->connect($units . '/{id}', ['controller' => 'Units', 'action' => 'view', '_method' => 'GET'], $unit);
        $builder->connect(
            $units . '/{id}/edit',
            ['controller' => 'Units', 'action' => 'edit', '_method' => ['GET', 'POST']],
            $unit,
        );
        $builder->connect(
            $units . '/{id}/activate',
            ['controller' => 'Units', 'action' => 'activate', '_method' => 'POST'],
            $unit,
        );
        $builder->connect(
            $units . '/{id}/deactivate',
            ['controller' => 'Units', 'action' => 'deactivate', '_method' => 'POST'],
            $unit,
        );

        $builder->connect(
            $units . '/{id}/payer',
            ['controller' => 'Units', 'action' => 'payer', '_method' => 'POST'],
            $unit,
        );

        // Occupancies of a unit: create and end. There is deliberately no list (the unit page shows them), no edit and
        // no delete route: an occupancy only ever gets an end date, and history is kept.
        $occupancies = $units . '/{unitId}/occupancies';
        $inUnit = $inDevelopment + ['unitId' => '[0-9]+'];
        $occupancy = $inUnit + ['pass' => ['developmentId', 'unitId', 'id']];
        $builder->connect(
            $occupancies . '/add',
            ['controller' => 'Occupancies', 'action' => 'add', '_method' => ['GET', 'POST']],
            $inUnit + ['pass' => ['developmentId', 'unitId']],
        );
        $builder->connect(
            $occupancies . '/{id}/end',
            ['controller' => 'Occupancies', 'action' => 'end', '_method' => 'POST'],
            $occupancy,
        );

        // People: list, add and edit. There is deliberately no delete route and no route to link an existing person to
        // a development (AD10): shared people come from the migration stage.
        $people = '/developments/{developmentId}/people';
        $person = $inDevelopment + ['pass' => ['developmentId', 'id']];
        $builder->connect($people, ['controller' => 'People', 'action' => 'index', '_method' => 'GET'], $development);
        $builder->connect(
            $people . '/add',
            ['controller' => 'People', 'action' => 'add', '_method' => ['GET', 'POST']],
            $development,
        );
        $builder->connect(
            $people . '/{id}/edit',
            ['controller' => 'People', 'action' => 'edit', '_method' => ['GET', 'POST']],
            $person,
        );

        $assignments = '/developments/{developmentId}/role-assignments';
        $constraints = ['developmentId' => '[0-9]+', 'assignmentId' => '[0-9]+'];
        $builder->connect(
            $assignments,
            ['controller' => 'RoleAssignments', 'action' => 'index', '_method' => 'GET'],
            $constraints + ['pass' => ['developmentId']],
        );
        $builder->connect(
            $assignments,
            ['controller' => 'RoleAssignments', 'action' => 'add', '_method' => 'POST'],
            $constraints + ['pass' => ['developmentId']],
        );
        $builder->connect(
            $assignments . '/{assignmentId}/end',
            ['controller' => 'RoleAssignments', 'action' => 'end', '_method' => 'POST'],
            $constraints + ['pass' => ['developmentId', 'assignmentId']],
        );
    });
};

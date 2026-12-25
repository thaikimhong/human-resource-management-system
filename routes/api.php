<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Router;
use App\Middleware\AuthenticationMiddleware;
use App\Middleware\AuthorizationMiddleware;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Auth\Services\SessionService;
use App\Modules\Department\Controllers\DepartmentController;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Position\Controllers\PositionController;
use App\Modules\Position\Services\PositionService;
use App\Modules\Repositories;
use App\Modules\Role\Role;
use App\Modules\User\Controllers\UserController;
use App\Modules\User\Services\UserService;

// Paths are relative to public/. Every handler returns a JsonResponse.
// $authentication is replaced only by tests of the modules themselves.
return static function (Router $router, Repositories $repositories, ?Middleware $authentication = null): void {
    $sessions = new SessionService($repositories->sessions());
    $authService = new AuthService(
        $repositories->users(),
        $repositories->roles(),
        $sessions,
        $repositories->integrityLock(),
    );
    $auth = new AuthController($authService);

    $departments = new DepartmentController(new DepartmentService(
        $repositories->departments(),
        $repositories->positions(),
        $repositories->users(),
        $repositories->roles(),
        $repositories->integrityLock(),
    ));
    $positions = new PositionController(new PositionService(
        $repositories->positions(),
        $repositories->departments(),
        $repositories->users(),
        $repositories->integrityLock(),
    ));
    $users = new UserController(new UserService(
        $repositories->users(),
        $repositories->roles(),
        $repositories->departments(),
        $repositories->positions(),
        $sessions,
        $repositories->integrityLock(),
    ));

    $authentication ??= new AuthenticationMiddleware($authService);
    $adminOnly = new AuthorizationMiddleware(Role::ADMIN);
    $adminOrManager = new AuthorizationMiddleware(Role::ADMIN, Role::MANAGER);

    // Public: these three routes. Everything else goes inside the protected group.
    $router->get('/', static fn (Request $request): JsonResponse => JsonResponse::success([
        'name' => 'HRMS API',
    ]));
    $router->get('/api/health', static fn (Request $request): JsonResponse => JsonResponse::success([
        'status' => 'ok',
        'time' => date(DATE_ATOM),
    ]));
    $router->post('/api/auth/login', $auth->login(...));

    // Request and response details are on each controller method.
    $router->group('/api', static function (Router $router) use ($auth, $departments, $positions, $users, $adminOnly, $adminOrManager): void {
        $router->post('/auth/logout', $auth->logout(...));
        $router->get('/auth/me', $auth->me(...));

        $router->group('/departments', static function (Router $router) use ($departments, $adminOnly): void {
            $router->get('/', $departments->index(...));
            $router->get('/{id}', $departments->show(...));
            $router->post('/', $departments->store(...), [$adminOnly]);
            $router->put('/{id}', $departments->update(...), [$adminOnly]);
            $router->delete('/{id}', $departments->destroy(...), [$adminOnly]);
        });

        $router->group('/positions', static function (Router $router) use ($positions, $adminOnly): void {
            $router->get('/', $positions->index(...));
            $router->get('/{id}', $positions->show(...));
            $router->post('/', $positions->store(...), [$adminOnly]);
            $router->put('/{id}', $positions->update(...), [$adminOnly]);
            $router->delete('/{id}', $positions->destroy(...), [$adminOnly]);
        });

        // Which users an ADMIN, MANAGER or EMPLOYEE may read is decided in UserService.
        $router->group('/users', static function (Router $router) use ($users, $adminOnly, $adminOrManager): void {
            $router->get('/', $users->index(...), [$adminOrManager]);
            $router->get('/{id}', $users->show(...));
            $router->post('/', $users->store(...), [$adminOnly]);
            $router->put('/{id}', $users->update(...), [$adminOnly]);
            $router->delete('/{id}', $users->destroy(...), [$adminOnly]);
        });
    }, [$authentication]);
};

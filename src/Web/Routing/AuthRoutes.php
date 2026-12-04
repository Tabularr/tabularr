<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Http\Request;
use App\Web\Http\Response;

final class AuthRoutes
{
    public static function register(
        Router $router,
        \App\Web\Controllers\AuthController $authController,
        \App\Web\Controllers\ClaimController $claimController,
    ): void {
        // Authentication (login page + session)
        // GET/POST /login and the claim page are public through PublicRouteRegistry. Every
        // other route here is gated by AuthGuard before dispatch.
        $router->get('/login', fn(Request $r): Response => $authController->login($r));
        $router->post('/login', fn(Request $r): Response => $authController->authenticate($r));
        $router->post('/logout', fn(Request $r): Response => $authController->logout($r));
        $router->get('/ui/session/csrf-token', fn(Request $r): Response => $authController->csrfToken($r));
        $router->get('/ui/session/live-updates-token', fn(Request $r): Response => $authController->renewLiveUpdatesToken());

        // The claim page of a fresh install, public because nobody can sign in before it.
        $router->get('/claim', fn(Request $r): Response => $claimController->show($r));
        $router->post('/claim', fn(Request $r): Response => $claimController->claim($r));
    }
}

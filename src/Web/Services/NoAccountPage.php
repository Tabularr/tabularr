<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * The 503 a page navigation gets while sign-in is on and no account exists.
 *
 * {@see \App\Web\Security\SignInWithoutAccount} holds the steps the page gives. A script or an
 * HTMX request gets the same words as JSON from {@see \App\Web\WebKernel} instead.
 */
final class NoAccountPage
{
    public function __construct(
        private readonly ViewRenderer $viewRenderer,
    ) {}

    public function response(string $cspNonce): Response
    {
        $content = $this->viewRenderer->render('pages/no-account.php', []);
        $html = $this->viewRenderer->render('layout-gate.php', [
            'pageTitle'      => 'Nobody can sign in',
            'contentHtml'    => $content,
            'refreshSeconds' => 0,
            'cspNonce'       => $cspNonce,
        ]);

        return Response::html($html, 503)->withHeader('Cache-Control', 'no-store');
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\BootError;
use App\Web\Http\Response;
use App\Web\Security\ForwardedProto;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\Templating\ViewRenderer;

/**
 * The 500 web/index.php sends when a request failed before {@see \App\Web\WebKernel} could answer.
 *
 * It builds nothing from the container, because the failure may be the container. The page
 * renders through layout-gate.php and names the log the failure went to. web/index.php keeps
 * a bare HTML page for the case where this throws too.
 */
final class StartupFailurePage
{
    /**
     * The page, naming the main log the process `$logScript` writes to.
     *
     * It answers before the network rule, so only a browser on this computer reads the log's
     * folder, which on some installs names an account.
     */
    public static function response(string $logScript): Response
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        $logPath = BootError::mainLogPath($logScript);
        $cspNonce = ResponseHeaderPolicy::mintNonce();
        $renderer = new ViewRenderer(dirname(__DIR__) . '/Views');
        $content = $renderer->render('pages/startup-failed.php', [
            'logPath'  => LoopbackRelay::isOnThisComputerBeforeSettings($server) ? $logPath : basename($logPath),
            'cspNonce' => $cspNonce,
        ]);
        $html = $renderer->render('layout-gate.php', [
            'pageTitle'      => 'Could not start',
            'contentHtml'    => $content,
            'refreshSeconds' => 0,
            'cspNonce'       => $cspNonce,
        ]);

        return (new ResponseHeaderPolicy())->apply(
            Response::html($html, 500)->withHeader('Cache-Control', 'no-store'),
            ForwardedProto::isHttpsBeforeTrustPolicyIsReadable($server),
            $cspNonce,
        );
    }
}

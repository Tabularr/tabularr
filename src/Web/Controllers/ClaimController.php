<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Deployment\ClaimCodeFile;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ClaimCodePlace;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\ClaimGate;
use App\Web\Security\CsrfService;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\LoopbackRelay;
use App\Web\Setup\SetupStep;
use App\Web\Templating\ViewRenderer;

/**
 * The claim page of a fresh install: `GET /claim` asks for the claim code, and `POST /claim`
 * checks it and ends the claim state.
 *
 * It renders through `layout-auth.php`, as the sign-in page does, because the visitor has not
 * proved anything yet. Wrong codes count against the sign-in limit of the visitor's address.
 * Every visitor gets the command that prints the code, except that a visitor on another
 * computer gets none when the file's path could name an account or a folder of the user's.
 */
class ClaimController
{
    /** Shown for every wrong code. */
    private const string WRONG_CODE = 'That is not this install\'s claim code.';

    /** Shown while the sign-in limit, which wrong codes count against, refuses the visitor. */
    private const string TOO_MANY_CODES = 'Too many wrong codes were entered. Try again in %d minutes.';

    /** Shown when the right code's file could not be deleted. */
    private const string NOT_SAVED = 'The code is right, but Tabularr could not save that it was entered. Restart Tabularr and enter the code again. If it happens again, the log names the file it could not change.';

    /**
     * Where the user lands after claiming an install that already has a library, to choose
     * how the app is protected. An install with no library lands on the setup's Welcome,
     * whose Security step holds the same settings.
     */
    private const string AFTER_CLAIM = '/settings/security';

    public function __construct(
        private readonly ClaimGate         $claimGate,
        private readonly ClaimCodeFile     $claimCode,
        private readonly LoginRateLimiter  $loginRateLimiter,
        private readonly AuthPolicyFactory $authPolicyFactory,
        private readonly CsrfService       $csrfService,
        private readonly ViewRenderer      $viewRenderer,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly LoopbackRelay     $loopbackRelay,
        private readonly LibraryRegistry   $libraryRegistry,
        private readonly ?HostPlatform     $platform = null,
    ) {}

    /** GET /claim renders the claim form, or sends a claimed install's visitor to the app. */
    public function show(Request $request): Response
    {
        if (!$this->claimGate->isPending()) {
            return Response::redirect('/', 302);
        }

        return $this->renderClaimPage($request, '');
    }

    /** POST /claim checks the code, and on a match ends the claim state for every worker. */
    public function claim(Request $request): Response
    {
        if (!$this->claimGate->isPending()) {
            return Response::redirect('/', 302);
        }

        $clientIp = $this->authPolicyFactory->clientAddress($this->authPolicyFactory->current())->ip;
        $address = $clientIp !== '' ? $clientIp : 'an unknown address';

        $throttle = $this->loginRateLimiter->check($clientIp);
        $throttle->log($this->resultHandler, __METHOD__);
        if ($throttle->isFailure()) {
            return $this->renderClaimPage($request, sprintf(self::TOO_MANY_CODES, SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES), 429)
                ->withHeader('Retry-After', (string) $this->loginRateLimiter->retryAfterSeconds());
        }

        if (!$this->claimCode->matches($request->getStringInput('code'))) {
            $this->loginRateLimiter->recordFailure($clientIp, '');
            $this->logger->warning(
                sprintf('A wrong claim code was entered from %s.', $address),
                LogCategory::forClass(self::class),
            );

            return $this->renderClaimPage($request, self::WRONG_CODE, 401);
        }

        $completed = $this->claimCode->complete();
        $completed->log($this->resultHandler, __METHOD__);
        if ($completed->isFailure()) {
            return $this->renderClaimPage($request, self::NOT_SAVED, 500);
        }

        $this->loginRateLimiter->recordSuccess($clientIp, '');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $this->csrfService->rotate();
        $this->logger->info(
            sprintf('This install was claimed from %s.', $address),
            LogCategory::forClass(self::class),
        );

        $landing = $this->libraryRegistry->getLibraries() === [] ? SetupStep::Welcome->url(firstRun: true) : self::AFTER_CLAIM;

        return Response::redirect($landing, 303);
    }

    private function renderClaimPage(Request $request, string $error, int $status = 200): Response
    {
        $content = $this->viewRenderer->render('pages/claim.php', [
            'error'     => $error,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'claimPath' => ClaimGate::CLAIM_PATH,
            'codePlace' => $this->codePlace($request),
            'lostData'  => $this->lostData(),
        ]);

        $html = $this->viewRenderer->render('layout-auth.php', [
            'pageTitle'   => 'Claim This Install',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
        ]);

        return Response::html($html, $status);
    }

    /** Where this visitor reads the code, which in a container is a command for the computer that runs it. */
    private function codePlace(Request $request): ClaimCodePlace
    {
        if (ContainerData::current() !== null) {
            return ClaimCodePlace::forContainer($this->claimCode->path(), ContainerRuntime::current()?->isPodman() ?? false);
        }

        return ClaimCodePlace::for(
            $this->claimCode->path(),
            $this->visitorIsOnThisComputer($request),
            $this->platform ?? HostPlatform::current(),
            (string) getenv('HOME'),
            (string) getenv('ProgramData'),
        );
    }

    /** What keeps this container's data when that goes with the container, or null. */
    private function lostData(): ?ContainerData
    {
        $data = ContainerData::current();

        return $data !== null && $data->isLost() ? $data : null;
    }

    /** Whether the visitor is a browser on this computer, by {@see LoopbackRelay::isOnThisComputer()}. */
    private function visitorIsOnThisComputer(Request $request): bool
    {
        return $this->loopbackRelay->isOnThisComputer(
            $request,
            $this->authPolicyFactory->clientAddress($this->authPolicyFactory->current()),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Holds every request of a new install at the claim page until its claim code is entered, when
 * the claim code was turned on before the install's first start.
 *
 * It runs in {@see \App\Web\WebKernel::dispatchRequest()} after the network gate and before
 * {@see AuthGuard}, so a visitor who can reach the app cannot use it, or set its password,
 * without the code an administrator of the machine reads. The claim code is off by default, as
 * {@see ClaimCodeSwitch} says, and then nothing is held whatever the data root holds. An install
 * with no claim code file is never held either, which is every upgraded or claimed install.
 */
final class ClaimGate
{
    /** Where a held request is sent. */
    public const string CLAIM_PATH = '/claim';

    /**
     * The paths a held install still answers: the claim page, and the public probes that
     * read no user data. See {@see PublicRouteRegistry::PUBLIC_PATHS} for each probe's reason.
     *
     * @var list<string>
     */
    public const array ANSWERED_WHILE_HELD = [
        self::CLAIM_PATH,
        '/api/health',
        '/migration-status',
        '/api/v1/openapi.json',
        '/ui/system/tray-activity',
    ];

    /** Set once the install is seen claimed, which never reverts while the server runs. */
    private bool $claimed = false;

    public function __construct(
        private readonly ClaimCodeFile   $claimCode,
        private readonly LoggerInterface $logger,
        private readonly ClaimCodeSwitch $claimCodeSwitch,
    ) {}

    /** Whether this install still waits for its claim code. */
    public function isPending(): bool
    {
        if ($this->claimed) {
            return false;
        }
        // Provisioning removes a code nobody entered while the switch is off, so a file here with
        // the switch off belongs to a start that skipped provisioning, such as a developer's server.
        $this->claimed = !$this->claimCodeSwitch->isOn() || !$this->claimCode->isPending();

        return !$this->claimed;
    }

    /** The answer this request gets instead of the app, or null when it is served as usual. */
    public function holdingResponse(Request $request): ?Response
    {
        if (in_array($request->getPath(), self::ANSWERED_WHILE_HELD, true) || !$this->isPending()) {
            return null;
        }

        $reason = 'This install waits to be claimed. Open it in a browser and enter the claim code.';
        $this->logger->debug('Held ' . LogText::path($request->getPath()) . ' until the install is claimed.', LogCategory::forClass(self::class));
        if (str_starts_with($request->getPath(), PublicRouteRegistry::BEARER_PREFIX)) {
            return V1Responder::problem($request, new Problem(ErrorCode::Forbidden, $reason));
        }
        if ($request->isHtmx()) {
            return (new Response('', 403, []))->withHeader('HX-Redirect', self::CLAIM_PATH);
        }
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => $reason, 'code' => 'claim_required', 'claim_url' => self::CLAIM_PATH], 403);
        }

        return Response::redirect(self::CLAIM_PATH, $request->getMethod() === 'GET' ? 302 : 303);
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Api\HeldCalls;

use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Auth\AuthAttemptKind;
use App\Auth\LoginAttemptRepository;
use App\Config\AppDataRoot;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\SettingsRegistry;
use App\Core\Background\WorkPauseReason;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Files\AppDiskSpace;
use App\Core\Files\FolderListing;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Net\IpRange;
use App\Core\Net\ServerNetworks;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderCallers;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderHostAddresses;
use App\Web\PlexProvider\PlexProviderKeyFile;
use App\Web\PlexProvider\PlexProviderServers;
use App\Web\Routing\HookRoutes;
use App\Web\Runtime\RequestTimingPolicy;
use App\Web\Runtime\SlowRequestNames;
use App\Web\Security\ApiCors;
use App\Web\Security\ApiTokenFingerprint;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthRequirement;
use App\Web\Security\ClaimGate;
use App\Web\Security\ClientAddress;
use App\Web\Security\DesktopShellIpc;
use App\Web\Security\ForwardedProto;
use App\Web\Security\HostNameGuard;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\NetworkAccess;
use App\Web\Security\NetworkAccessDecision;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\OversizedBodyGuard;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Security\RefusedHostNames;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\Security\RuntimeKeyFile;
use App\Web\Services\IconProxyUrls;
use App\Web\Services\MigrationGate;

/**
 * The classes a web worker needs from the moment a trigger's call reaches it until the call is kept
 * and answered.
 *
 * pacman removes the program's files before it writes the new ones, and the old server's workers go
 * on in memory meanwhile. A class that a worker would load for the first time in those seconds is
 * not there, the request fails, and the webhook is lost, because Sonarr, Radarr, Lidarr, and Bazarr
 * send one once. So a worker loads them all when it starts, before it takes a request, see
 * {@see \App\Web\WebKernel::warmWorker()}. `KernelHeldCallTest` fails with the name of a class that
 * is missing here.
 */
final class HeldCallClasses
{
    /** @var list<class-string> */
    private const array NAMES = [
        ApiToken::class,
        ApiTokenService::class,
        AuthAttemptKind::class,
        LoginAttemptRepository::class,
        AppDataRoot::class,
        ClaimCodeFile::class,
        ClaimCodeSwitch::class,
        SettingsRegistry::class,
        WorkPauseReason::class,
        WorkerActivity::class,
        AppDiskSpace::class,
        FolderListing::class,
        InputNulByteRefusals::class,
        ContainerRuntime::class,
        IpRange::class,
        ServerNetworks::class,
        UrlRedactor::class,
        Cast::class,
        Json::class,
        ApiAuthGuard::class,
        HeldCallGate::class,
        HeldCallStore::class,
        ErrorCode::class,
        Problem::class,
        V1Responder::class,
        Response::class,
        PlexProviderActivity::class,
        PlexProviderCallers::class,
        PlexProviderGate::class,
        PlexProviderHostAddresses::class,
        PlexProviderKeyFile::class,
        PlexProviderServers::class,
        HookRoutes::class,
        RequestTimingPolicy::class,
        SlowRequestNames::class,
        ApiCors::class,
        ApiTokenFingerprint::class,
        AppHostNames::class,
        AuthMethod::class,
        AuthPolicy::class,
        AuthRequirement::class,
        ClaimGate::class,
        ClientAddress::class,
        DesktopShellIpc::class,
        ForwardedProto::class,
        HostNameGuard::class,
        LoginRateLimiter::class,
        NetworkAccess::class,
        NetworkAccessDecision::class,
        NetworkAccessGuard::class,
        OversizedBodyGuard::class,
        PlainHttpVisitor::class,
        PublicRouteRegistry::class,
        RefusedHostNames::class,
        ResponseHeaderPolicy::class,
        RuntimeKeyFile::class,
        IconProxyUrls::class,
        MigrationGate::class,
    ];

    private function __construct() {}

    public static function load(): void
    {
        foreach (self::NAMES as $name) {
            // An enum and an interface answer false here and are loaded all the same.
            class_exists($name);
        }
    }
}

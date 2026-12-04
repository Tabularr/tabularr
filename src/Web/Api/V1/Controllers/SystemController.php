<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\AppVersion;
use App\Core\Health\SystemHealthService;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Resources\HealthResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\SystemSummaryReader;

/**
 * `/api/v1/system`: the running build, the caller as the API sees it, the installation's
 * health, and the summary a dashboard tile shows.
 */
final class SystemController
{
    /** Shown until 1.0, when v1 only gains. See API.md "Versioning". */
    public const string STABILITY = 'preview';

    public function __construct(
        private readonly V1Auth $auth,
        private readonly SystemHealthService $systemHealth,
        private readonly SystemSummaryReader $summaryReader,
    ) {}

    /** `GET /api/v1/system/status`, with `system:read`. */
    public function status(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'system:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }

        return V1Responder::data($request, [
            'version' => AppVersion::full(),
            'build'   => AppVersion::build(),
            'commit'  => AppVersion::commit(),
            'api'     => ['version' => 'v1', 'stability' => self::STABILITY],
            'time'    => Timestamp::now(),
            'caller'  => $caller->toArray(),
        ]);
    }

    /**
     * `GET /api/v1/system/health`, with `system:read`: the issues Settings, Status lists, which
     * a monitoring script can alert on by `status`.
     */
    public function health(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'system:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }

        return V1Responder::data($request, HealthResource::toArray($this->systemHealth->issues()));
    }

    /**
     * `GET /api/v1/system/summary`, with `system:read`: every number a dashboard tile shows,
     * in one call. It counts and names no file, so it needs no other scope.
     */
    public function summary(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'system:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }

        $summary = $this->summaryReader->read();
        if ($summary->isFailure()) {
            return V1Read::failed($request, 'summary');
        }

        return V1Responder::data($request, $summary->getValue());
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Config\AppDataRoot;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `GET /api/v1/openapi.json`: the API's OpenAPI description, served to anybody.
 *
 * The file is `api/openapi.json`, which `tools/openapi-build.php` writes from
 * `api/openapi.yaml`. It is read per request, so a worker serves the file the tree holds.
 */
final class SpecController
{
    public const string SPEC_PATH = 'api/openapi.json';

    public function openapi(Request $request): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []) ?? JsonBody::refuseAny($request);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $path = AppDataRoot::programRoot() . '/' . self::SPEC_PATH;
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false || $json === '') {
            return V1Responder::problem($request, new Problem(ErrorCode::Unavailable, 'The API description is missing from this install.'));
        }

        return V1Responder::document($request, $json);
    }
}

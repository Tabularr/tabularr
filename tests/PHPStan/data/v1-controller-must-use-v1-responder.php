<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\V1Controllers;

use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class ControllerUsingTheOldEnvelope
{
    public function ok(): Response
    {
        return ApiResponder::ok(['a' => 1]);
    }

    public function json(): Response
    {
        return Response::json(['a' => 1]);
    }
}

final class ControllerUsingV1Responder
{
    public function ok(Request $request): Response
    {
        return V1Responder::data($request, ['a' => 1]);
    }
}

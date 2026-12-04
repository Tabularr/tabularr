<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\UiControllers;

use App\Web\Http\ApiResponder;
use App\Web\Http\Response;

final class UiController
{
    public function ok(): Response
    {
        return ApiResponder::ok(['a' => 1]);
    }
}

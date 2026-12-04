<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Connections\Servarr\Models\ServarrReleaseTarget;

/** Builds a verified release target from request-local values. */
final class ServarrReleaseTargetFactory
{
    /** @param array<string, ServarrQualityChoice> $choices */
    public function create(int $id, ServarrContext $context, ServarrApiFile $file, array $choices): ServarrReleaseTarget
    {
        return new ServarrReleaseTarget($id, $context, $file, $choices);
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Library\ValueObjects\ScanGates;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Problem;
use App\Web\Http\Request;

/**
 * Reads the optional body of a library scan or a title rescan, whose one field `mode` names
 * the scan the UI's buttons offer.
 *
 * `scan` finds what changed and fills what a new file lacks, Scan Libraries. `scan_and_update`
 * also refreshes every title's media manager and media server data, Scan & Update.
 */
final class V1ScanRequest
{
    /** @var non-empty-list<string> */
    public const array MODES = ['scan', 'scan_and_update'];

    /** The gates of the mode the body names, or of `$default` when it names none. */
    public static function gates(Request $request, string $default): ScanGates|Problem
    {
        $body = JsonBody::optionalFromRequest($request, ['mode']);
        if ($body instanceof Problem) {
            return $body;
        }
        $fields = new BodyFields($body);
        $mode = $fields->oneOf('mode', self::MODES);
        $problem = $fields->problem();
        if ($problem !== null) {
            return $problem;
        }

        return ($mode ?? $default) === 'scan' ? ScanGates::scan() : ScanGates::scanAndUpdate();
    }
}

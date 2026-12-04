<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NulByteSweep;

/**
 * The refusals of the texts with a NUL byte that the request being handled carried, held until the
 * web kernel logs them at the end of the request.
 *
 * A request's fields and the JSON inside them are swept where they are decoded, by
 * {@see \App\Web\Http\Request}, {@see \App\Web\Http\RequestBody}, and {@see RequestJson}, which
 * are values and static helpers with no log of their own, so each sweep hands its refusals here,
 * and {@see \App\Web\WebKernel} takes them after the response is made and after the work a sent
 * response carries, under the request's log id. At most {@see MOST_HELD} are held, and the rest
 * are counted in one more line, so a process that never takes them, such as a command-line tool
 * that decodes a value through {@see RequestJson}, holds a bounded list.
 */
final class InputNulByteRefusals
{
    /** The most refusals held at once. */
    public const int MOST_HELD = 100;

    /** @var list<Result<string>> */
    private static array $held = [];

    private static int $notHeld = 0;

    private function __construct() {}

    /** Holds the refusals of a sweep, if it left anything out. */
    public static function hold(NulByteSweep $sweep): void
    {
        foreach ($sweep->refusals as $refusal) {
            if (count(self::$held) < self::MOST_HELD) {
                self::$held[] = $refusal;
            } else {
                self::$notHeld++;
            }
        }
    }

    /**
     * Every refusal held since the last take, and one more for those past {@see MOST_HELD}, which
     * are then forgotten.
     *
     * @return list<Result<mixed>>
     */
    public static function take(): array
    {
        $taken = self::$held;
        if (self::$notHeld > 0) {
            $taken[] = Result::invalidArgumentFailure(
                sprintf('%s more texts with a NUL byte were left out of the request, and only the first %d are logged.', number_format(self::$notHeld), self::MOST_HELD),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        self::$held = [];
        self::$notHeld = 0;

        return $taken;
    }
}

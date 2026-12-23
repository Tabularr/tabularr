<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;

/**
 * What the row of a split or a trim says of the seconds Exact Cuts re-encoded, and how a reader of a
 * stored row tells such a file, whose video did change although its format did not.
 */
final class ExactCutSentence
{
    private const string START = '*Exact Cuts* re-encoded ';

    private function __construct() {}

    /** @param non-empty-list<string> $each the seconds at each cut, such as "2.2 seconds at 22:05.4" */
    public static function of(array $each): string
    {
        return NameMark::fromStars(self::START) . ListWords::joined($each) . '.';
    }

    /** Whether a line of a row's report says that Exact Cuts re-encoded seconds of the video. */
    public static function isIn(string $line): bool
    {
        return str_contains(NameMark::plain($line), NameMark::plain(NameMark::fromStars(self::START)));
    }
}

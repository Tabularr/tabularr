<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Logging\LogText;

/**
 * A task run's sentence as a place other than Run Info shows it: the Task Dashboard row, a chat
 * notification's facts, and the desktop app's notification. Each closing note already names at
 * most three things, so a sentence passes {@see self::SHOWN} characters only when a tool's output
 * or a long path is in it, and the place cuts it there at a word, with an ellipsis, because Run
 * Info shows the whole sentence.
 */
final class RunSentence
{
    /**
     * The most characters of a run's sentence a place other than Run Info shows. The desktop
     * app's `desktop-notify.js` cuts its notification at the same length.
     */
    public const int SHOWN = 600;

    private function __construct() {}

    /**
     * The sentence whole, or cut at the last space before {@see SHOWN} characters with an
     * ellipsis, with each direction override a name in it holds written as its escape, so the
     * words after the name keep their direction.
     */
    public static function shown(string $sentence): string
    {
        $sentence = LogText::directionSafe($sentence);
        if (mb_strlen($sentence) <= self::SHOWN) {
            return $sentence;
        }
        $cut = mb_substr($sentence, 0, self::SHOWN);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > intdiv(self::SHOWN, 2)) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " ,;") . '…';
    }
}

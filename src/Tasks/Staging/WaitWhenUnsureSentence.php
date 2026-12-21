<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\NameMark;

/**
 * The sentence a task gives when Finished Output's Wait When Unsure keeps its output in Staged
 * Files, such as "Finished Output is Wait When Unsure, and the cut at 10:28 can be in a dark
 * scene, so the parts wait in Staged Files.", and the reason alone that the Staged Files page
 * shows of it, such as "The cut at 10:28 can be in a dark scene.", because that page already shows
 * that the output waits.
 *
 * The task monitor shows the whole sentence, and a row of Staged Files is stored with it, so the
 * page takes the reason back out of the stored sentence by the frame this class writes, which also
 * reads the rows that waited before the page showed only the reason. Each task's reason is a clause
 * that starts with a plain word, such as "the" or "no", so its first letter is the one made a
 * capital.
 */
final class WaitWhenUnsureSentence
{
    private const string FRAME_START = NameMark::OPEN . 'Finished Output' . NameMark::CLOSE . ' is ' . NameMark::OPEN . 'Wait When Unsure' . NameMark::CLOSE . ', and ';

    private const string FRAME_END = ' in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . '.';

    private const string BEFORE_WHAT_WAITS = ', so ';

    /**
     * The whole sentence, which the task monitor shows.
     *
     * @param string $unsure what the task is unsure of, a clause such as "the cut at 10:28 can be
     *        in a dark scene"
     * @param string $waits what waits, such as "the parts wait"
     */
    public static function of(string $unsure, string $waits): string
    {
        return self::FRAME_START . $unsure . self::BEFORE_WHAT_WAITS . $waits . self::FRAME_END;
    }

    /**
     * The reason alone, as a sentence of its own, when `$reviewReason` is such a sentence, and
     * `$reviewReason` as it is otherwise, such as the reason a split with a subtitle file whose
     * times cannot be moved waits whatever Finished Output says.
     */
    public static function reasonOf(string $reviewReason): string
    {
        if (!str_starts_with($reviewReason, self::FRAME_START) || !str_ends_with($reviewReason, self::FRAME_END)) {
            return $reviewReason;
        }
        $framed = substr($reviewReason, strlen(self::FRAME_START), -strlen(self::FRAME_END));
        // What waits names no clause of its own, so the last ", so " ends the reason.
        $end = strrpos($framed, self::BEFORE_WHAT_WAITS);
        if ($end === false || $end === 0) {
            return $reviewReason;
        }

        $reason = substr($framed, 0, $end);

        return mb_strtoupper(mb_substr($reason, 0, 1)) . mb_substr($reason, 1) . '.';
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Utils\SettingsPath;
use App\Library\FileUse\FileUseCause;

/**
 * The check of Skip Files in Use that deferred a file, kept as the code of the file's report, so
 * the task monitor's row says in its tooltip which check found the file in use and where that
 * check is set, and a person learns the checks exist and where to turn one off.
 *
 * The code holds the cause rather than the sentence, so the sentence is written when the row is
 * drawn and an older run's row reads the same. A deferral that no check made, such as a hard link
 * the policy skips, gets no code.
 */
final class FileUseCheckReport
{
    /** The start of the code of a report deferred by a check, followed by the cause's value. */
    public const string CODE_PREFIX = 'file_use:';

    /** The settings section that turns each check on and off. */
    public const string SECTION = 'File Use Checks';

    /** The code a report deferred for `$cause` carries, or '' when no check of Skip Files in Use makes that cause. */
    public static function code(FileUseCause $cause): string
    {
        return $cause->checkName() === null ? '' : self::CODE_PREFIX . $cause->value;
    }

    /**
     * The tooltip of a row whose report a check deferred, which names the check and where it is
     * set, or '' for every other report.
     */
    public static function tooltip(?FileReport $report): string
    {
        if ($report === null || !str_starts_with($report->code, self::CODE_PREFIX)) {
            return '';
        }
        $check = FileUseCause::tryFrom(substr($report->code, strlen(self::CODE_PREFIX)))?->checkName();
        if ($check === null) {
            return '';
        }

        return sprintf(
            '%s found the file in use. It is one of the checks of Skip Files in Use, set at %s.',
            $check,
            SettingsPath::Tasks->then(self::SECTION),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\DurationFormatter;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\Batch\Locking\FolderClaim;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Manage\MovedAlong;

/**
 * Whether a file below a title folder is in use, for a task that moves the whole folder.
 *
 * A task that renames a title folder moves every file in it, the files outside its selection
 * included, so the check that a file is free has to cover each of them before the folder moves,
 * and not only the files the run picked. The first file found in use defers the whole title, with
 * a reason that names that file, and a retry of the title once it is free moves the folder.
 */
final readonly class TitleFolderFileUse
{
    public function __construct(private FileUseInspector $inspector) {}

    /**
     * The first file below `$titlePath` that another program is using, with the check's answer,
     * or null when every file is free.
     *
     * @return array{path: string, verdict: FileUseVerdict}|null
     */
    public function firstInUse(string $titlePath): ?array
    {
        foreach (MovedAlong::filesBelow($titlePath) as $path) {
            $verdict = $this->inspector->inspect($path);
            if ($verdict->isInUse()) {
                return ['path' => $path, 'verdict' => $verdict];
            }
        }

        return null;
    }

    /**
     * The outcome each file of a title gets when the file at `$path` holds its folder, whose row
     * names the file and what the check found, such as the media server that plays it.
     */
    public static function deferral(string $path, FileUseVerdict $verdict): ProcessOutcome
    {
        $sentence = self::sentence($path, $verdict);

        return ProcessOutcome::deferred($verdict->cause, $verdict->connectionType, $sentence)
            ->withReport(FileReport::summary('Deferred: the title folder waits for ' . basename($path) . ', which is in use, because ' . FileUseCheckReport::because($verdict->describe()))
                ->withCode(FileUseCheckReport::code($verdict->cause)));
    }

    /** The outcome each file of a title gets when another run kept a file in its folder for as long as this one waited. */
    public static function heldByAnotherRun(string $titlePath, FolderClaim $claim): ProcessOutcome
    {
        $sentence = self::heldSentence($titlePath, $claim);

        return ProcessOutcome::deferred(FileUseCause::Other, reason: $sentence)
            ->withReport(FileReport::summary($claim->inWork === $titlePath ? 'Deferred: another task is moving the title folder' : 'Deferred: the title folder waits for ' . basename($claim->inWork)));
    }

    /** The reason the title waits, which names the file another run works on and how long this run waited for it. */
    public static function heldSentence(string $titlePath, FolderClaim $claim): string
    {
        return 'The title folder moves only when no other task works on a file in it, and '
            . ($claim->inWork === $titlePath ? 'another task was still moving the folder' : 'another task still worked on the file ' . basename($claim->inWork))
            . ' after ' . DurationFormatter::words($claim->waitedSeconds) . '.';
    }

    /** The reason the title waits, which names the file in use and what the check found. */
    public static function sentence(string $path, FileUseVerdict $verdict): string
    {
        return 'The title folder moves only when every file in it is free, and the file ' . basename($path) . ' is in use: ' . $verdict->describe() . '.';
    }
}

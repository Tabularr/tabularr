<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;
use App\Core\Utils\NameMark;

/**
 * Why a task left one part of a file, such as one subtitle track, as it was, which
 * {@see TaskSkip::fromNotes()} gathers into the reason for the whole file.
 *
 * `$cause` is the task's declared reason, worded for the whole file, such as "Tesseract's English
 * model is not installed", and heads the file's report when every note of the file gives it.
 * `$line` names the part and its cause, such as "Subtitle 2 is tagged undetermined", and is shown
 * when the notes of the file give different causes. `$step` is what a person does about the cause,
 * such as where to install the model, which the report says once after the cause or the lines,
 * so it reads on its own. The step writes each name of a button, an option, a page, or a task
 * between asterisks, and carries it in a {@see NameMark}, which the page draws in semibold.
 */
#[ScriptTaskApi('Why a task left one part of a file, gathered into the reason for the whole file.')]
final readonly class SkipNote
{
    public FileReportDetail $line;

    /** The step to take, with each name it writes between asterisks carried in its mark. */
    public string $step;

    public function __construct(
        public TaskSkip  $cause,
        FileReportDetail|string $line,
        string    $step = '',
    ) {
        $this->line = \is_string($line) ? FileReportDetail::text($line) : $line;
        $this->step = NameMark::fromStars($step);
    }

    /**
     * The notes as the details of a report that lists each part: every note's line, then each step
     * once, because parts left for one cause share its step.
     *
     * @param list<SkipNote> $notes
     * @return list<FileReportDetail>
     */
    public static function details(array $notes): array
    {
        $steps = [];
        foreach ($notes as $note) {
            $step = trim($note->step);
            if ($step !== '') {
                $steps[$step] = FileReportDetail::text($step);
            }
        }

        return [...array_map(static fn(SkipNote $note): FileReportDetail => $note->line, $notes), ...array_values($steps)];
    }
}

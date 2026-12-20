<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;

/**
 * One of a task's own reasons for leaving a file as it was, filled in for one file.
 *
 * The task declares the reason as a string constant carrying {@see SkipReason}, and builds
 * it here with `TaskSkip::of(self::NAME, track: 3, language: 'French')`. Each named value
 * fills the `{name}` placeholder of the same name, so the text the task monitor shows stays
 * specific while the manual page lists the declared text. `ItemResult` and `ProcessOutcome`
 * take it wherever they take a report.
 */
#[ScriptTaskApi('A task\'s own reason for leaving a file, filled in for that file.')]
final readonly class TaskSkip
{
    /** A placeholder: a camel-case name in braces, spelled as its named argument is. */
    public const string PLACEHOLDER = '/\{([a-z][a-zA-Z0-9]*)\}/';

    /**
     * @param list<FileReportDetail> $details
     * @param array<string, mixed> $adjustment
     */
    private function __construct(
        public string $reason,
        public array  $details = [],
        public string $code = '',
        public array  $adjustment = [],
    ) {}

    /**
     * The declared reason with each placeholder filled. An int prints as a count, with its
     * thousands separators, and a placeholder with no value is left as written.
     */
    public static function of(string $declared, string|int ...$values): self
    {
        return new self(self::filled($declared, $values));
    }

    /**
     * The reason for a file whose parts the task left, one {@see SkipNote} for each part, so the
     * line the task monitor highlights names the cause the person needs.
     *
     * Where every note gives the same cause, that cause is the reason, followed by the details the
     * cause carries and each step once, because a general sentence such as "No track can be
     * converted" over a cause the person can act on puts the cause where it is not read. Where the
     * notes give different causes, the reason is `$declared`, which says how many parts were left
     * and for how many causes through its `{count}` and `{reasons}` placeholders, followed by each
     * note's line and then each step once. A note may stand for several parts, such as every track
     * left for one cause, and the task then passes the number of parts as `count`, which `{count}`
     * shows in place of the number of notes.
     *
     * @param list<SkipNote> $notes
     */
    public static function fromNotes(string $declared, array $notes, string|int ...$values): self
    {
        $causes = [];
        $steps = [];
        foreach ($notes as $note) {
            $causes[$note->cause->reason] ??= $note->cause;
            $step = trim($note->step);
            if ($step !== '') {
                $steps[$step] = FileReportDetail::text($step);
            }
        }
        if (\count($causes) === 1) {
            $cause = reset($causes);
            $details = [];
            foreach ($notes as $note) {
                foreach ($note->cause->details as $detail) {
                    $details[Json::encodeValue($detail->toArray()) ?? $detail->text] = $detail;
                }
            }

            return new self($cause->reason, [...array_values($details), ...array_values($steps)], $cause->code, $cause->adjustment);
        }

        return new self(self::filled($declared, ['count' => \count($notes), ...$values, 'reasons' => \count($causes)]), SkipNote::details($notes));
    }

    /**
     * The declared reason with each placeholder filled. An int prints as a count, with its
     * thousands separators, and a placeholder with no value is left as written.
     *
     * @param array<array-key, string|int> $values
     */
    private static function filled(string $declared, array $values): string
    {
        // A name the declaration writes between asterisks is marked before the values go in, so a
        // value, such as a file name, is never read for asterisks.
        $declared = NameMark::fromStars($declared);
        $reason = preg_replace_callback(
            self::PLACEHOLDER,
            static function (array $match) use ($values): string {
                $value = $values[$match[1]] ?? null;

                return \is_int($value) ? CountFormatter::format($value) : ($value ?? $match[0]);
            },
            $declared,
        );

        return $reason ?? $declared;
    }

    /**
     * The placeholder names a declared reason holds, in order and once each.
     *
     * @return list<string>
     */
    public static function placeholders(string $declared): array
    {
        preg_match_all(self::PLACEHOLDER, $declared, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function withDetail(FileReportDetail $detail): self
    {
        return new self($this->reason, [...$this->details, $detail], $this->code, $this->adjustment);
    }

    /** The code of an action the task monitor offers on the file, see {@see FileReport::withCode()}. */
    public function withCode(string $code): self
    {
        return new self($this->reason, $this->details, $code, $this->adjustment);
    }

    /**
     * The skip with what the task's adjustment opens on, such as the timeline of a split the task
     * would not make, see {@see FileReport::withAdjustment()}.
     *
     * @param array<string, mixed> $adjustment
     */
    public function withAdjustment(array $adjustment): self
    {
        return new self($this->reason, $this->details, $this->code, $adjustment);
    }

    /** The report the task monitor shows: the reason as the summary, then the details. */
    public function report(): FileReport
    {
        $report = FileReport::summary($this->reason);
        foreach ($this->details as $detail) {
            $report = $report->withDetail($detail);
        }

        $report = $this->code === '' ? $report : $report->withCode($this->code);

        return $this->adjustment === [] ? $report : $report->withAdjustment($this->adjustment);
    }
}

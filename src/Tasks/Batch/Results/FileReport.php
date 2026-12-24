<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Connections\Registry\ConnectionNotAsked;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\VisibleText;
use App\Library\Files\WrittenStamp;

/**
 * What a run did to one file, in words: a one-line summary and the details under it.
 *
 * It rides on a {@see ProcessOutcome} and is stored as `runtime.job_files.report_json`,
 * and the task monitor shows the summary under the file's name and the details with the
 * Details toggle on. Every result carries one. A change says what changed, a match what
 * matched, a skip or a failure its reason, and a file the task looked at and left alone
 * says why. docs/TASK_FILE_REPORTS.md "The contract" states the contract for each result type.
 *
 * The summary is text a person reads, worded by CODING_STANDARDS "File reports". A path,
 * an id or command output goes into an `output` detail, so the failures box can group
 * files by their summary.
 */
#[ScriptTaskApi('Every result says what happened to the file.')]
final readonly class FileReport
{
    /** The stored shape's version, so a later shape can still read an older row. */
    public const int VERSION = 1;

    /** Why the engine passed over a file before the task looked at it. */
    public const string REASON_NOT_FOUND = 'File not found';
    public const string REASON_HIDDEN = 'Hidden file';
    public const string REASON_IN_USE = 'In use by another program';
    public const string REASON_PROCESSED = 'Already processed by this task';
    public const string REASON_FILTERED = 'Excluded by the filter';
    public const string REASON_STAGED = 'Output is waiting in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE;
    /**
     * Why a task that changes files passes over a file whose output from another task waits, with
     * that task's name, because the change would leave the waiting output with no original to
     * replace.
     */
    public const string REASON_STAGED_BY_OTHER_TASK = 'The output of %s is waiting in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ', so accept or reject it first';
    public const string REASON_RUN_TIME_LIMIT = 'Not reached before the time limit per run';
    /** Why a file whose work the run limit stopped is left for the next run, which does it from the start. */
    public const string REASON_RUN_TIME_LIMIT_STOPPED = 'Stopped at the time limit per run';
    /** What a file says that an earlier step of its work had changed when the run limit stopped a later one. */
    public const string CHANGED_BEFORE_RUN_TIME_LIMIT = 'Changed, but not finished before the time limit per run';
    /** What such a file says when a Stop ended the later step. */
    public const string CHANGED_BEFORE_CANCEL = 'Changed, but not finished before the run was canceled';
    public const string REASON_OUTSIDE_LIBRARY = 'Outside every library';
    public const string REASON_GONE_BEFORE_CHANGE = 'Moved or deleted before the change started';
    public const string REASON_DISC_TREE = 'Inside a disc folder, which stays whole';

    /**
     * Why a file was left when a tool it needs is there but cannot run, with the tool's label for
     * `%s`. The tool's own diagnosis, such as a desktop build where the command-line one belongs,
     * follows as a detail. A tool that is not installed gives that diagnosis as the reason itself.
     */
    public const string REASON_TOOL_CANNOT_RUN = '%s cannot run';

    /** Why the run left out a file that moved before the run reached it. A detail says where it is now. */
    public const string REASON_IN_TRASH = 'Moved to the trash before the run reached it';
    public const string REASON_LEFT_FOLDERS = 'Moved out of the folders of this run';
    public const string REASON_LEFT_LIBRARIES = 'Moved out of every library';
    public const string REASON_NOW_READ_ONLY = 'Moved to a library that is read only';
    public const string REASON_OTHER_KIND = 'Now a kind of file this task does not take';
    public const string REASON_NOW_FILTERED = 'Moved to a place the filters of this run leave out';
    public const string REASON_REPLACED = 'Another file took its place, and this task leaves that one alone';
    public const string REASON_LISTED_ALREADY = 'This run works on the file at its new place already';
    public const string REASON_OTHER_RUN_HAS_IT = 'Another run of this task has the file at its new place';

    /** The code of a skip the user asked for by rejecting the file's staged output. */
    public const string CODE_REJECTED = 'rejected';

    /** The code of a skip because the output of another task waits for the file in Staged Files. */
    public const string CODE_STAGED_BY_OTHER_TASK = 'staged_by_other_task';

    /** The code of a dry run's file whose NFO file Compare shows as it is and as it would be. */
    public const string CODE_NFO_COMPARE = 'nfo_compare';

    /**
     * The code of a file that went to the trash with a video, such as an NFO file, whose summary
     * {@see movedToTheTrashWith()} writes and whose video {@see trashedWithVideo()} reads, so the
     * monitor says where its copy went.
     */
    public const string CODE_TRASHED_WITH = 'trashed_with';

    /** The start of the summary of a file that went to the trash with a video. */
    private const string MOVED_TO_THE_TRASH_WITH = 'Moved to the trash with ';

    /**
     * The code of a file whose whole name the monitor shows, wrapping rather than cut at the
     * row's edge, with its details always shown, because the name itself is what the result
     * is about, as with a name Shorten Long Paths for Windows shortened or could not shorten enough.
     */
    public const string CODE_WHOLE_NAME = 'whole_name';

    /**
     * `code` names a report the monitor offers an action on, such as Allow Again on a
     * rejection skip, or one it draws in its own way, such as a whole name, and is empty for
     * every other report.
     *
     * `subject` names what the row stands for when that is more than its file, such as the
     * series a row of a task that works on whole titles stands for, and the monitor shows it in
     * place of the file's name. It is empty for a row that stands for its file.
     *
     * `adjustment` is what the adjustment a task's #[Task] attribute declares reads to open on the
     * file, such as a split's timeline with its cuts and the candidates the detection found, and
     * the Staged Files page and the task monitor show nothing of it themselves. Its `kind` names the
     * kind of adjustment, and a task that declares several kinds puts the data of each other kind
     * in `also`, a list whose entries name their own `kind`, which {@see adjustmentOf()} reads. It
     * is empty for a file whose task offers no adjustment.
     *
     * `written` is the time and size of the file a row that stands for no library file wrote,
     * such as Write NFO Files' row of a `tvshow.nfo`, read right after the write. The task
     * monitor's Written File dialog compares the file with it, and it is null for every other
     * report.
     *
     * `subtitleOutputs` are the subtitle tracks the run wrote into the row's video, which the task
     * monitor and Staged Files offer to view, compare, and edit, and it is empty for a run that
     * wrote none.
     *
     * `forConnection` says that the file failed only because the run could not read a connection,
     * which the run's closing line names. The run counts such files, and the report does not store it.
     *
     * @param list<FileReportDetail> $details
     * @param array<string, mixed> $adjustment
     * @param list<SubtitleOutput> $subtitleOutputs
     * @param list<OutputCues> $outputCues How many cues each subtitle output holds, which Staged Files shows in its Outputs table.
     */
    public function __construct(
        public string $summary,
        public array  $details = [],
        public string $code = '',
        public string $subject = '',
        public ?WrittenStamp $written = null,
        public array  $adjustment = [],
        public array  $subtitleOutputs = [],
        public bool   $forConnection = false,
        public array  $outputCues = [],
    ) {}

    /** The name of the task whose waiting output a skip's reason names, or '' for a reason that names none. */
    public static function stagedTaskOf(string $summary): string
    {
        [$before, $after] = explode('%s', self::REASON_STAGED_BY_OTHER_TASK, 2);

        return str_starts_with($summary, $before) && str_ends_with($summary, $after)
            ? substr($summary, strlen($before), -strlen($after))
            : '';
    }

    /**
     * A report that is one line. A message of several lines, such as a failure carrying a
     * command's output, keeps its first line as the summary and the rest as output.
     */
    public static function summary(string $summary): self
    {
        $lines = preg_split('/\R/u', trim(VisibleText::validUtf8($summary)), 2) ?: [''];
        $report = new self(trim($lines[0]));
        $rest = trim($lines[1] ?? '');

        return $rest === '' ? $report : $report->withDetail(FileReportDetail::output($rest));
    }

    /** The report of a file that went to the trash with the video `$video`, a file name. */
    public static function movedToTheTrashWith(string $video): self
    {
        return self::summary(self::MOVED_TO_THE_TRASH_WITH . $video)->withCode(self::CODE_TRASHED_WITH);
    }

    /** The file name of the video the file went to the trash with, or null for any other report. */
    public function trashedWithVideo(): ?string
    {
        return $this->code === self::CODE_TRASHED_WITH && str_starts_with($this->summary, self::MOVED_TO_THE_TRASH_WITH)
            ? substr($this->summary, strlen(self::MOVED_TO_THE_TRASH_WITH))
            : null;
    }

    /**
     * The report of a failed file. The failure's first line is the cause the monitor shows
     * and groups by, and its later lines and its cause chain become output.
     *
     * @param Result<mixed> $failure
     */
    public static function failure(Result $failure): self
    {
        $lines = preg_split('/\R/u', trim(VisibleText::validUtf8($failure->getMessage())), 2) ?: [''];
        $output = [trim($lines[1] ?? '')];
        for ($cause = $failure->getCause(); $cause !== null; $cause = $cause->getCause()) {
            $output[] = trim(VisibleText::validUtf8($cause->getMessage()));
        }
        // A line that repeats the summary, such as a fixed cause a wrapper raised again, is
        // shown once.
        $summary = trim($lines[0]);
        $output = array_map(static fn(string $message): string => implode("\n", array_filter(
            preg_split('/\R/u', $message) ?: [],
            static fn(string $line): bool => trim($line) !== $summary,
        )), $output);
        $output = array_filter($output, static fn(string $message): bool => trim($message) !== '');
        $report = new self($summary, forConnection: ConnectionNotAsked::isWhy($failure));

        return $output === [] ? $report : $report->withDetail(FileReportDetail::output(implode("\n", $output)));
    }

    /** The report of a file a title tag safety policy protects from the run. */
    public static function protectedBy(string $policyName): self
    {
        return self::summary(sprintf('Protected by the safety policy "%s"', $policyName));
    }

    /** This report, with whether the file failed only because the run could not read a connection. */
    public function causedByConnection(bool $isCause): self
    {
        return new self($this->summary, $this->details, $this->code, $this->subject, $this->written, $this->adjustment, $this->subtitleOutputs, $isCause, $this->outputCues);
    }

    /** This report with another summary and all else kept. */
    public function withSummary(string $summary): self
    {
        return new self($summary, $this->details, $this->code, $this->subject, $this->written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    public function withDetail(FileReportDetail $detail): self
    {
        return new self($this->summary, [...$this->details, $detail], $this->code, $this->subject, $this->written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    public function withCode(string $code): self
    {
        return new self($this->summary, $this->details, $code, $this->subject, $this->written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    /** The report of a row that stands for `$subject`, such as a whole series, rather than for its file. */
    public function withSubject(string $subject): self
    {
        return new self($this->summary, $this->details, $this->code, trim($subject), $this->written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    /**
     * The report with `$details` in place of its details and every other field kept, as a page
     * that names formats its own way or a selection that adds its reasons draws it.
     *
     * @param list<FileReportDetail> $details
     */
    public function withDetails(array $details): self
    {
        return new self($this->summary, $details, $this->code, $this->subject, $this->written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    /** The report of a row that wrote the file it stands for, with the file's time and size right after the write. */
    public function withWritten(?WrittenStamp $written): self
    {
        return new self($this->summary, $this->details, $this->code, $this->subject, $written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    /**
     * The report with what the task's adjustment opens on, such as a split's timeline.
     *
     * @param array<string, mixed> $adjustment
     */
    public function withAdjustment(array $adjustment): self
    {
        return new self($this->summary, $this->details, $this->code, $this->subject, $this->written, $adjustment, $this->subtitleOutputs, $this->forConnection, $this->outputCues);
    }

    /**
     * The report with the subtitle tracks the run wrote into the row's video.
     *
     * @param list<SubtitleOutput> $outputs
     */
    public function withSubtitleOutputs(array $outputs): self
    {
        return new self($this->summary, $this->details, $this->code, $this->subject, $this->written, $this->adjustment, $outputs, $this->forConnection, $this->outputCues);
    }

    /**
     * This report, with how many cues each subtitle output holds.
     *
     * @param list<OutputCues> $cues
     */
    public function withOutputCues(array $cues): self
    {
        return new self($this->summary, $this->details, $this->code, $this->subject, $this->written, $this->adjustment, $this->subtitleOutputs, $this->forConnection, $cues);
    }

    /** How many cues the output of this name holds, with its note, or null when the report does not say. */
    public function cuesOf(string $output): ?OutputCues
    {
        foreach ($this->outputCues as $cues) {
            if ($cues->output === $output) {
                return $cues;
            }
        }

        return null;
    }

    /**
     * What the adjustment of kind `$kind`, the value of a {@see \App\Tasks\Contracts\StagedAdjustmentKind},
     * opens on: the report's adjustment when it is of that kind, or the entry of that kind in its
     * `also`, or an empty array when the report carries none.
     *
     * @return array<string, mixed>
     */
    public function adjustmentOf(string $kind): array
    {
        if (($this->adjustment['kind'] ?? null) === $kind) {
            return $this->adjustment;
        }
        foreach (is_array($this->adjustment['also'] ?? null) ? $this->adjustment['also'] : [] as $entry) {
            if (is_array($entry) && ($entry['kind'] ?? null) === $kind) {
                /** @var array<string, mixed> $entry */
                return $entry;
            }
        }

        return [];
    }

    /**
     * The report as one task-log line: the summary, then its tags and text in parentheses. A
     * tag label the summary already starts with is left out, and tool output is left out. A part
     * that ends a sentence is followed by a space, as sentences are, and any other part by a
     * semicolon.
     */
    public function toLogLine(): string
    {
        $parts = [];
        foreach ($this->details as $detail) {
            $text = match ($detail->kind) {
                FileReportDetail::TAGS => implode(', ', array_column($detail->items, 'text')),
                FileReportDetail::TEXT => $detail->text,
                default                => '',
            };
            if ($text === '') {
                continue;
            }
            $labeled = $detail->kind === FileReportDetail::TAGS && $detail->label !== ''
                && stripos($this->summary, $detail->label) !== 0;
            $parts[] = $labeled ? $detail->label . ': ' . $text : $text;
        }

        if ($parts === []) {
            return $this->summary;
        }
        $line = array_shift($parts);
        foreach ($parts as $part) {
            $line .= (preg_match('/[.!?]["\')]?$/u', $line) === 1 ? ' ' : '; ') . $part;
        }

        return $this->summary . ' (' . $line . ')';
    }

    public function toJson(): string
    {
        $json = Json::encodeValue([
            'v'       => self::VERSION,
            'summary' => $this->summary,
            'details' => array_map(static fn(FileReportDetail $d): array => $d->toArray(), $this->details),
            ...($this->code !== '' ? ['code' => $this->code] : []),
            ...($this->subject !== '' ? ['subject' => $this->subject] : []),
            ...($this->written !== null ? ['written' => $this->written->toStored()] : []),
            ...($this->adjustment !== [] ? ['adjustment' => $this->adjustment] : []),
            ...($this->subtitleOutputs !== [] ? ['subtitle_outputs' => array_map(static fn(SubtitleOutput $o): array => $o->toArray(), $this->subtitleOutputs)] : []),
            ...($this->outputCues !== [] ? ['output_cues' => array_map(static fn(OutputCues $c): array => $c->toArray(), $this->outputCues)] : []),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === null ? '{"v":1,"summary":"","details":[]}' : $json;
    }

    /** The report a stored column holds, or null for an empty or unreadable one. */
    public static function fromJson(?string $json, ?string &$problem): ?self
    {
        $problem = null;
        if ($json === null || trim($json) === '') {
            return null;
        }
        $data = Json::decodeStored($json, $jsonError);
        if ($jsonError !== null || !is_array($data)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($data) || !is_string($data['summary'] ?? null)) {
            return null;
        }

        $details = [];
        foreach (is_array($data['details'] ?? null) ? $data['details'] : [] as $item) {
            $detail = is_array($item) ? FileReportDetail::fromArray($item) : null;
            if ($detail !== null) {
                $details[] = $detail;
            }
        }

        $outputs = [];
        foreach (is_array($data['subtitle_outputs'] ?? null) ? $data['subtitle_outputs'] : [] as $item) {
            $output = is_array($item) ? SubtitleOutput::fromArray($item) : null;
            if ($output !== null) {
                $outputs[] = $output;
            }
        }

        $cues = [];
        foreach (is_array($data['output_cues'] ?? null) ? $data['output_cues'] : [] as $item) {
            $count = is_array($item) ? OutputCues::fromArray($item) : null;
            if ($count !== null) {
                $cues[] = $count;
            }
        }

        return new self(
            $data['summary'],
            $details,
            is_string($data['code'] ?? null) ? $data['code'] : '',
            is_string($data['subject'] ?? null) ? $data['subject'] : '',
            WrittenStamp::fromStored($data['written'] ?? null),
            is_array($data['adjustment'] ?? null) ? Cast::toStringKeyedArray($data['adjustment']) : [],
            $outputs,
            outputCues: $cues,
        );
    }
}

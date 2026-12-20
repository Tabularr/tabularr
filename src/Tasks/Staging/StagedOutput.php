<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Batch\Results\FileReport;

/**
 * One `staged_outputs` row: an original whose verified outputs wait for Accept or Reject.
 *
 * `sourceSize` and `sourceMtime` are the original as it was at staging. Accept compares
 * them with the file on disk and refuses a changed original, and where the original's mount
 * numbers no files that last, also the original's edge hash, which the entries that replace it
 * keep. `reviewReason` says why the
 * task was unsure of the output, and is null when it waits only because Finished Output was
 * Always Wait.
 */
final readonly class StagedOutput
{
    /**
     * @param list<StagedFile> $files
     */
    public function __construct(
        public int         $id,
        public int         $jobId,
        public string      $taskKey,
        public int         $mediaFileId,
        public string      $sourcePath,
        public int         $sourceSize,
        public int         $sourceMtime,
        public array       $files,
        public int         $bytes,
        public string      $stagedAt,
        public ?FileReport $report = null,
        public ?string     $reviewReason = null,
    ) {}

    /**
     * @param array<string, mixed> $row a raw SQLite associative row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $files = self::filesFromJson(RowCast::string($row['outputs_json'] ?? null), $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('staged_outputs', 'outputs_json', RowCast::int($row['id'] ?? null), $problem, 'no staged files');
        }
        $report = FileReport::fromJson(RowCast::nullableString($row['report_json'] ?? null), $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('staged_outputs', 'report_json', RowCast::int($row['id'] ?? null), $problem, 'no report');
        }

        $model = new self(
            id         : RowCast::int($row['id'] ?? null),
            jobId      : RowCast::int($row['job_id'] ?? null),
            taskKey     : RowCast::string($row['task_key'] ?? null),
            mediaFileId: RowCast::int($row['media_file_id'] ?? null),
            sourcePath : RowCast::string($row['source_path'] ?? null),
            sourceSize : RowCast::int($row['source_size'] ?? null),
            sourceMtime: RowCast::int($row['source_mtime'] ?? null),
            files      : $files,
            bytes      : RowCast::int($row['bytes'] ?? null),
            stagedAt   : RowCast::string($row['staged_at'] ?? null),
            report     : $report,
            reviewReason: RowCast::nullableString($row['review_reason'] ?? null),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** The same row with `$report` in place of its report, such as the report a page names the formats of. */
    public function withReport(?FileReport $report): self
    {
        return clone($this, ['report' => $report]);
    }

    /** The same output with its review reason worded as the page shows it. */
    public function withReviewReason(string $reviewReason): self
    {
        return clone($this, ['reviewReason' => $reviewReason]);
    }

    /** Whether Accept installs a new version over the original rather than new files beside it. */
    public function replaces(): bool
    {
        foreach ($this->files as $file) {
            if ($file->role->replaces()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Accept takes the original away: a new version takes its place, a split or a join
     * replaces it, or the row sends it to the trash, as a cover does with its subtitle.
     */
    public function removesOriginal(): bool
    {
        foreach ($this->files as $file) {
            if ($file->role->replaces() || $file->role === StagedFileRole::Part || $file->role === StagedFileRole::ReplacedPart
                || ($file->role === StagedFileRole::Archive && PathNormalizer::equalsOnDisk($file->tempPath, $this->sourcePath))) {
                return true;
            }
        }

        return false;
    }

    /** The original as it was at staging, which Accept compares with the file on disk. */
    public function sourceStamp(): FileStamp
    {
        $edges = null;
        foreach ($this->files as $file) {
            $edges ??= $file->originalEdges();
        }

        return new FileStamp($this->sourceSize, $this->sourceMtime, null, $edges);
    }

    /**
     * The size of everything the output replaces: the original when the output takes its place,
     * the later parts of a join, and the file at the name of a new file staged beside the original,
     * such as an earlier cover. A row that only adds files beside its original, as Convert Embedded
     * Picture Subtitles to SRT Files adds an SRT file beside its video, replaces only the files
     * that were at their names, because Accept leaves the original where it is.
     */
    public function replacedBytes(): int
    {
        $bytes = $this->removesOriginal() ? $this->sourceSize : 0;
        foreach ($this->files as $file) {
            // Part 1's own entry and a cover's entry that sends its subtitle to the trash are the
            // original, which the row's size already counts.
            $isOriginal = $file->role === StagedFileRole::ReplacedPart
                || ($file->role === StagedFileRole::Archive && PathNormalizer::equalsOnDisk($file->tempPath, $this->sourcePath));
            $bytes += $isOriginal ? 0 : ($file->sourceSize ?? 0);
        }

        return $bytes;
    }

    /**
     * Returns null when a staged file cannot be encoded without changing its paths.
     *
     * @param list<StagedFile> $files
     */
    public static function filesToJson(array $files): ?string
    {
        return Json::encodeStored(array_map(static fn(StagedFile $file): array => $file->toArray(), $files));
    }

    /** @return list<StagedFile> */
    public static function filesFromJson(string $json, ?string &$problem): array
    {
        $problem = null;
        $files = [];
        $decodedFiles = trim($json) === '' ? [] : Json::decodeStored($json, $jsonError);
        if (!is_array($decodedFiles)) {
            $problem = $jsonError ?? 'Expected an array or object.';
            $decodedFiles = [];
        }
        foreach ($decodedFiles as $entry) {
            $file = is_array($entry) ? StagedFile::fromArray($entry) : null;
            if ($file !== null) {
                $files[] = $file;
            }
        }

        return $files;
    }
}

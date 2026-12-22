<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;

/**
 * Plan for a task that works on external subtitle files, such as Clean Subtitle Files and
 * Fix Subtitle Files. It narrows the run to the named files, and the run's options stay options.
 *
 * ```jsonc
 * { "version": 1,
 *   "entries": [
 *     { "video_id": 12, "path": "D:/TV/Show/Season 01/Show - S01E04.en.srt",
 *       "fingerprint": { "size": 41213, "mtime": 1790000000 },
 *       "line_overrides": { "<cue identity>": "keep" },
 *       "cue_edits": { "<cue identity>": "The text a person wrote" },
 *       "undone_changes": [ [ "<cue identity>", "<cue identity>" ] ] }
 *   ] }
 * ```
 *
 * `cue_edits` holds the cues a person edited in Clean or Fix, and `undone_changes` the changes of
 * a Fix a person left out, each by the cues it took. A run leaves both as the person left them.
 * An Edit entry carries `cues`, the whole cue list a person left in the Edit step, each
 * `{ "start": 1000, "end": 2500, "text": "...", "from": "<cue identity>" }`.
 *
 * A Name and language entry carries `new_name`, the file's new name in its own folder, and
 * `on_conflict`, what the rename does when that name is taken.
 *
 * A task refuses an entry whose file no longer has the fingerprint, because the user
 * approved a preview of other bytes. See docs/SUBTITLE_MANAGER.md "Plans and the apply router".
 */
final readonly class SubtitleFilePlan implements PlanInterface
{
    private const array ENTRY_KEYS = ['video_id', 'path', 'fingerprint', 'line_overrides', 'cue_edits', 'undone_changes', 'cues', 'new_name', 'on_conflict'];

    /** @param list<SubtitleFileEntry> $entries */
    private function __construct(private array $entries) {}

    /**
     * @param array<string, mixed> $raw
     * @return Result<SubtitleFilePlan>
     */
    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $version = PlanValidation::requireVersion($raw);
        if ($version->isFailure()) {
            return SubtitlePlanValidation::refuse($version->getMessage());
        }
        $rawEntries = PlanValidation::requireEntries($raw);
        if ($rawEntries->isFailure()) {
            return SubtitlePlanValidation::refuse($rawEntries->getMessage());
        }

        $entries = [];
        $seen = [];
        foreach ($rawEntries->getValue() as $index => $rawEntry) {
            $entry = self::parseEntry($rawEntry, 'entry ' . $index);
            if ($entry->isFailure()) {
                return $entry;
            }
            $parsed = $entry->getValue();
            $pathKey = PathNormalizer::onDiskKey($parsed->path);
            if (isset($seen[$pathKey])) {
                return SubtitlePlanValidation::refuse('The plan names ' . $parsed->path . ' twice.');
            }
            $seen[$pathKey] = true;
            $entries[] = $parsed;
        }

        return Result::successWithObject(new self($entries), 'Subtitle file plan validated.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<SubtitleFileEntry>
     */
    private static function parseEntry(array $raw, string $at): Result
    {
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::ENTRY_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }

        $videoId = Cast::toInt($raw['video_id'] ?? 0);
        $path = PathNormalizer::normalize(Cast::toString($raw['path'] ?? ''));
        if ($videoId <= 0 || $path === '' || !PathNormalizer::isAbsolute($path)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs a video ID and an absolute path.');
        }

        $fingerprint = SubtitlePlanValidation::fingerprint($raw['fingerprint'] ?? null, $at);
        if ($fingerprint->isFailure()) {
            return $fingerprint;
        }
        $overrides = SubtitlePlanValidation::lineOverrides($raw['line_overrides'] ?? null, $at);
        if ($overrides->isFailure()) {
            return $overrides;
        }
        $edits = SubtitlePlanValidation::cueEdits($raw['cue_edits'] ?? null, $at);
        if ($edits->isFailure()) {
            return $edits;
        }
        $undone = SubtitlePlanValidation::undoneChanges($raw['undone_changes'] ?? null, $at);
        if ($undone->isFailure()) {
            return $undone;
        }
        $cues = SubtitlePlanValidation::editedCues($raw['cues'] ?? null, $at);
        if ($cues->isFailure()) {
            return $cues;
        }
        $newName = trim(Cast::toString($raw['new_name'] ?? ''));
        if ($newName !== '' && !self::isNameBeside($newName, $path)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs a new name in its own folder with its own extension.');
        }
        $onConflict = SubtitleNameConflict::tryFrom(Cast::toString($raw['on_conflict'] ?? SubtitleNameConflict::Skip->value));
        if ($onConflict === null) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' has an unknown choice for a taken name.');
        }

        return Result::successWithObject(
            new SubtitleFileEntry(
                $videoId,
                $path,
                $fingerprint->getValue()->size,
                $fingerprint->getValue()->mtime,
                $overrides->getValue(),
                $newName,
                $onConflict,
                $edits->getValue(),
                $undone->getValue(),
                $cues->getValue(),
            ),
        );
    }

    /** Whether `$name` is a bare file name with the extension of the file at `$path`. */
    private static function isNameBeside(string $name, string $path): bool
    {
        return !PathNormalizer::holdsASeparator($name)
            && !str_starts_with($name, '.')
            && pathinfo($name, PATHINFO_FILENAME) !== ''
            && strcasecmp(FileExtension::of($name), FileExtension::of($path)) === 0;
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(SubtitleFileEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<SubtitleFileEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}

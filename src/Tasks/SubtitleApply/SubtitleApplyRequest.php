<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\Tasks\Plans\SubtitlePlanValidation;

/**
 * A step 2 Apply as the browser posts it: the selected sources, the action's option values,
 * and the three launch checkboxes Edit Tracks also sends.
 *
 * ```jsonc
 * { "sources": [ { "key": "external:12:D:/TV/Show/S01E04.en.srt",
 *                  "fingerprint": { "size": 41213, "mtime": 1790000000, "text": "<what the person saw>" },
 *                  "line_overrides": { "<cue identity>": "remove" },
 *                  "cue_edits": { "<cue identity>": "The text a person wrote" },
 *                  "undone_changes": [ [ "<cue identity>" ] ],
 *                  "cues": [ { "start": 1000, "end": 2500, "text": "...", "from": "<cue identity>" } ],
 *                  "name": { "language": "en", "type": "sdh" } } ],
 *   "options": { "purge_threshold": 3 },
 *   "ask_connections_to_rescan": true, "rename_in_media_manager": false,
 *   "check_file_use": true }
 * ```
 *
 * A launch checkbox that is absent stays null, so the task's own default applies rather than an opt-out.
 */
final readonly class SubtitleApplyRequest
{
    /**
     * @param list<SubtitleApplySelection> $selections
     * @param array<string, mixed> $options
     * @param list<int> $replacesStaged the staged outputs the run replaces, when the dialog was opened from one
     */
    public function __construct(
        public array $selections,
        public array $options,
        public ?bool $askConnections,
        public ?bool $checkFileUse,
        public ?bool $renameInMediaManager = null,
        public array $replacesStaged = [],
    ) {}

    /**
     * The same request with these run options over its own, as Sync to Audio sends Basic Sync's
     * task with the method Against the Audio.
     *
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        return new self($this->selections, [...$this->options, ...$options], $this->askConnections, $this->checkFileUse, $this->renameInMediaManager, $this->replacesStaged);
    }

    /**
     * @param array<array-key, mixed> $raw
     * @return Result<SubtitleApplyRequest>
     */
    public static function fromArray(array $raw): Result
    {
        $rawSources = $raw['sources'] ?? null;
        if (!is_array($rawSources) || !array_is_list($rawSources) || $rawSources === []) {
            return SubtitlePlanValidation::refuse('Select at least one subtitle.');
        }

        $selections = [];
        $seen = [];
        foreach ($rawSources as $index => $rawSource) {
            $selection = self::parseSelection($rawSource, 'source ' . $index);
            if ($selection->isFailure()) {
                return $selection;
            }
            $parsed = $selection->getValue();
            if (isset($seen[$parsed->key])) {
                return SubtitlePlanValidation::refuse('The selection names one subtitle twice.');
            }
            $seen[$parsed->key] = true;
            $selections[] = $parsed;
        }

        $rawOptions = $raw['options'] ?? [];
        if (!is_array($rawOptions) || ($rawOptions !== [] && array_is_list($rawOptions))) {
            return SubtitlePlanValidation::refuse('The options must be an object.');
        }
        $options = [];
        foreach ($rawOptions as $key => $value) {
            $options[(string) $key] = $value;
        }

        return Result::successWithObject(
            new self(
                $selections,
                $options,
                self::launchBox($raw, 'ask_connections_to_rescan'),
                self::launchBox($raw, 'check_file_use'),
                self::launchBox($raw, 'rename_in_media_manager'),
                Cast::toUniquePositiveIntList(Cast::toList($raw['replaces_staged'] ?? [])),
            ),
            'Apply request parsed.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_APPLY);
    }

    /** @param list<SubtitleApplySelection> $selections */
    public function withSelections(array $selections): self
    {
        return new self($selections, $this->options, $this->askConnections, $this->checkFileUse, $this->renameInMediaManager, $this->replacesStaged);
    }

    /** @return list<int> the videos the selection names, each once */
    public function videoIds(): array
    {
        return array_values(array_unique(array_map(
            static fn(SubtitleApplySelection $selection): int => $selection->videoId,
            $this->selections,
        )));
    }

    /** @return Result<SubtitleApplySelection> */
    private static function parseSelection(mixed $raw, string $at): Result
    {
        if (!is_array($raw)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' must be an object.');
        }
        $known = SubtitlePlanValidation::requireKnownKeys($raw, ['key', 'fingerprint', 'line_overrides', 'cue_edits', 'undone_changes', 'cues', 'name'], $at);
        if ($known->isFailure()) {
            return $known;
        }

        $key = Cast::toString($raw['key'] ?? '');
        $parts = explode(':', $key, 3);
        $videoId = Cast::toPositiveIntOrNull($parts[1] ?? null);
        if (count($parts) !== 3 || !in_array($parts[0], ['external', 'embedded', 'staged'], true) || $videoId === null || $parts[2] === '') {
            return SubtitlePlanValidation::refuse('The ' . $at . ' has no valid subtitle key.');
        }

        $size = null;
        $mtime = null;
        $readText = null;
        if (($raw['fingerprint'] ?? null) !== null) {
            $dated = $raw['fingerprint'];
            if (is_array($dated) && array_key_exists('text', $dated)) {
                $readText = is_string($dated['text']) && preg_match('/^[0-9a-f]{32}$/', $dated['text']) === 1 ? $dated['text'] : null;
                unset($dated['text']);
            }
            $fingerprint = SubtitlePlanValidation::fingerprint($dated, $at);
            if ($fingerprint->isFailure()) {
                return $fingerprint;
            }
            $size = $fingerprint->getValue()->size;
            $mtime = $fingerprint->getValue()->mtime;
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
        $cues = SubtitlePlanValidation::cueList($raw['cues'] ?? [], $at);
        if ($cues->isFailure()) {
            return $cues;
        }
        $editedCues = ($raw['cues'] ?? null) === null ? null : $cues->getValue();

        $nameChange = null;
        if (($raw['name'] ?? null) !== null) {
            if (!is_array($raw['name'])) {
                return SubtitlePlanValidation::refuse('The name change of the ' . $at . ' must be an object.');
            }
            $parsedName = SubtitleNameChange::fromArray($raw['name']);
            if ($parsedName->isFailure()) {
                return SubtitlePlanValidation::refuse('The ' . $at . ': ' . $parsedName->getMessage());
            }
            $nameChange = $parsedName->getValue();
        }

        return Result::successWithObject(new SubtitleApplySelection($key, $videoId, $size, $mtime, $overrides->getValue(), $nameChange, $edits->getValue(), $undone->getValue(), $editedCues, $readText));
    }

    /** @param array<array-key, mixed> $raw */
    private static function launchBox(array $raw, string $key): ?bool
    {
        return array_key_exists($key, $raw) && $raw[$key] !== null ? Cast::toBool($raw[$key]) : null;
    }
}

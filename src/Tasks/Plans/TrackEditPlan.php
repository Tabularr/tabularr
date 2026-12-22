<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackSourceMatcher;

/**
 * Executable Edit Tracks plan v2. It contains only explicit file edits.
 */
final readonly class TrackEditPlan implements PlanInterface
{
    /** @param list<TrackEditEntry> $entries */
    private function __construct(private array $entries) {}

    /**
     * @param array<string, mixed> $raw
     * @return Result<TrackEditPlan>
     */
    public static function fromArray(array $raw): Result
    {
        return self::parse($raw, false);
    }

    /**
     * Parses edits for diagnosis while retaining empty output and unsafe ordering as findings.
     * @param array<string,mixed> $raw
     * @return Result<TrackEditPlan>
     */
    public static function forDiagnosis(array $raw): Result
    {
        return self::parse($raw, true);
    }

    /**
     * @param array<string,mixed> $raw
     * @return Result<TrackEditPlan>
     */
    private static function parse(array $raw, bool $diagnosis): Result
    {
        if (Cast::toInt($raw['version'] ?? 0) !== 2) {
            return Result::invalidArgumentFailure('Plan version must be 2.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $entries = $raw['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || (!$diagnosis && $entries === [])) {
            return Result::invalidArgumentFailure('Plan must contain at least one entry.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var list<TrackEditEntry> $parsed */
        $parsed = [];
        foreach ($entries as $index => $rawEntry) {
            if (!is_array($rawEntry)) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index must be an object.", LogLevel::Notice);
            }
            /** @var array<string, mixed> $rawEntry */
            $entry = self::parseEntry($rawEntry, $index, $diagnosis);
            if ($entry->isFailure()) {
                return $entry;
            }
            $parsed[] = $entry->getValue();
        }
        return Result::successWithObject(new self($parsed), 'Plan v2 validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<TrackEditEntry>
     */
    private static function parseEntry(array $raw, int $index, bool $diagnosis): Result
    {
        $allowed = ['media_file_id', 'path', 'container', 'tracks', 'source', 'unsettled_presets', 'preset_skip', 'repeat_check', 'fast_read', 'converts'];
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Unknown entry key at $index.", LogLevel::Notice);
            }
        }
        $mediaFileId = Cast::toInt($raw['media_file_id'] ?? 0);
        $path = PathNormalizer::normalize(Cast::toString($raw['path'] ?? ''));
        $container = strtolower(Cast::toString($raw['container'] ?? ''));
        $tracksRaw = $raw['tracks'] ?? null;
        if ($mediaFileId <= 0 || $path === '' || !is_array($tracksRaw) || !array_is_list($tracksRaw) || (!$diagnosis && $tracksRaw === [])) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has invalid identity or tracks.", LogLevel::Notice);
        }
        /** @var list<TrackSpec> $tracks */
        $tracks = [];
        $seen = [];
        $sawNonVideo = false;
        foreach ($tracksRaw as $trackIndex => $rawTrack) {
            if (!is_array($rawTrack)) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Track $index.$trackIndex must be an object.", LogLevel::Notice);
            }
            /** @var array<string, mixed> $rawTrack */
            $track = self::parseTrack($rawTrack, "$index.$trackIndex", $diagnosis);
            if ($track->isFailure()) {
                return $track;
            }
            $spec = $track->getValue();
            if (isset($seen[$spec->sourceStreamOrder])) {
                return Result::invalidArgumentFailure('Source stream orders must be unique per entry.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $seen[$spec->sourceStreamOrder] = true;
            if (!$diagnosis && $spec->streamKind === StreamKind::Video && $sawNonVideo) {
                return Result::invalidArgumentFailure('Video streams must come before audio and text.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            if ($spec->streamKind !== StreamKind::Video) {
                $sawNonVideo = true;
            }
            $tracks[] = $spec;
        }
        $source = self::parseSource($raw['source'] ?? [], $index);
        if ($source->isFailure()) {
            return $source;
        }
        // A plan names the tracks it keeps, so without the tracks it was made from, one the file
        // gained since would be read as one to remove. A plan queued or retried from a version
        // that listed none is refused here, whichever way it is launched or run.
        if (!$diagnosis && $source->getValue() === []) {
            return Result::invalidArgumentFailure(TrackSourceMatcher::NO_SOURCE, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $unsettled = $raw['unsettled_presets'] ?? [];
        if (!is_array($unsettled) || !array_is_list($unsettled) || array_any($unsettled, static fn(mixed $name): bool => !is_string($name) || trim($name) === '')) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid list of presets that never settle.", LogLevel::Notice);
        }
        /** @var list<string> $unsettled */
        $presetSkip = null;
        if (array_key_exists('preset_skip', $raw)) {
            $parsedSkip = TrackEditPresetSkip::fromArray($raw['preset_skip'], $index);
            if ($parsedSkip->isFailure()) {
                return $parsedSkip;
            }
            $presetSkip = $parsedSkip->getValue();
        }
        $repeatCheck = null;
        if (array_key_exists('repeat_check', $raw)) {
            $parsedCheck = TrackEditRepeatCheck::fromArray($raw['repeat_check'], $index);
            if ($parsedCheck->isFailure()) {
                return $parsedCheck;
            }
            $repeatCheck = $parsedCheck->getValue();
        }

        $fastRead = $raw['fast_read'] ?? false;
        if (!is_bool($fastRead)) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid fast read mark.", LogLevel::Notice);
        }
        $converts = $raw['converts'] ?? false;
        if (!is_bool($converts)) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid conversion mark.", LogLevel::Notice);
        }

        return Result::successWithObject(new TrackEditEntry($mediaFileId, $path, $container, $tracks, $source->getValue(), $unsettled, $presetSkip, $repeatCheck, $fastRead, $converts));
    }

    /**
     * Every track the plan was made from.
     *
     * @return Result<list<TrackSourceRef>>
     */
    private static function parseSource(mixed $raw, int $index): Result
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid source list.", LogLevel::Notice);
        }
        $source = [];
        foreach ($raw as $item) {
            $track = Cast::toStringKeyedArray($item);
            $order = Cast::toInt($track['source_stream_order'] ?? -1);
            $kind = StreamKind::tryFrom(Cast::toString($track['stream_kind'] ?? ''));
            if ($order < 0 || $kind === null) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid source track.", LogLevel::Notice);
            }
            $source[] = new TrackSourceRef(
                $order,
                Cast::toString($track['uid'] ?? ''),
                $kind,
                Cast::toString($track['language'] ?? ''),
                Cast::toString($track['title'] ?? ''),
                Cast::toString($track['format'] ?? ''),
                Cast::toIntOrNull($track['channels'] ?? null),
            );
        }

        /** @var Result<list<TrackSourceRef>> $result */
        $result = Result::successWithArray($source);
        return $result;
    }

    /**
     * Whether `$language` has the form of a language tag a track edit writes, such as `en`, `eng`, or
     * `pt-BR`. A diagnosis keeps a language edit of any other form, because the Edit Tracks dialog
     * sends what a person typed and its checks name such a language as a problem of its own.
     */
    public static function isLanguageTag(string $language): bool
    {
        return preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $language) === 1;
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<TrackSpec>
     */
    private static function parseTrack(array $raw, string $path, bool $diagnosis): Result
    {
        $allowed = ['source_stream_order', 'uid', 'stream_kind', 'language_edit', 'title_edit', 'flags'];
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Unknown track key at " . LogText::path($path) . ".", LogLevel::Notice);
            }
        }
        $sourceStreamOrder = Cast::toInt($raw['source_stream_order'] ?? -1);
        $kind = StreamKind::tryFrom(Cast::toString($raw['stream_kind'] ?? ''));
        if ($sourceStreamOrder < 0 || $kind === null) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Invalid stream identity at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        $languageEdit = $raw['language_edit'] ?? null;
        if ($languageEdit !== null && (!is_string($languageEdit) || (!$diagnosis && !self::isLanguageTag($languageEdit)))) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Invalid language edit at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        $title = self::parseTitleEdit($raw['title_edit'] ?? null, $path);
        if ($title->isFailure()) {
            return $title;
        }
        $flags = self::parseFlags($raw['flags'] ?? null, $path);
        if ($flags->isFailure()) {
            return $flags;
        }
        return Result::successWithObject(TrackSpecFactory::create(
            sourceStreamOrder: $sourceStreamOrder,
            uid            : !array_key_exists('uid', $raw) || $raw['uid'] === null ? null : Cast::toString($raw['uid']),
            streamKind     : $kind,
            languageEdit   : $languageEdit,
            titleEdit      : $title->getValue(),
            flags          : $flags->getValue(),
        ));
    }

    /** @return Result<TrackTitleEdit> */
    private static function parseTitleEdit(mixed $raw, string $path): Result
    {
        if (!is_array($raw)) {
            return Result::invalidArgumentFailure("[TrackEditPlan] title_edit must be an object at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        /** @var array<string, mixed> $raw */
        $allowed = ['operation', 'value', 'pattern', 'replacement', 'flags'];
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Unknown title_edit key at " . LogText::path($path) . ".", LogLevel::Notice);
            }
        }
        $operation = Cast::toString($raw['operation'] ?? 'leave');
        if (!in_array($operation, ['leave', 'set', 'append_if_missing', 'prepend_if_missing', 'regex_replace'], true)) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Invalid title operation at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        $value = isset($raw['value']) ? Cast::toString($raw['value']) : null;
        $pattern = isset($raw['pattern']) ? Cast::toString($raw['pattern']) : null;
        $replacement = isset($raw['replacement']) ? Cast::toString($raw['replacement']) : null;
        $flags = Cast::toString($raw['flags'] ?? '');
        if (in_array($operation, ['set', 'append_if_missing', 'prepend_if_missing'], true) && $value === null) {
            return Result::invalidArgumentFailure("[TrackEditPlan] title_edit.value is required at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        if ($operation === 'regex_replace' && ($pattern === null || $replacement === null || !in_array($flags, ['', 'i', 'u', 'iu'], true))) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Invalid regex title_edit at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        if ($pattern !== null && @preg_match('~' . str_replace('~', '\\~', $pattern) . '~' . $flags, '') === false) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Invalid title regex at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        return Result::successWithObject(new TrackTitleEdit(
            operation: $operation,
            value: $value,
            pattern: $pattern,
            replacement: $replacement,
            flags: $flags,
        ));
    }

    /** @return Result<array<string, TrackFlagEdit>> */
    private static function parseFlags(mixed $raw, string $path): Result
    {
        if (!is_array($raw)) {
            return Result::invalidArgumentFailure("[TrackEditPlan] flags must be an object at " . LogText::path($path) . ".", LogLevel::Notice);
        }
        $allowed = ['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];
        $out = [];
        foreach ($allowed as $field) {
            $edit = TrackFlagEdit::tryFrom(Cast::toString($raw[$field] ?? 'leave'));
            if ($edit === null) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Invalid flag edit at " . LogText::path($path) . "." . $field . ".", LogLevel::Notice);
            }
            $out[$field] = $edit;
        }
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return Result::invalidArgumentFailure("[TrackEditPlan] Unknown flag at " . LogText::path($path) . ".", LogLevel::Notice);
            }
        }
        return Result::successWithArray($out);
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(TrackEditEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<TrackEditEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}

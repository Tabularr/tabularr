<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * What the worker needs to ask the repeat guard again just before it edits a file whose presets
 * never settle, which a launch of a schedule or a trigger keeps in the file's plan entry.
 *
 * Two launches of the same presets a moment apart, such as a schedule and a trigger, are both
 * planned before either runs, so neither plan sees the tracks the other leaves. The worker asks
 * {@see \App\Tasks\TrackEdit\TrackEditRepeatGuard::leftSincePlan()} with this whether a run since
 * the plan left the file's tracks as they are now, and skips the file with the guard's reason when
 * one did, rather than fail it because its tracks are no longer the ones the plan was made from.
 */
final readonly class TrackEditRepeatCheck
{
    /**
     * @param string $presetKey The key the guard remembers the presets by, which their recipes make.
     * @param list<string> $presets The names of the presets, which the reason for a skip names.
     * @param string|null $originalLanguage The original language of the title the plan read, which
     *     is part of the key of the file's tracks.
     */
    public function __construct(
        public string $presetKey,
        public array $presets,
        public ?string $originalLanguage,
    ) {}

    /** @return array{preset_key: string, presets: list<string>, original_language: string|null} */
    public function toArray(): array
    {
        return ['preset_key' => $this->presetKey, 'presets' => $this->presets, 'original_language' => $this->originalLanguage];
    }

    /** @return Result<self> */
    public static function fromArray(mixed $raw, int $index): Result
    {
        $fields = Cast::toStringKeyedArray($raw);
        $presetKey = $fields['preset_key'] ?? null;
        $presets = $fields['presets'] ?? null;
        $originalLanguage = $fields['original_language'] ?? null;
        if (!is_array($raw) || !is_string($presetKey) || $presetKey === ''
            || !is_array($presets) || $presets === [] || !array_is_list($presets)
            || array_any($presets, static fn(mixed $name): bool => !is_string($name) || trim($name) === '')
            || ($originalLanguage !== null && !is_string($originalLanguage))) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid repeat check.", LogLevel::Notice);
        }
        /** @var list<string> $presets */

        return Result::successWithObject(new self($presetKey, $presets, $originalLanguage));
    }
}

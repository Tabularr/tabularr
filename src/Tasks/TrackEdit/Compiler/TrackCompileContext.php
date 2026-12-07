<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * The facts the version 2 settings read about the tracks of one file: language codes,
 * roles, formats and the title's original language.
 *
 * Each question reads a track as the compile has left it, so a flag a custom rule set
 * decides the role. One context serves one compile. Built through
 * {@see TrackCompileContextFactory}.
 */
final class TrackCompileContext
{
    /** @var array<string, string|null> */
    private array $codes = [];

    /**
     * @param string|null $originalLanguage the title's original language as a lowercase ISO
     *                                      639-1 code, or null when none is on record
     */
    public function __construct(
        private readonly TrackLanguageNormalizer $normalizer,
        private readonly TrackRoleDetector $detector,
        public readonly ?string $originalLanguage,
        private readonly string $container,
    ) {}

    /**
     * The lowercase ISO 639-1 code of a value, or null when it names no known language.
     *
     * @phpstan-impure
     */
    public function code(string $value): ?string
    {
        if (!array_key_exists($value, $this->codes)) {
            $this->codes[$value] = $this->normalizer->normalize($value);
        }

        return $this->codes[$value];
    }

    /** The code of a track's current language, or null when it names no known language. */
    public function languageCode(TrackCompiledStream $track): ?string
    {
        return $this->code($track->language);
    }

    /** A track's whole current language tag, so each regional form of a language is its own. */
    public function languageTag(TrackCompiledStream $track): string
    {
        $tag = $track->languageTag();

        return $this->normalizer->wholeTag($tag) ?? strtolower(trim($tag));
    }

    /** The form of a lowercase ISO 639-1 code that this file's container stores. */
    public function writableCode(string $code): string
    {
        return $this->normalizer->forContainer($code, $this->container);
    }

    /** Whether a track's current language is blank or `und`. */
    public function hasNoLanguage(TrackCompiledStream $track): bool
    {
        return $this->normalizer->isMissing($track->language);
    }

    /**
     * Whether a track's language is a list item. The item `original` stands for the title's
     * original language and matches nothing when that is unknown. The item `und` matches a
     * track with no language. {@see TrackLanguageNormalizer::isNamedBy()} compares the rest.
     */
    public function matchesLanguage(TrackCompiledStream $track, string $item): bool
    {
        if ($item === TrackRecipeV2::NO_LANGUAGE) {
            return $this->hasNoLanguage($track);
        }
        $code = $this->languageCode($track);
        if ($code === null) {
            return false;
        }
        if ($item === TrackRecipeV2::ORIGINAL_LANGUAGE) {
            return $this->originalLanguage !== null && $this->normalizer->isOriginal($code, $this->originalLanguage);
        }

        return $this->normalizer->isNamedBy($code, $item);
    }

    /**
     * Whether a track's format is a list item. The item may name the MediaInfo format, the
     * commercial name, or the codec a title shows, so `MLP FBA`, `Dolby TrueHD` and `TrueHD`
     * all match a TrueHD track. Case is ignored.
     */
    public function matchesFormat(TrackCompiledStream $track, string $item): bool
    {
        $wanted = mb_strtolower(trim($item));
        foreach (self::formatNames($track->source) as $name) {
            if (mb_strtolower($name) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every name a track's format goes by: the MediaInfo format, the commercial name, and
     * the codec a title shows, short and full. Blank names are left out.
     *
     * @return list<string>
     */
    public static function formatNames(TrackSnapshot $source): array
    {
        $codec = TrackTitleDisplay::codec(
            $source->format,
            $source->formatProfile,
            $source->streamKind === StreamKind::Audio ? $source->formatCommercial : null,
            $source->streamKind === StreamKind::Audio ? $source->codecId : null,
        );
        $names = [$source->format, (string) $source->formatCommercial, $codec, TrackTitleDisplay::codecFull($source->formatCommercial, $codec)];

        return array_values(array_unique(array_filter(array_map('trim', $names), static fn(string $name): bool => $name !== '')));
    }

    /** Whether a track is a commentary track. A commentary flag a custom rule set decides it. */
    public function isCommentary(TrackCompiledStream $track): bool
    {
        return $this->editedFlag($track, 'commentary') ?? $this->detector->isCommentary($track->source);
    }

    /** Whether a track is an SDH track. A hearing impaired flag a custom rule set decides it. */
    public function isSdh(TrackCompiledStream $track): bool
    {
        return $this->editedFlag($track, 'hearing_impaired') ?? $this->detector->isSdh($track->source);
    }

    /** Whether a track is forced, by its flag or its title. A forced flag already set decides it. */
    public function isForced(TrackCompiledStream $track): bool
    {
        return $this->editedFlag($track, 'forced') ?? $this->detector->isForced($track->source);
    }

    /**
     * Whether an audio track describes the picture, by its flag or its title. A visual impaired
     * flag already set decides it.
     */
    public function isAudioDescription(TrackCompiledStream $track): bool
    {
        return $track->source->streamKind === StreamKind::Audio
            && ($this->editedFlag($track, 'visual_impaired') ?? $this->detector->isDescriptive($track->source));
    }

    /**
     * The kind of a track: commentary, audio description, forced, SDH, or more than one of
     * them, and '' for a full track. A forced track titled only as signs and one titled only as
     * songs are kinds of their own. Two tracks of one language and one kind are extras of each
     * other.
     */
    public function kindOf(TrackCompiledStream $track): string
    {
        $isText = $track->source->streamKind === StreamKind::Text;
        $isForced = $isText && $this->isForced($track);
        $part = $isForced ? $this->detector->forcedPart($track->source) : '';
        $roles = [
            'commentary' => $this->isCommentary($track),
            'descriptive' => $this->isAudioDescription($track),
            'forced' . $part => $isForced,
            'sdh' => $isText && $this->isSdh($track),
        ];

        return implode('+', array_keys(array_filter($roles)));
    }

    /**
     * The flags a track has by its title alone, and would not have with another title: the
     * commentary flag, the visual impaired flag of audio, and the hearing impaired flag of
     * subtitles. A flag an earlier step set either way is not among them.
     *
     * @return list<string>
     */
    public function flagsOnlyTheTitleGives(TrackCompiledStream $track, string $newTitle): array
    {
        $flags = [];
        foreach ($this->detector->flagsOfTitle($track->source->streamKind, $track->source->title) as $flag) {
            if ($this->editedFlag($track, $flag) === null && $track->source->flag($flag) !== TrackFlagState::KnownTrue) {
                $flags[] = $flag;
            }
        }

        return array_values(array_diff($flags, $this->detector->flagsOfTitle($track->source->streamKind, $newTitle)));
    }

    /** Whether a track's title marks it forced, whatever its flag says. */
    public function isForcedByTitle(TrackCompiledStream $track): bool
    {
        return $this->detector->isForcedByTitle($track->source);
    }

    /** Whether a track's title marks it SDH, whatever its flag says. */
    public function isSdhByTitle(TrackCompiledStream $track): bool
    {
        return $this->detector->isSdhByTitle($track->source);
    }

    /**
     * Whether a track has a Track Names role. Forced, SDH and commentary read the flag or the
     * title, as the settings do. Audio description and original read the flag alone.
     */
    public function hasRole(TrackCompiledStream $track, NamesRole $role): bool
    {
        return match ($role) {
            NamesRole::Forced => $this->isForced($track),
            NamesRole::Sdh => $this->isSdh($track),
            NamesRole::Commentary => $this->isCommentary($track),
            NamesRole::AudioDescription, NamesRole::Original => $this->editedFlag($track, $role->value)
                ?? $track->source->flag($role->value) === TrackFlagState::KnownTrue,
        };
    }

    /** The value an earlier step set on a flag, or null when the flag is still left as is. */
    private function editedFlag(TrackCompiledStream $track, string $flag): ?bool
    {
        return ($track->flags[$flag] ?? TrackFlagEdit::Leave)->value();
    }
}

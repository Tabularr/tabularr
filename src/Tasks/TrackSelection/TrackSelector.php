<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\MediaTable\Fields\TrackPosition;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackRemoval\TrackRemovalLanguages;

/** Combines values within each group and intersects role, position, language and format groups. */
final class TrackSelector
{
    public const array ROLES = ['forced' => 'Forced', 'sdh' => 'SDH', 'commentary' => 'Commentary', 'default' => 'Default', 'undetermined' => 'Undetermined language'];

    /** Each role as a sentence names a track that has it, as in "it is an SDH track". */
    private const array ROLE_TRACKS = ['forced' => 'a forced track', 'sdh' => 'an SDH track', 'commentary' => 'a commentary track', 'default' => 'the default track', 'undetermined' => 'a track with no language'];

    public function __construct(private readonly TrackRoleDetector $roles, private readonly LanguageMatcher $languages, private readonly LanguageUtils $languageNames) {}

    /**
     * The track as a note names it, by its kind, its position among the tracks of that kind,
     * its language, and its format, as in "subtitle 2 (English, ASS)".
     */
    public function trackName(TrackSnapshot $track, string $kind): string
    {
        $language = $this->languageNames->displayName($track->rawLanguage);
        $facts = [$language !== '' ? $language : 'no language'];
        if (trim($track->format) !== '') {
            $facts[] = strtoupper(trim($track->format));
        }

        return $kind . ' ' . ($track->streamKindOrder + 1) . ' (' . implode(', ', $facts) . ')';
    }

    /**
     * Decides one track and names the choice that decided it, as an option and in plain words.
     * A track that is left out is named by the first check it fails, and a selected one by every
     * check it passed. A role the catalog does not know selects nothing, so a mistyped role never
     * widens a run.
     *
     * @param list<string> $languages
     * @param list<string> $formats
     * @param string $positionsLabel the name the task gives the positions option
     */
    public function match(TrackSnapshot $track, int $kindCount, TrackSelectionRule $rule, array $languages = [], array $formats = [], string $positionsLabel = TrackTaskOption::POSITIONS_LABEL): TrackSelectionMatch
    {
        $unknown = array_values(array_filter([...$rule->requiredRoles, ...$rule->excludedRoles], static fn(string $role): bool => !isset(self::ROLES[$role])));
        if ($unknown !== []) {
            return new TrackSelectionMatch(false, 'Unknown track role: ' . implode(', ', $unknown), 'Tabularr does not know the track ' . (count($unknown) === 1 ? 'role ' : 'roles ') . ListWords::joined($unknown));
        }
        $matched = [];
        $because = [];
        if ($languages !== []) {
            if (!$this->languages->matches($track->rawLanguage, $languages)) {
                return new TrackSelectionMatch(false, 'Outside Track languages: ' . implode(', ', $languages), 'the run works only on ' . $this->languageList($languages) . ' tracks');
            }
            $matched[] = 'Track languages: ' . implode(', ', $languages);
        }
        if ($formats !== []) {
            if (!in_array(strtolower($track->format), $formats, true)) {
                return new TrackSelectionMatch(false, 'Outside Track formats: ' . implode(', ', $formats), 'the run works only on ' . self::formatList($formats) . ' tracks');
            }
            $matched[] = 'Track formats: ' . implode(', ', $formats);
        }
        if ($languages !== [] || $formats !== []) {
            $because[] = 'the run works on ' . match (true) {
                $formats === []   => $this->languageList($languages) . ' tracks',
                $languages === [] => self::formatList($formats) . ' tracks',
                default           => $this->languageList($languages) . ' tracks in ' . self::formatList($formats),
            };
        }
        if ($rule->requiredRoles !== []) {
            $held = array_values(array_filter($rule->requiredRoles, fn(string $role): bool => $this->hasRole($track, $role)));
            if ($held === []) {
                return new TrackSelectionMatch(false, 'Outside Required Track Roles: ' . self::labels($rule->requiredRoles), 'it is not ' . self::roleTracks($rule->requiredRoles, 'or') . ', which Required Track Roles asks for');
            }
            $matched[] = 'Required Track Roles: ' . self::labels($rule->requiredRoles);
            $because[] = 'it is ' . self::roleTracks($held, 'and') . ', which Required Track Roles asks for';
        }
        foreach ($rule->excludedRoles as $role) {
            if ($this->hasRole($track, $role)) {
                return new TrackSelectionMatch(false, 'In Excluded Track Roles: ' . self::ROLES[$role], 'it is ' . self::roleTracks([$role], 'and') . ', which Excluded Track Roles leaves out');
            }
        }
        if ($rule->excludedRoles !== []) {
            $matched[] = 'Outside Excluded Track Roles: ' . self::labels($rule->excludedRoles);
            $because[] = 'it is not ' . self::roleTracks($rule->excludedRoles, 'or') . ', which Excluded Track Roles leaves out';
        }
        if ($rule->positions !== []) {
            $atPosition = array_values(array_filter($rule->positions, static function (string $raw) use ($track, $kindCount): bool {
                $position = TrackPosition::parse($raw, $track->streamKind->value);
                return $position !== null && $position !== TrackPosition::SAME && $position !== TrackPosition::NONE
                    && TrackPosition::matchesIndex($position, $track->streamKindOrder, $kindCount);
            }));
            if ($atPosition === []) {
                return new TrackSelectionMatch(false, 'Outside ' . $positionsLabel . ': ' . implode(', ', $rule->positions), 'it is not at ' . self::positionList($rule->positions) . ', which ' . $positionsLabel . ' names');
            }
            $matched[] = $positionsLabel . ': ' . implode(', ', $rule->positions);
            $because[] = 'it is at ' . self::positionList([$atPosition[0]]) . ', which ' . $positionsLabel . ' names';
        }
        return new TrackSelectionMatch(
            true,
            $matched === [] ? 'All tracks' : implode('; ', $matched),
            $because === [] ? 'no option of the run leaves it out' : ListWords::joined($because),
        );
    }

    /** @param list<string> $codes */
    private function languageList(array $codes): string
    {
        return ListWords::joined(array_map(fn(string $code): string => $this->languageNames->displayName($code) !== '' ? $this->languageNames->displayName($code) : $code, $codes), 'or');
    }

    /** @param list<string> $formats */
    private static function formatList(array $formats): string
    {
        return ListWords::joined(array_map(strtoupper(...), $formats), 'or');
    }

    /** @param list<string> $roles */
    private static function roleTracks(array $roles, string $conjunction): string
    {
        return ListWords::joined(array_map(static fn(string $role): string => self::ROLE_TRACKS[$role] ?? $role, $roles), $conjunction);
    }

    /**
     * The positions as a sentence names them, as in "position 2 or the last position".
     *
     * @param list<string> $positions
     */
    private static function positionList(array $positions): string
    {
        return ListWords::joined(array_map(static fn(string $raw): string => strtolower(trim($raw)) === TrackPosition::LAST ? 'the last position' : 'position ' . trim($raw), $positions), 'or');
    }

    /** @param list<string> $roles */
    private static function labels(array $roles): string
    {
        return implode(', ', array_map(static fn(string $role): string => self::ROLES[$role] ?? $role, $roles));
    }

    /** Uses the same title and flag rules as track presets and removal tasks. */
    private function hasRole(TrackSnapshot $track, string $role): bool
    {
        return match ($role) {
            'forced' => $this->roles->isForced($track),
            'sdh' => $this->roles->isSdh($track),
            'commentary' => $this->roles->isCommentary($track),
            'default' => $track->flag('default') === TrackFlagState::KnownTrue,
            'undetermined' => TrackRemovalLanguages::isUntagged($track->rawLanguage),
            default => false,
        };
    }
}

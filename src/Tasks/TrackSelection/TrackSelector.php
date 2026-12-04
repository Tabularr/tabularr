<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

use App\Core\Utils\LanguageMatcher;
use App\MediaTable\Fields\TrackPosition;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackRemoval\TrackRemovalLanguages;

/** Combines values within each group and intersects role, position, language and format groups. */
final class TrackSelector
{
    public const array ROLES = ['forced' => 'Forced', 'sdh' => 'SDH', 'commentary' => 'Commentary', 'default' => 'Default', 'undetermined' => 'Undetermined language'];

    public function __construct(private readonly TrackRoleDetector $roles, private readonly LanguageMatcher $languages) {}

    /**
     * Decides one track and names the choice that decided it. A role the catalog does not
     * know selects nothing, so a mistyped role never widens a run.
     *
     * @param list<string> $languages
     * @param list<string> $formats
     * @param string $positionsLabel the name the task gives the positions option
     */
    public function match(TrackSnapshot $track, int $kindCount, TrackSelectionRule $rule, array $languages = [], array $formats = [], string $positionsLabel = TrackTaskOption::POSITIONS_LABEL): TrackSelectionMatch
    {
        $unknown = array_values(array_filter([...$rule->requiredRoles, ...$rule->excludedRoles], static fn(string $role): bool => !isset(self::ROLES[$role])));
        if ($unknown !== []) {
            return new TrackSelectionMatch(false, 'Unknown track role: ' . implode(', ', $unknown));
        }
        $matched = [];
        if ($languages !== []) {
            if (!$this->languages->matches($track->rawLanguage, $languages)) {
                return new TrackSelectionMatch(false, 'Outside Track languages: ' . implode(', ', $languages));
            }
            $matched[] = 'Track languages: ' . implode(', ', $languages);
        }
        if ($formats !== []) {
            if (!in_array(strtolower($track->format), $formats, true)) {
                return new TrackSelectionMatch(false, 'Outside Track formats: ' . implode(', ', $formats));
            }
            $matched[] = 'Track formats: ' . implode(', ', $formats);
        }
        if ($rule->requiredRoles !== []) {
            if (!array_any($rule->requiredRoles, fn(string $role): bool => $this->hasRole($track, $role))) {
                return new TrackSelectionMatch(false, 'Outside Required Track Roles: ' . self::labels($rule->requiredRoles));
            }
            $matched[] = 'Required Track Roles: ' . self::labels($rule->requiredRoles);
        }
        foreach ($rule->excludedRoles as $role) {
            if ($this->hasRole($track, $role)) {
                return new TrackSelectionMatch(false, 'In Excluded Track Roles: ' . self::ROLES[$role]);
            }
        }
        if ($rule->excludedRoles !== []) {
            $matched[] = 'Outside Excluded Track Roles: ' . self::labels($rule->excludedRoles);
        }
        if ($rule->positions !== []) {
            $atPosition = array_any($rule->positions, static function (string $raw) use ($track, $kindCount): bool {
                $position = TrackPosition::parse($raw, $track->streamKind->value);
                return $position !== null && $position !== TrackPosition::SAME && $position !== TrackPosition::NONE
                    && TrackPosition::matchesIndex($position, $track->streamKindOrder, $kindCount);
            });
            if (!$atPosition) {
                return new TrackSelectionMatch(false, 'Outside ' . $positionsLabel . ': ' . implode(', ', $rule->positions));
            }
            $matched[] = $positionsLabel . ': ' . implode(', ', $rule->positions);
        }
        return new TrackSelectionMatch(true, $matched === [] ? 'All tracks' : implode('; ', $matched));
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

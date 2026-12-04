<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Config\SettingsRegistry;
use App\Core\Utils\LanguageUtils;
use App\MetadataProvider\Models\MetadataProviderCandidate;

/**
 * Scores one candidate against one query, signal by signal, and folds the signals into a score.
 *
 * Each signal is a value from 0 to 1, or null when either side is unknown. The score is the
 * weighted mean of the signals that have a value, so a title with no audio language or a
 * candidate whose details were not read is scored on what is known.
 */
final class MatchScorer
{
    /** Provider language codes read as another code: TMDB's `cn` is Cantonese, whose audio tracks say `zh`. */
    private const array LANGUAGE_ALIASES = ['cn' => 'zh'];

    /** Language codes that name no language. */
    private const array NO_LANGUAGE = ['', 'xx', 'und', 'zxx', 'mul'];

    /**
     * Every signal of a candidate, the detail ones null when its details were not read.
     *
     * @return array<value-of<MatchSignal>, ?float>
     */
    public static function signals(MatchQuery $query, MetadataProviderCandidate $candidate, int $rank, ?MatchDetail $detail): array
    {
        $names = [$candidate->title, $candidate->originalTitle];
        if ($detail !== null) {
            array_push($names, $detail->title, $detail->originalTitle, ...$detail->alternateTitles);
        }
        $names = self::withoutYearTag($names, $detail->year ?? $candidate->year);

        return [
            MatchSignal::Title->value    => $query->cut ? TitleSimilarity::bestPrefix($query->name, ...$names) : TitleSimilarity::best($query->name, ...$names),
            MatchSignal::Year->value     => self::year($query->year, $detail->year ?? $candidate->year),
            MatchSignal::Seasons->value  => $detail === null ? null : self::seasons($query->evidence->seasonEpisodes, $detail->seasonEpisodes),
            MatchSignal::Runtime->value  => $detail === null ? null : self::runtime($query->evidence->runtimeSeconds, $detail->runtimeSeconds),
            MatchSignal::Language->value => self::language($query->evidence->audioLanguages, $detail->originalLanguageCode ?? $candidate->originalLanguageCode),
            MatchSignal::Rank->value     => self::rank($rank),
        ];
    }

    /**
     * The weighted mean of the signals that have a value, 0 when none has.
     *
     * @param array<value-of<MatchSignal>, ?float> $signals
     */
    public static function score(array $signals): float
    {
        $sum = 0.0;
        $weights = 0.0;
        foreach (MatchSignal::cases() as $signal) {
            $value = $signals[$signal->value] ?? null;
            if ($value === null) {
                continue;
            }
            $sum += $signal->weight() * $value;
            $weights += $signal->weight();
        }

        return $weights > 0.0 ? $sum / $weights : 0.0;
    }

    /** 1 for the same year, the registry's near score one year off, else 0, null when either is unknown. */
    public static function year(?int $wanted, ?int $candidate): ?float
    {
        if ($wanted === null || $candidate === null) {
            return null;
        }

        return match (abs($wanted - $candidate)) {
            0       => 1.0,
            1       => SettingsRegistry::METADATA_PROVIDER_MATCH_YEAR_NEAR_SCORE,
            default => 0.0,
        };
    }

    /**
     * The mean over the seasons on disk of how well the provider's season holds their episodes:
     * 1 when it lists at least as many, the share it lists when fewer, and 0 when it has no such
     * season. Null when either side lists no season.
     *
     * @param array<int, int> $onDisk
     * @param array<int, int> $provider
     */
    public static function seasons(array $onDisk, array $provider): ?float
    {
        $disk = array_filter($onDisk, static fn(int $episodes, int $season): bool => $season > 0 && $episodes > 0, ARRAY_FILTER_USE_BOTH);
        $listed = array_filter($provider, static fn(int $season): bool => $season > 0, ARRAY_FILTER_USE_KEY);
        if ($disk === [] || $listed === []) {
            return null;
        }

        $sum = 0.0;
        foreach ($disk as $season => $episodes) {
            $held = $listed[$season] ?? 0;
            $sum += $held >= $episodes ? 1.0 : $held / $episodes;
        }

        return $sum / count($disk);
    }

    /**
     * 1 within the registry's full fraction of the provider's runtime, falling in a line to 0 at
     * its zero fraction. Null when either runtime is unknown.
     */
    public static function runtime(?float $onDisk, ?float $provider): ?float
    {
        if ($onDisk === null || $provider === null || $onDisk <= 0.0 || $provider <= 0.0) {
            return null;
        }
        $off = abs($onDisk - $provider) / $provider;
        $full = SettingsRegistry::METADATA_PROVIDER_MATCH_RUNTIME_FULL_FRACTION;
        $zero = SettingsRegistry::METADATA_PROVIDER_MATCH_RUNTIME_ZERO_FRACTION;
        if ($off <= $full) {
            return 1.0;
        }

        return max(0.0, 1.0 - ($off - $full) / ($zero - $full));
    }

    /**
     * The names, and each that ends in its title's own year in parentheses also without it.
     * TheTVDB tells two titles of one name apart that way, as `Anne of Green Gables (1979)`, and
     * a folder name carries that year apart from the name.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function withoutYearTag(array $names, ?int $year): array
    {
        if ($year === null) {
            return $names;
        }
        $suffix = ' (' . $year . ')';
        foreach ($names as $name) {
            if (strlen($name) > strlen($suffix) && str_ends_with($name, $suffix)) {
                $names[] = substr($name, 0, -strlen($suffix));
            }
        }

        return $names;
    }

    /**
     * 1 when an audio track speaks the candidate's original language, else 0. Null when the files
     * name no language or the candidate has none. Audio codes are ISO 639-1, so TheTVDB's ISO
     * 639-2 code, such as `jpn`, is read in its two-letter form.
     *
     * @param list<string> $audioLanguages
     */
    public static function language(array $audioLanguages, string $candidateCode): ?float
    {
        $code = strtolower(trim($candidateCode));
        $code = self::LANGUAGE_ALIASES[$code] ?? $code;
        $spoken = array_values(array_diff($audioLanguages, self::NO_LANGUAGE));
        if (in_array($code, self::NO_LANGUAGE, true) || $spoken === []) {
            return null;
        }
        if (strlen($code) === 3) {
            $code = strtolower((new LanguageUtils())->normalizeToIso2($code) ?? $code);
        }

        return in_array($code, $spoken, true) ? 1.0 : 0.0;
    }

    /** 1 for the provider's first answer, 1/2 for the second, and so on. */
    public static function rank(int $rank): float
    {
        return 1.0 / (1 + max(0, $rank));
    }
}

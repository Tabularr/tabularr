<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\TitleQuestion;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Where Tabularr and each app beside it decide a title's name, numbers, language, age rating,
 * and original title, for a reader who meets them side by side.
 *
 * Each app's answers are its connection type's own, in the descriptor's `titleQuestionAnswers`,
 * so a new type that looks titles up joins the comparison from its module. Tabularr's answers
 * are here. The guide "Names and episode numbers in each app" holds the same answers, and
 * `MatchingSettingsTest` keeps the two in step.
 */
final class MatchingSettings
{
    /** Tabularr's own key among the apps, which is no connection type and is always shown. */
    public const string TABULARR = 'tabularr';

    /**
     * Where Tabularr answers each question, keyed by the question's value.
     *
     * @var array<string, string>
     */
    private const array TABULARR_ANSWERS = [
        TitleQuestion::Source->value        => 'The ' . NameMark::OPEN . 'First Source' . NameMark::CLOSE . ' setting of a library path or a title. Where none is chosen, the order in the ' . NameMark::OPEN . 'Metadata Priority' . NameMark::CLOSE . ' section of ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' decides.',
        TitleQuestion::EpisodeOrder->value  => 'The Episode Order setting of a library path or a title. An order the series has of its own comes before a library path\'s: the order Sonarr keeps for it, then an order set for the show itself in Plex, Jellyfin, or Emby, then the episode order its NFO file names, where the path reads NFO files.',
        TitleQuestion::Language->value      => 'The ' . NameMark::OPEN . 'Language' . NameMark::CLOSE . ' setting of a library path or a title. Where none is chosen, the ' . NameMark::OPEN . 'Provider Language' . NameMark::CLOSE . ' setting in the ' . NameMark::OPEN . 'Metadata Providers' . NameMark::CLOSE . ' section of ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' decides.',
        TitleQuestion::RatingCountry->value => 'The ' . NameMark::OPEN . 'Certification Country' . NameMark::CLOSE . ' setting of a library path or a title. Where none is chosen, the setting of the same name in the ' . NameMark::OPEN . 'Metadata Providers' . NameMark::CLOSE . ' section of ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' decides.',
        TitleQuestion::OriginalTitle->value => 'The ' . NameMark::OPEN . 'Use Original Title' . NameMark::CLOSE . ' setting of a library path or a title. Where none is chosen, the setting of the same name in the ' . NameMark::OPEN . 'Metadata Providers' . NameMark::CLOSE . ' section of ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' decides.',
    ];

    /**
     * The apps in the order they are shown: the media servers, then the other apps that answer
     * the questions, then Tabularr.
     *
     * @return array<string, string> Each app's name by its connection type, and Tabularr's by {@see self::TABULARR}.
     */
    public static function apps(): array
    {
        $servers = [];
        $others = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->titleQuestionAnswers === []) {
                continue;
            }
            if ($descriptor->role === ConnectionRole::MediaServer) {
                $servers[$descriptor->type] = $descriptor->label;
            } else {
                $others[$descriptor->type] = $descriptor->label;
            }
        }

        return [...$servers, ...$others, self::TABULARR => 'Tabularr'];
    }

    /**
     * One row per question, with where each app answers it. Every name in double quotes is the
     * app's own name for the setting.
     *
     * @return list<array<string, string>> Each row holds `question` and one entry per key of {@see self::apps()}.
     */
    public static function rows(): array
    {
        $answers = [self::TABULARR => self::TABULARR_ANSWERS];
        foreach (ConnectionTypes::all() as $descriptor) {
            $answers[$descriptor->type] = $descriptor->titleQuestionAnswers;
        }
        $rows = [];
        foreach (TitleQuestion::cases() as $question) {
            $row = ['question' => $question->label()];
            foreach (array_keys(self::apps()) as $key) {
                $row[$key] = $answers[$key][$question->value] ?? '';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Which apps a reader sees at once and which wait behind the choice to show every app.
     *
     * The apps the person connected come first, with Tabularr, because those are the ones whose
     * settings they can open. With none of them connected there is nothing to prefer, so every
     * app is shown and no choice is offered.
     *
     * @param list<string> $connectedTypes The type of each connection, in any order and with repeats.
     * @return array{first: list<string>, others: list<string>} The keys of {@see self::apps()}, in its order.
     */
    public static function shown(array $connectedTypes): array
    {
        $all = array_keys(self::apps());
        $first = [];
        $others = [];
        foreach ($all as $key) {
            if ($key === self::TABULARR || in_array($key, $connectedTypes, true)) {
                $first[] = $key;
            } else {
                $others[] = $key;
            }
        }

        return $first === [self::TABULARR] ? ['first' => $all, 'others' => []] : ['first' => $first, 'others' => $others];
    }
}

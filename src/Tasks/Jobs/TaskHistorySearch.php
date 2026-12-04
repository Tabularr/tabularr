<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;

/** The words, phrases and trigger labels a history search matches. */
final class TaskHistorySearch
{
    /** How a run started and from where, by the job's origin. */
    public const array TRIGGER_LABELS = [
        'manual' => 'Started manually',
        'search-bar' => 'Started manually · Search',
        'scan-all' => 'Started manually · Scan Libraries',
        'schedule-manual' => 'Started manually · Schedule',
        'cli' => 'Started manually · Command line',
        'read-detailed-retry' => 'Started manually · Read Detailed MediaInfo and Run Again',
        'schedule' => 'Started on schedule',
        'schedule-catchup' => 'Started on schedule · Catch-up',
        'auto' => 'Started automatically',
        'auto-missing' => 'Started automatically',
        'watch' => 'Started automatically · File changes',
        'recent-changes' => 'Started automatically · Recent changes',
        'script' => 'Started automatically · Script trigger',
        'external' => 'Started automatically · API',
    ];

    /**
     * How a run started and from where, from its origin, such as "Started automatically · API".
     * A label the caller chose that differs from the origin follows in parentheses, as in
     * "Started automatically · API (servarr)", so no label reads as a person or a schedule.
     */
    public static function startedLabel(string $origin, string $label = ''): string
    {
        $descriptor = ConnectionTypes::find($origin);
        $text = $descriptor !== null ? self::connectionLabel($descriptor) : null;
        $text ??= self::TRIGGER_LABELS[$origin] ?? 'Started · ' . ucfirst($origin);
        $label = trim($label);

        return $label !== '' && $label !== $origin ? $text . ' (' . $label . ')' : $text;
    }

    /** @return list<string> Whitespace separates words outside double quotes. */
    public static function words(string $search): array
    {
        $count = preg_match_all('/"([^"]*)"|([^\s"]+)/u', $search, $matches, PREG_SET_ORDER);
        if ($count === false) {
            return [$search];
        }
        $words = [];
        foreach ($matches as $match) {
            $phrase = $match[1] ?? '';
            $word = $phrase !== '' ? $phrase : ($match[2] ?? '');
            if (trim($word) !== '') {
                $words[] = $word;
            }
        }

        return array_values(array_unique($words));
    }

    /** Percent, underscore and the declared LIKE escape character are literal input. */
    public static function likePattern(string $word): string
    {
        return '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /** @return list<string> Origins whose displayed label contains this word or phrase. */
    public static function origins(string $word): array
    {
        $labels = self::TRIGGER_LABELS;
        foreach (ConnectionTypes::all() as $descriptor) {
            $text = self::connectionLabel($descriptor);
            if ($text !== null) {
                $labels[$descriptor->type] = $text;
            }
        }

        return array_keys(array_filter($labels, static fn(string $label): bool => stripos($label, $word) !== false));
    }

    /**
     * The label of a run that a connection's webhook started, such as "Started automatically ·
     * Sonarr import", or null for a role whose webhook starts no run.
     */
    private static function connectionLabel(ConnectionTypeDescriptor $descriptor): ?string
    {
        return match ($descriptor->role) {
            ConnectionRole::MediaManager => 'Started automatically · ' . $descriptor->label . ' import',
            ConnectionRole::SubtitleManager => 'Started automatically · ' . $descriptor->label . ' download',
            default => null,
        };
    }
}

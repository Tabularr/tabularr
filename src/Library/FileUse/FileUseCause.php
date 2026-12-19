<?php

declare(strict_types=1);

namespace App\Library\FileUse;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\ScriptTaskApi;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;

/**
 * The check that deferred a file, independently of the program that may own it.
 *
 * `HardLink` is the Skip choice of `tasks.hard_link_policy` rather than a file use check, and
 * it defers a file whether or not the run checks file use. `DetailedMediaInfo` is no file use
 * check either: the file is free, and the task waits for the detailed read of it. `StatisticsWriter`
 * is the same for the read of the program that wrote the file's statistics tags, which its bitrate
 * waits for.
 */
#[ScriptTaskApi('Why a run leaves a file out for later, which ProcessOutcome::deferred() takes.')]
enum FileUseCause: string
{
    case ProcessingQueue = 'processing_queue';
    case Playback = 'playback';
    case EncoderSibling = 'encoder_sibling';
    case IncompleteTail = 'incomplete_tail';
    case RecentModification = 'recent_modification';
    case HardLink = 'hard_link';
    case DetailedMediaInfo = 'detailed_mediainfo';
    case StatisticsWriter = 'statistics_writer';
    case Other = 'other';

    /** Name the evidence without claiming a writer that the check cannot identify. */
    public function countPhrase(int $count): string
    {
        return CountFormatter::format($count) . ' ' . $this->phrase();
    }

    /** The evidence alone, as in "recently modified", for a sentence that states the count. */
    public function phrase(): string
    {
        return match ($this) {
            self::ProcessingQueue => 'reported in use',
            self::Playback => 'playing in a media server',
            self::EncoderSibling => 'flagged by an encoder temp file',
            self::IncompleteTail => 'with an incomplete media tail',
            self::RecentModification => 'recently modified',
            self::HardLink => 'hard-linked',
            self::DetailedMediaInfo => NameMark::fromStars('waiting for *Detailed MediaInfo*'),
            self::StatisticsWriter => 'waiting for Tabularr to read which program wrote their statistics tags',
            self::Other => 'reported in use',
        };
    }

    /**
     * The name of the check of Skip Files in Use that finds a file in use for this cause, as the
     * File Use Checks section of the Tasks settings names it, or null for a cause no such check
     * makes, as a hard link the policy skips or a file that waits for its Detailed MediaInfo.
     */
    public function checkName(): ?string
    {
        return match ($this) {
            self::RecentModification => 'Check Modification Time',
            self::IncompleteTail => 'Check Copy Completeness',
            self::EncoderSibling => 'Check Encoder Output',
            self::ProcessingQueue => 'Encoder Queue Check',
            self::Playback => 'Check Media Server Playback',
            self::HardLink, self::DetailedMediaInfo, self::StatisticsWriter, self::Other => null,
        };
    }

    /**
     * Whether a deferral with this cause names the connection type that holds the file, so
     * the counts say which encoder or which media server it was.
     */
    public function carriesConnectionType(): bool
    {
        return $this === self::ProcessingQueue || $this === self::Playback;
    }

    /**
     * Summarize the bounded counts in the order a reader can act on them.
     *
     * @param array<string, int> $counts
     */
    public static function formatCounts(array $counts): string
    {
        return implode(', ', array_map(
            static fn(array $entry): string => CountFormatter::format($entry['count']) . ' ' . $entry['phrase'],
            self::phrasedCounts($counts),
        ));
    }

    /**
     * The nonzero counts with their phrases, in the order {@see formatCounts()} lists them.
     *
     * @param array<string, int> $counts
     * @return list<array{count: int, phrase: string}>
     */
    public static function phrasedCounts(array $counts): array
    {
        $entries = [];
        foreach ([ConnectionRole::Processing, ConnectionRole::MediaServer] as $role) {
            foreach (ConnectionTypes::all() as $descriptor) {
                if ($descriptor->role !== $role) {
                    continue;
                }
                $count = $counts[$descriptor->type] ?? 0;
                if ($count > 0) {
                    $verb = $role === ConnectionRole::Processing ? 'in progress or queued in ' : 'playing in ';
                    $entries[] = ['count' => $count, 'phrase' => $verb . $descriptor->label];
                }
            }
        }
        foreach (self::cases() as $cause) {
            $count = $counts[$cause->value] ?? 0;
            if ($count > 0) {
                $entries[] = ['count' => $count, 'phrase' => $cause->phrase()];
            }
        }

        return $entries;
    }
}

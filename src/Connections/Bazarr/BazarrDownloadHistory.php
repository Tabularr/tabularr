<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAnswer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistory;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleReadDeadline;

/**
 * Reads Bazarr's history for the download that wrote a subtitle, and for what Bazarr's own sync
 * did to it after that.
 *
 * {@see BazarrSubtitleHistory} finds the rows that name the subtitle. The newest download row
 * gives the provider, the score, and the matches, and the newest sync row newer than it gives
 * the offset and the frame rate factor ffsubsync applied, whether Bazarr synced the subtitle
 * after its download by itself or because a person asked.
 */
final readonly class BazarrDownloadHistory implements SubtitleDownloadHistory
{
    private const array DOWNLOAD_ACTIONS = [
        1 => SubtitleDownloadAction::Downloaded,
        2 => SubtitleDownloadAction::ChosenByHand,
        3 => SubtitleDownloadAction::Upgraded,
        4 => SubtitleDownloadAction::Uploaded,
    ];

    public function __construct(private BazarrSubtitleHistory $history) {}

    public function types(): array
    {
        return ['bazarr'];
    }

    public function downloadsOf(Connection $connection, array $lookups, ?SubtitleReadDeadline $deadline = null): Result
    {
        $found = $this->history->rowsOfAll($connection, $lookups, $deadline);
        if ($found->isFailure()) {
            return $found;
        }
        $answers = [];
        foreach ($found->getValue() as $key => $rows) {
            $download = $rows->download();
            $answers[$key] = match (true) {
                $rows->outcome === SubtitleDownloadOutcome::OtherIds => SubtitleDownloadAnswer::otherIds(),
                $download === null => SubtitleDownloadAnswer::notListed(),
                default => self::answer($download, BazarrSubtitleHistory::syncAfterDownload($rows->rows)),
            };
        }

        return Result::successWithArray($answers, 'Read Bazarr\'s history for ' . count($answers) . ' subtitles.', LogLevel::Debug);
    }

    /**
     * @param array<mixed> $row
     * @param array<mixed>|null $sync
     */
    private static function answer(array $row, ?array $sync): SubtitleDownloadAnswer
    {
        $score = Cast::toString($row['score'] ?? '');

        return new SubtitleDownloadAnswer(
            SubtitleDownloadOutcome::Found,
            trim(Cast::toString($row['provider'] ?? '')),
            preg_match('/\A\s*(\d+(?:\.\d+)?)\s*%?\s*\z/', $score, $match) === 1 ? (float) $match[1] : null,
            self::words($row['matches'] ?? null),
            self::words($row['dont_matches'] ?? null),
            self::DOWNLOAD_ACTIONS[Cast::toInt($row['action'] ?? 1)] ?? SubtitleDownloadAction::Downloaded,
            $sync === null ? null : BazarrSubtitleHistory::shiftOf($sync),
        );
    }

    /** @return list<string> */
    private static function words(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn(mixed $word): string => trim(Cast::toString($word)), $list), static fn(string $word): bool => $word !== ''));
    }
}

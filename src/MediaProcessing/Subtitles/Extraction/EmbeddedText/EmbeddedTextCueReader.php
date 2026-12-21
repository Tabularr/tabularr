<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;

/**
 * Reads the cues of one cached track: a text track through {@see CueListLoader}, and a PGS
 * track from its timing file as cues with no text.
 */
final readonly class EmbeddedTextCueReader
{
    public function __construct(
        private CueListLoader $loader,
        private CueFactory    $cueFactory,
    ) {}

    /** @return Result<CueList> */
    public function read(EmbeddedTextTrack $track, string $path): Result
    {
        return match ($track->kind) {
            EmbeddedTextTrackKind::Text => $this->loader->fromPath($path),
            EmbeddedTextTrackKind::Timing => $this->readTiming($path),
            EmbeddedTextTrackKind::Unsupported => Result::invalidArgumentFailure('The track has no readable cues.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /**
     * Each timed image as a cue with no text, indexed from 1 in stream order.
     *
     * @return Result<CueList>
     */
    private function readTiming(string $path): Result
    {
        $pairs = Json::decodeValue((string) @file_get_contents($path), $jsonError);
        if (!is_array($pairs)) {
            return Result::parsingFailure('The cached timing cannot be read: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        $cues = [];
        foreach (array_values($pairs) as $position => $pair) {
            if (!is_array($pair) || !is_int($pair[0] ?? null) || !is_int($pair[1] ?? null)) {
                return Result::parsingFailure('The cached timing is malformed: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
            }
            $cues[] = $this->cueFactory->create($position + 1, $pair[0], $pair[1], '');
        }

        return Result::successWithObject(new CueList($cues), CountFormatter::withNoun(count($cues), 'timed image', 'timed images') . ' read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

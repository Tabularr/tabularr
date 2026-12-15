<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;

/**
 * Answers every timing comparison with one fixed answer and keeps it as the real service does,
 * for a test of New Subtitles that is about something else and must not list folders or start
 * an extraction.
 */
final class FixedSubtitleComparisons extends SubtitleComparisonService
{
    /** @var array<string, SubtitleComparison> */
    private array $kept = [];

    /** @var list<SubtitleComparisonRequest> */
    public array $compared = [];

    /** The answer is fixed, so the parent's readers are never built or used. */
    public function __construct(private readonly SubtitleComparison $answer) {}

    public function known(array $requests): array
    {
        $known = [];
        foreach ($requests as $request) {
            if (isset($this->kept[$request->key()])) {
                $known[$request->key()] = $this->kept[$request->key()];
            }
        }

        return $known;
    }

    public function unanswered(array $requests): array
    {
        $answers = [];
        foreach ($requests as $request) {
            $answers[$request->key()] = SubtitleComparison::pending();
        }

        return $answers;
    }

    public function compare(SubtitleComparisonRequest $request, int $comparedAt): SubtitleComparison
    {
        $this->compared[] = $request;
        if ($this->answer->status->isSettled()) {
            $this->kept[$request->key()] = $this->answer;
        }

        return $this->answer;
    }
}

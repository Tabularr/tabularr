<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\Library\Files\ReleaseSampleRule;

/**
 * Whether a video is a release's sample, by the rule Remove Release Leftover Files reads before it
 * moves a sample to the trash, so a task that compares or lists videos leaves out what that task
 * moves away. The longest sample is that task's default, five minutes.
 */
#[ScriptTaskApi("Whether a video is a release's sample, by the rule Remove Release Leftover Files moves samples to the trash by.")]
final readonly class ReleaseSamples
{
    public function __construct(private ReleaseSampleRule $rule) {}

    /**
     * The video's length when it is a release's sample: it is named or filed as a sample, MediaInfo
     * read it no longer than five minutes, and no media manager or media server lists it. Any other
     * video gives `sample` false.
     *
     * @param int|null $mediaFileId The video's library row, or null to find it by its path.
     * @return Result<array{sample: bool, seconds: ?float}>
     */
    public function of(string $path, ?int $mediaFileId = null): Result
    {
        $verdict = $this->rule->verdict($path, $mediaFileId, ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES);
        if ($verdict->isFailure()) {
            return $verdict;
        }
        $sample = $verdict->getValue()->isSample();

        return Result::successWithArray(['sample' => $sample, 'seconds' => $sample ? $verdict->getValue()->seconds : null]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Library\TitleTags\TitleTagPinStore;

/**
 * A pin store held in an array, for the tests whose subject is not the pin.
 *
 * {@see \App\Web\Repositories\PathNavRepository} is the production implementation and
 * the one the merge tests use, because what a merge does to a pin is its own case.
 * Result is final, so a generated stub cannot answer with one.
 */
final class InMemoryTitleTagPinStore implements TitleTagPinStore
{
    /** @param list<string> $pins */
    public function __construct(public array $pins = []) {}

    /** @return Result<int> */
    public function replacePinnedTitleTag(string $sourceTagKey, string $targetTagKey): Result
    {
        if (!in_array($sourceTagKey, $this->pins, true)) {
            return Result::successWithInt(0);
        }

        $rewritten = [];
        foreach ($this->pins as $key) {
            $key = $key === $sourceTagKey ? $targetTagKey : $key;
            if (!in_array($key, $rewritten, true)) {
                $rewritten[] = $key;
            }
        }
        $this->pins = $rewritten;

        return Result::successWithInt(1);
    }
}

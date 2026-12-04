<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\DeleteReasonVocabulary;
use PHPUnit\Framework\TestCase;

/** Delete reasons normalize task verbs and retain their complete explanations. */
final class DeleteReasonVocabularyMutationTest extends TestCase
{
    /** Normalized split verbs select the historical split explanation. */
    public function testSplitVerbsIgnoreCaseAndSurroundingWhitespace(): void
    {
        foreach (['trashed', 'consumed'] as $reason) {
            self::assertSame(DeleteReasonVocabulary::of($reason, 'split'), DeleteReasonVocabulary::of($reason, '  SpLiT  '));
        }
    }

    /** Processing reasons retain the complete verb and historical missing status. */
    public function testSpecificProcessingVerbsRetainTheExplanation(): void
    {
        self::assertSame([
            'key' => 'replaced', 'label' => 'Converted', 'icon' => 'fa-solid fa-rotate',
            'explanation' => 'A task converted this file and moved the original to trash.',
        ], DeleteReasonVocabulary::of('processed', '  CONVERTED  '));
        self::assertSame([
            'key' => 'missing', 'label' => 'Missing', 'icon' => 'fa-solid fa-file-circle-question',
            'explanation' => 'A library scan found this path gone from disk.',
        ], DeleteReasonVocabulary::of('historical missing path'));
    }
}

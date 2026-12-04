<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerLanguageVocabulary;
use PHPUnit\Framework\TestCase;

final class MediaManagerLanguageVocabularyTest extends TestCase
{
    public function testNameableKeepsTheKnownCodesEachOnceInTheOrderGiven(): void
    {
        $vocabulary = new MediaManagerLanguageVocabulary(['EN' => 'EN', 'JA' => 'JA', 'FR' => 'FR'], []);

        self::assertSame(['JA', 'EN'], $vocabulary->nameable(['ja', 'GA', 'EN', ' en ', 'JA']));
    }

    public function testNameableAnswersTheCodeTheRecordReadsBackAs(): void
    {
        $vocabulary = new MediaManagerLanguageVocabulary(['NO' => 'NO', 'NB' => 'NO', 'EN' => 'EN'], []);

        self::assertSame(['NO', 'EN'], $vocabulary->nameable(['nb', 'EN', 'NO']));
    }

    public function testUnnameableIsEveryCodeLeftOutEachOnce(): void
    {
        $vocabulary = new MediaManagerLanguageVocabulary(['NO' => 'NO', 'NB' => 'NO', 'EN' => 'EN'], []);

        self::assertSame(['GA', 'QAA'], $vocabulary->unnameable(['NB', 'ga', 'EN', 'GA', 'QAA', ' ']));
        self::assertSame([], $vocabulary->unnameable(['NB', 'NO']));
    }

    public function testAnEmptyVocabularyNamesNothing(): void
    {
        self::assertSame([], (new MediaManagerLanguageVocabulary([], []))->nameable(['EN']));
        self::assertSame(['EN'], (new MediaManagerLanguageVocabulary([], []))->unnameable(['EN']));
        self::assertSame([], (new MediaManagerLanguageVocabulary(['EN' => 'EN'], []))->nameable([]));
    }
}

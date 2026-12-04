<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageCandidates;
use App\MediaProcessing\Subtitles\Analysis\Language\WritingSystem;
use PHPUnit\Framework\TestCase;

final class LanguageCandidatesTest extends TestCase
{
    public function testMassesAddUpAcrossScripts(): void
    {
        $candidates = new LanguageCandidates();

        $candidates->add('SR', 0.6, WritingSystem::Latin);
        $candidates->add('SR', 0.3, WritingSystem::Cyrillic);

        self::assertEqualsWithDelta(0.9, $candidates->masses['SR'], 0.0001);
    }

    public function testTheSourceIsTheScriptThatContributedMost(): void
    {
        $candidates = new LanguageCandidates();

        $candidates->add('SR', 0.2, WritingSystem::Cyrillic);
        $candidates->add('SR', 0.7, WritingSystem::Latin);
        $candidates->add('SR', 0.1, WritingSystem::Cyrillic);

        self::assertSame(WritingSystem::Latin, $candidates->sources['SR']);
    }
}

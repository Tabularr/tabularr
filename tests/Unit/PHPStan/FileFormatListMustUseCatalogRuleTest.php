<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\FileFormatListMustUseCatalogRule;

/**
 * @extends RuleTestCase<FileFormatListMustUseCatalogRule>
 */
final class FileFormatListMustUseCatalogRuleTest extends RuleTestCase
{
    private const string CONTAINERS = 'A list of video containers is written by hand. Use the list of VideoContainers that names what the feature takes.';

    private const string SUBTITLES = 'A list of subtitle formats is written by hand. Ask the capability of SubtitleFormat that names what the feature reads.';

    protected function getRule(): Rule
    {
        return new FileFormatListMustUseCatalogRule();
    }

    public function testFlagsEachListWrittenByHand(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/file-format/src/flagged.php'], [
            [self::CONTAINERS, 10],
            [self::CONTAINERS, 14],
            [self::SUBTITLES, 19],
            [self::SUBTITLES, 24],
        ]);
    }

    public function testAllowsTheCatalogTaskDefaultsAndOtherQuestions(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/file-format/src/allowed.php'], []);
    }

    /** Every class the rule passes over still exists, so the list cannot go stale. */
    public function testEveryOtherQuestionClassExists(): void
    {
        foreach (array_keys(FileFormatListMustUseCatalogRule::OTHER_QUESTIONS) as $class) {
            self::assertTrue(class_exists($class), $class . ' no longer exists, so its entry on OTHER_QUESTIONS goes.');
        }
    }
}

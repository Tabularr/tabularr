<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\TitleChangeWritersRule;

/**
 * @extends RuleTestCase<TitleChangeWritersRule>
 */
final class TitleChangeWritersRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'SQL writes %s, which the Title History records. Add the class to TitleChangeWritersRule in phpstan.neon, '
        . 'and when its change is not the one its trigger names, Tabularr for a folder and a person for a choice, '
        . 'run the write inside TitleHistory::record() with the cause.';

    private const string LISTED = 'Tests\PHPStan\data\TitleChangeWriters\ListedWriter';

    protected function getRule(): Rule
    {
        return new TitleChangeWritersRule(
            ['media_title_metadata_choices' => [self::LISTED], 'media_title_folder_choices' => [self::LISTED]],
            ['media_titles' => ['columns' => ['title_path', 'merged_into_id'], 'classes' => [self::LISTED]]],
        );
    }

    public function testFlagsEachWriteOfARecordedTableOrColumnOutsideTheListedClasses(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/title-change-writers.php'], [
            [\sprintf(self::MESSAGE, 'media_title_metadata_choices'), 14],
            [\sprintf(self::MESSAGE, 'media_title_folder_choices'), 15],
            [\sprintf(self::MESSAGE, 'media_titles.title_path'), 16],
            [\sprintf(self::MESSAGE, 'media_titles.merged_into_id'), 17],
        ]);
    }
}

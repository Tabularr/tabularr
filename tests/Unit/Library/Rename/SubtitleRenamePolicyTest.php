<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Utils\LanguageUtils;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\RenameRules;
use App\Library\Rename\SubtitleRenamePolicy;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use PHPUnit\Framework\TestCase;

final class SubtitleRenamePolicyTest extends TestCase
{
    private function policy(): SubtitleRenamePolicy
    {
        return new SubtitleRenamePolicy(new SubtitleNameParser(new LanguageUtils()), new RenameRuleEngine());
    }

    public function testSharedPreviewVectors(): void
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/subtitle-rename-vectors.json');
        self::assertIsString($json);
        /** @var list<array{source: string, name: string, tags: string, restored: string, numbered: string}> $cases */
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $policy = $this->policy();
        foreach ($cases as $case) {
            self::assertSame($case['tags'], $policy->tags($case['source']));
            self::assertSame($case['restored'], $policy->restore($case['name'], $case['source'], true));
            self::assertSame($case['numbered'], $policy->numbered($case['source'], 1, true));
            self::assertSame($case['name'], $policy->restore($case['name'], $case['source'], false));
        }
    }

    public function testRulesLeaveTheTagsUntouchedAndTheToggleCanDisablePreservation(): void
    {
        $rules = RenameRules::fromArray(['suffix' => '.1', 'case_transform' => 'upper']);
        self::assertSame('OLD.1.pt-BR.forced.srt', $this->policy()->computeName('old.pt-BR.forced.srt', $rules, 0, true));
        self::assertSame('OLD.PT-BR.FORCED.1.srt', $this->policy()->computeName('old.pt-BR.forced.srt', $rules, 0, false));
    }
    /** Conflict counters retain dotfile stems and respect the tag-preservation choice. */
    public function testDotfilesAndExtensionlessNamesKeepTheirWholeStem(): void
    {
        $policy = $this->policy();

        self::assertSame('.hidden.en', $policy->restore('.hidden', 'Film.en.srt', true));
        self::assertSame('new.en', $policy->restore('new', 'Film.en.srt', true));
        self::assertSame('.hidden.2', $policy->numbered('.hidden', 2, false));
        self::assertSame('name.2', $policy->numbered('name', 2, false));
        self::assertSame('Film.en.2.srt', $policy->numbered('Film.en.srt', 2, false));
        self::assertSame('Film.2.en.srt', $policy->numbered('Film.en.srt', 2, true));
    }

}

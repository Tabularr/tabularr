<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials\Settings\Tags;

use App\Library\TitleTags\Models\TitleTagRulePreview;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Views/partials/settings/tags/rule-preview.php
 *
 * 762 6 TAG-RULE-PREVIEW-COUNT-OF-WAITING-TITLES: the dry run of a rule says how many of its unknown
 * titles wait for a value Tabularr is working out again, beside the unknown count, as the filter
 * line and the Folder view say how many files wait.
 */
final class RulePreviewTest extends TestCase
{
    public function testTheUnknownCountSaysHowManyTitlesWait(): void
    {
        $html = self::render(self::preview(unknown: [1, 2, 3, 4], waiting: [2, 3]));

        self::assertStringContainsString('4 unknown (2 wait for a value Tabularr is working out again),', self::text($html));
    }

    public function testOneWaitingTitleIsCountedInTheSingular(): void
    {
        $html = self::render(self::preview(unknown: [1, 2], waiting: [2]));

        self::assertStringContainsString('2 unknown (1 waits for a value Tabularr is working out again),', self::text($html));
    }

    public function testNoWaitingTitleLeavesTheUnknownCountAlone(): void
    {
        $html = self::render(self::preview(unknown: [1, 2], waiting: []));

        self::assertStringContainsString('2 unknown, 0 excluded', self::text($html));
    }

    /**
     * @param list<int> $unknown
     * @param list<int> $waiting
     */
    private static function preview(array $unknown, array $waiting): TitleTagRulePreview
    {
        return new TitleTagRulePreview(
            matchingTitleIds: [7],
            nonMatchingTitleIds: [],
            unknownTitleIds: $unknown,
            excludedTitleIds: [],
            assignmentTitleIdsToAdd: [],
            assignmentTitleIdsToRemove: [],
            matchSample: [],
            unknownSample: [],
            unknownReasons: [],
            explanation: 'Tags titles.',
            waitingTitleIds: $waiting,
        );
    }

    private static function render(TitleTagRulePreview $preview): string
    {
        ob_start();
        try {
            include dirname(__DIR__, 7) . '/src/Web/Views/partials/settings/tags/rule-preview.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** The markup's text with its whitespace collapsed, as a person reads it. */
    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    }
}

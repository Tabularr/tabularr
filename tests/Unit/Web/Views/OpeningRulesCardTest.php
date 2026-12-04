<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Default Apps card: a line per rule, and what the scripts read from each row. */
final class OpeningRulesCardTest extends TestCase
{
    public function testARowSaysWhatItsRuleDoesAndHandsTheRuleToTheScripts(): void
    {
        $html = $this->card([$this->row(new OpeningRule('r1', 'video', new OpeningChoice(OpeningChoiceKind::UserApp, 'V & L', OpeningChoiceKind::Preview)), ['mkv', 'mp4'])]);

        self::assertStringContainsString('<strong>Video</strong>', $html);
        self::assertStringContainsString('2 extensions', $html);
        self::assertStringContainsString('Opens in <span class="option-name">V &amp; L</span>. A browser shows <span class="option-name">Preview</span>.', $html);
        self::assertStringContainsString('aria-label="Move Video" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"', $html);
        self::assertStringContainsString('id="opening-rule-r1-edit" data-action="opening-rule.edit"', $html);
        self::assertSame(
            ['id' => 'r1', 'group' => 'video', 'title' => 'Video', 'kind' => 'user_app', 'browser' => 'preview', 'app' => 'V & L', 'isLast' => false, 'opensNothing' => false],
            $this->ruleData($html),
        );
    }

    public function testEverythingElseIsNeitherNumberedNorMoved(): void
    {
        $html = $this->card([$this->row(new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, new OpeningChoice(OpeningChoiceKind::Preview)), [])]);

        self::assertStringContainsString('<strong>Everything Else</strong>', $html);
        self::assertStringContainsString('data-rule-everything-else', $html);
        self::assertStringNotContainsString('shared-builder-drag-handle', $html);
        self::assertStringNotContainsString('shared-builder-row-num', $html);
        self::assertTrue($this->ruleData($html)['isLast'] ?? null);
    }

    public function testARuleThatOpensNothingSaysSoInPlaceOfItsChoice(): void
    {
        $row = $this->row(new OpeningRule('r1', 'photos', new OpeningChoice(OpeningChoiceKind::Preview)), []);
        $row['taken'] = [['extension' => 'jpg', 'group' => 'image'], ['extension' => 'png', 'group' => 'image']];
        $html = $this->card([$row]);

        self::assertStringContainsString('None left', $html);
        self::assertStringContainsString('Opens nothing. The image rule above opens jpg and png.', $html);
        self::assertStringNotContainsString('Opens in', $html);
        self::assertTrue($this->ruleData($html)['opensNothing'] ?? null);
    }

    public function testTheCardHandsTheGroupsToTheDialog(): void
    {
        $groups = [['name' => 'video', 'title' => 'Video', 'extensions' => ['mkv'], 'usedBy' => ['A "quoted" field']]];
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/opening-rules-settings.php', ['rows' => [], 'groups' => $groups]);

        self::assertSame(1, preg_match('#data-opening-groups="([^"]*)"#', $html, $found));
        self::assertSame($groups, json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES), true));
    }

    /**
     * @param list<string> $extensions
     * @return array{rule: OpeningRule, extensions: list<string>, taken: list<array{extension: string, group: string}>, group_exists: bool}
     */
    private function row(OpeningRule $rule, array $extensions): array
    {
        return ['rule' => $rule, 'extensions' => $extensions, 'taken' => [], 'group_exists' => true];
    }

    /** @param list<array<string, mixed>> $rows */
    private function card(array $rows): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/opening-rules-settings.php', ['rows' => $rows, 'groups' => []]);
    }

    /** @return array<mixed, mixed> */
    private function ruleData(string $html): array
    {
        self::assertSame(1, preg_match('#data-opening-rule="([^"]*)"#', $html, $found));
        $data = json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES), true);
        self::assertIsArray($data);

        return $data;
    }
}

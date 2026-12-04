<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Api\ConditionKeys;
use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\Data\SiteData;
use Site\Markdown\ConditionBlocks;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Tests\Support\Site\WritesSiteContent;

/**
 * The condition keys of the API description, which `<!-- conditions:keys -->` lists as a
 * table for each source before the page is parsed.
 */
final class SiteConditionKeysTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    public function testTheKeysAreReadInTheDescriptionsOrderWithTheirFlagsAndChoices(): void
    {
        $keys = self::keys();

        self::assertSame(
            [
                ['key' => 'file.file_size', 'kind' => 'bytes', 'operators' => ['eq', 'gt'], 'perTrack' => false, 'compareTo' => true, 'choices' => []],
                ['key' => 'audio.language', 'kind' => 'text', 'operators' => ['eq', 'contains'], 'perTrack' => true, 'compareTo' => false, 'choices' => []],
                ['key' => 'general.analyzed', 'kind' => 'choice', 'operators' => ['eq'], 'perTrack' => false, 'compareTo' => false, 'choices' => ['analyzed', 'missing']],
                ['key' => 'file.filename', 'kind' => 'text', 'operators' => ['eq'], 'perTrack' => false, 'compareTo' => false, 'choices' => []],
            ],
            $keys->keys,
        );
        self::assertSame(['file', 'audio', 'general'], array_keys($keys->bySource()));
        self::assertSame(['file.file_size', 'file.filename'], array_column($keys->bySource()['file'], 'key'));
    }

    public function testADescriptionWithNoListOrNoJsonHasNoKey(): void
    {
        self::assertSame([], ConditionKeys::fromJson('{"components": {"schemas": {}}}')->keys);
        self::assertSame([], ConditionKeys::fromJson('not json')->keys);
        self::assertSame([], ConditionKeys::fromFile(__DIR__ . '/no-such-openapi.json')->keys);
    }

    public function testTheSiteReadsEveryKeyTheDescriptionsSourceLists(): void
    {
        preg_match_all('/^\s{8}([a-z0-9_]+\.[a-z0-9_]+): \{kind:/m', (string) file_get_contents(self::SITE . '/../api/openapi.yaml'), $listed);
        $listed = $listed[1];

        self::assertNotEmpty($listed);
        self::assertSame($listed, array_column(SiteData::conditionsFile(self::SITE)->keys, 'key'));
    }

    public function testTheBlockListsEachSourceAsATableOfItsKeys(): void
    {
        $expanded = (new ConditionBlocks(self::keys()))->expand("Before.\n\n<!-- conditions:keys -->\n\nAfter.");

        self::assertSame([], $expanded['problems']);
        self::assertSame(
            "Before.\n\n\n"
            . "### `file`\n\n| Key | Value | Operators | Also |\n|---|---|---|---|\n"
            . "| `file.file_size` | `bytes` | `eq`, `gt` | Another field |\n"
            . "| `file.filename` | `text` | `eq` |  |\n\n"
            . "### `audio`\n\n| Key | Value | Operators | Also |\n|---|---|---|---|\n"
            . "| `audio.language` | `text` | `eq`, `contains` | A track |\n\n"
            . "### `general`\n\n| Key | Value | Operators | Also |\n|---|---|---|---|\n"
            . "| `general.analyzed` | `choice`, one of `analyzed`, `missing` | `eq` |  |\n"
            . "\n\nAfter.",
            $expanded['markdown'],
        );
    }

    public function testWithoutKeysTheBlockSaysWhereTheListIs(): void
    {
        $expanded = (new ConditionBlocks(null))->expand('<!-- conditions:keys -->');

        self::assertSame([], $expanded['problems']);
        self::assertSame("\n" . ConditionBlocks::ELSEWHERE . "\n", $expanded['markdown']);
    }

    public function testAnUnknownBlockAndAnEmptyListAreProblemsAndAFencedBlockStaysAsWritten(): void
    {
        $unknown = (new ConditionBlocks(self::keys()))->expand('<!-- conditions:operators -->');
        self::assertSame(['places the block conditions:operators, and the site has keys'], $unknown['problems']);
        self::assertSame('', $unknown['markdown']);

        $empty = (new ConditionBlocks(new ConditionKeys([])))->expand('<!-- conditions:keys -->');
        self::assertSame(['places conditions:keys, and the API description lists no condition key'], $empty['problems']);

        $fenced = "```text\n<!-- conditions:keys -->\n```";
        self::assertSame(['markdown' => $fenced, 'problems' => []], (new ConditionBlocks(self::keys()))->expand($fenced));
    }

    public function testAPageRendersTheTablesAndTheirHeadingsWithTheKeysAndTheSentenceWithout(): void
    {
        $with = $this->render(self::keys());
        self::assertSame([], $with->problems);
        self::assertStringContainsString('<span class="code-keep">general.<wbr>analyzed</span>', $with->bodyHtml);
        self::assertSame(['every-condition', 'file', 'audio', 'general'], array_column($with->toc, 'id'));

        $without = $this->render(null);
        self::assertSame([], $without->problems);
        self::assertStringNotContainsString('general.analyzed', $without->bodyHtml);
        self::assertStringContainsString('/api/v1/openapi.json', $without->bodyHtml);
    }

    private function render(?ConditionKeys $keys): RenderedPage
    {
        $root = $this->writeSite([
            'manual/reference/_group.md'     => self::group('Reference', 1),
            'manual/reference/conditions.md' => self::page('Conditions', 1, "## Every condition\n\n<!-- conditions:keys -->\n"),
        ]);
        $scanner = new ContentScanner($root . '/content');
        $menu    = Menu::fromArray($scanner->scan()['menu']);
        $page    = $menu->find('manual', 'reference', 'conditions');
        self::assertNotNull($page);

        return (new MarkdownRenderer($scanner, $menu, MarkdownPorts::site($root . '/public/shots', new AppNames([])), null, null, null, $keys))->render($page);
    }

    private static function keys(): ConditionKeys
    {
        return ConditionKeys::fromJson((string) json_encode(['components' => ['schemas' => ['ConditionKey' => ['x-condition-keys' => [
            'file.file_size'   => ['kind' => 'bytes', 'operators' => ['eq', 'gt'], 'compareTo' => true],
            'audio.language'   => ['kind' => 'text', 'operators' => ['eq', 'contains'], 'perTrack' => true],
            'general.analyzed' => ['kind' => 'choice', 'operators' => ['eq'], 'choices' => ['analyzed', 'missing']],
            'file.filename'    => ['kind' => 'text', 'operators' => ['eq']],
        ]]]]]));
    }
}

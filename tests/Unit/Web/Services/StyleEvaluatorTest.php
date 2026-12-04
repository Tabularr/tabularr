<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Presets\UiPreset;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleConditionEvaluator;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

final class StyleEvaluatorTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $styles
     */
    private function makePreset(int $id, string $name, array $styles): UiPreset
    {
        return new UiPreset(
            id       : $id,
            type     : 'style',
            name     : $name,
            isSystem : false,
            isHidden : false,
            config   : ['version' => 1, 'styles' => $styles],
            createdAt: '',
            updatedAt: '',
        );
    }

    /**
     * A shape that cannot be drawn on a column leaves the style's other looks. One with nothing
     * else, and one whose value is empty, leaves the value to the next style.
     */
    public function testAShapeWithNoRangeKeepsTheStylesOtherLooks(): void
    {
        $style = static fn(string $id, array $decoration): array => [
            'id' => $id, 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'neq', 'values' => ['7'], 'decoration' => $decoration,
        ];
        $evaluator = static fn(array ...$styles): StyleEvaluator => new StyleEvaluator(
            [new UiPreset(1, 'style', 'Shapes', false, false, ['version' => 2, 'styles' => $styles], '', '')],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );
        $next = $style('next', ['textColor' => 'style-red']);

        $kept = $evaluator($style('bar', ['display' => ['as' => 'bar'], 'icon' => 'fa-star']), $next)->evaluate('file.file_size', 5);
        self::assertSame('fa-star', $kept?->icon);
        self::assertNull($kept->shape);

        self::assertSame('style-red', $evaluator($style('bar', ['display' => ['as' => 'bar']]), $next)->evaluate('file.file_size', 5)?->textColor);
        $ranged = $style('bar', ['display' => ['as' => 'bar', 'from' => '0', 'to' => '10'], 'icon' => 'fa-star']);
        self::assertSame('style-red', $evaluator($ranged, $next)->evaluate('file.file_size', '')?->textColor);
        self::assertSame(50, $evaluator($ranged, $next)->evaluate('file.file_size', 5)?->shape?->level);
    }

    /** The Library column's cell holds the library's name, and a style stores the library's id. */
    public function testAStyleOnTheLibraryMatchesTheLibraryItNames(): void
    {
        $style = static fn(string $operator, string $value): array => [
            'id' => 's', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'library_id']], 'operator' => $operator, 'values' => [$value], 'decoration' => ['icon' => 'fa-star'],
        ];
        $matches = static fn(array $style, string $cell): bool => (new StyleEvaluator(
            [new UiPreset(1, 'style', 'Libraries', false, false, ['version' => 2, 'styles' => [$style]], '', '')],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
            libraryNames: static fn(): array => [4 => 'Movies', 5 => 'TV'],
        ))->evaluate('file.library_id', $cell) !== null;

        self::assertSame([true, false], [$matches($style('eq', '4'), 'Movies'), $matches($style('eq', '4'), 'TV')]);
        self::assertSame([false, true], [$matches($style('neq', '4'), 'Movies'), $matches($style('neq', '4'), 'TV')]);
        self::assertTrue($matches($style('eq', 'Movies'), 'Movies'), 'A typed name is a name.');
        self::assertFalse($matches($style('eq', '9'), 'Movies'), 'A removed library matches nothing.');
        self::assertFalse($matches($style('eq', '4.0'), 'Movies'), 'A number that is no id is a name.');
    }

    public function testAStyleDecoratesEveryColumnItListsAndEachReadsItsOwnValues(): void
    {
        $evaluator = $this->evaluator([$this->makePreset(1, 'Multi', [[
            'id' => 's', 'columns' => [['source' => 'file', 'field' => 'file_size'], ['source' => 'audio', 'field' => 'title']],
            'operator' => 'eq', 'values' => ['1KB'], 'decoration' => ['icon' => 'fa-star'],
        ]])]);

        self::assertTrue($evaluator->hasStyles('file.file_size'));
        self::assertTrue($evaluator->hasStyles('audio.title'));
        self::assertFalse($evaluator->hasStyles('text.title'));
        self::assertNotNull($evaluator->evaluate('audio.title', '1KB'));
        self::assertNull($evaluator->evaluate('file.file_size', '1KB'), 'A size compares as bytes.');
    }

    public function testATrackPositionBindsTheTrackColumnsOnly(): void
    {
        $evaluator = $this->evaluator([$this->makePreset(1, 'Second', [[
            'id' => 's', 'columns' => [['source' => 'audio', 'field' => 'language'], ['source' => 'mediamanager_file', 'field' => 'languages']],
            'operator' => 'is_not_null', 'values' => [], 'track' => 2, 'decoration' => ['icon' => 'fa-star'],
        ]])]);

        self::assertNull($evaluator->evaluate('audio.language', 'en', 1, 0, 2));
        self::assertNotNull($evaluator->evaluate('audio.language', 'en', 1, 1, 2));
        self::assertNotNull($evaluator->evaluate('mediamanager_file.languages', 'English', 1, 0, 2));
    }

    public function testAnAutomaticIconDrawsTheValuesFlagAndFallsThroughWithoutOne(): void
    {
        $style = static fn(string $id, string $icon): array => [
            'id' => $id, 'columns' => [['source' => 'audio', 'field' => 'language'], ['source' => 'music', 'field' => 'release_country']],
            'operator' => 'is_not_null', 'values' => [], 'decoration' => ['icon' => $icon, 'textColor' => 'style-red'],
        ];
        $evaluator = $this->evaluator([$this->makePreset(1, 'Flags', [
            ['id' => 'gb', 'columns' => [['source' => 'audio', 'field' => 'language']], 'operator' => 'eq', 'values' => ['en-GB'], 'decoration' => ['icon' => 'utf:🇬🇧']],
            $style('lang', 'auto:language-flag'),
            $style('unknown', 'fa-question'),
        ])]);

        $icon = static fn(string $value): ?string => $evaluator->evaluate('audio.language', $value)?->icon;
        self::assertSame('utf:🇺🇸', $icon('eng'));
        self::assertSame('utf:🇧🇷', $icon('pt-BR'));
        self::assertSame('utf:🇬🇧', $icon('en-GB'), 'A style above with its own icon wins.');
        self::assertSame('fa-question', $icon('und'), 'A value without a flag takes the next style.');
        self::assertSame('utf:🇺🇸', $icon('eng'), 'A repeated value answers the same.');
        self::assertNull($icon(''));
        self::assertSame('style-red', $evaluator->evaluate('audio.language', 'eng')?->textColor);

        $countries = $this->evaluator([$this->makePreset(1, 'Countries', [$style('country', 'auto:country-flag')])]);
        self::assertSame('utf:🇧🇷', $countries->evaluate('music.release_country', 'BR')?->icon);
        self::assertNull($countries->evaluate('music.release_country', 'XW'));
    }

    public function testAnOnlyWhenStyleMatchesTheFilesAndTracksItsGroupMatched(): void
    {
        $same = ['source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1'], 'track' => 'same'];
        $evaluator = $this->evaluator([$this->makePreset(1, 'Default', [[
            'id' => 's', 'columns' => [['source' => 'audio', 'field' => 'language'], ['source' => 'audio', 'field' => 'title'], ['source' => 'title', 'field' => 'title']],
            'operator' => 'is_not_null', 'values' => [], 'when' => [$same], 'decoration' => ['icon' => 'fa-star'],
        ]])]);

        $groups = $evaluator->whenGroupsFor(['audio.language', 'audio.title', 'title.title', 'text.language']);
        self::assertSame(['audio', null], array_column($groups, 'cell_source'));
        self::assertSame([[$same], [$same]], array_column($groups, 'rules'));
        self::assertSame([], $evaluator->whenGroupsFor(['text.language']));
        self::assertNull($evaluator->evaluate('audio.language', 'en', 7, 1, 2), 'A group with no record matches nothing.');

        [$cell, $file] = array_keys($groups);
        $evaluator->applyWhenMatches($cell, [7 => [1 => true]]);
        $evaluator->applyWhenMatches($file, [8 => true]);
        $evaluator->applyWhenMatches($file, [9 => true]);

        self::assertNotNull($evaluator->evaluate('audio.language', 'en', 7, 1, 2));
        self::assertNull($evaluator->evaluate('audio.language', 'en', 7, 0, 2));
        self::assertNull($evaluator->evaluate('audio.language', '', 7, 1, 2), 'The cell still has to meet the condition.');
        self::assertNull($evaluator->evaluate('audio.language', 'en', null, 1, 2));
        self::assertNotNull($evaluator->evaluate('title.title', 'x', 8), 'A second page keeps the first.');
        self::assertNotNull($evaluator->evaluate('title.title', 'x', 9));
        self::assertNull($evaluator->evaluate('title.title', 'x', 7));
    }

    /** @param list<UiPreset> $presets */
    private function evaluator(array $presets): StyleEvaluator
    {
        return new StyleEvaluator($presets, new MediaServerGroupVisibility(
            StubConnectionRegistry::allScanProviders()->providers(),
        ));
    }

    /**
     * @param string[] $values
     * @return array<string, mixed>
     */
    private function makeStyle(
        string $id,
        string $source,
        string $field,
        string $op,
        array  $values,
        string $icon = '',
        string $iconColor = '',
        string $borderColor = '',
        string $textColor = '',
        bool   $enabled = true,
    ): array {
        return [
            'id'         => $id,
            'enabled'    => $enabled,
            'columns'    => [['source' => $source, 'field' => $field]],
            'operator'   => $op,
            'values'     => $values,
            'decoration' => [
                'icon'        => $icon,
                'iconColor'   => $iconColor,
                'borderColor' => $borderColor,
                'textColor'   => $textColor,
            ],
        ];
    }

    // first-match-wins

    public function testFirstMatchWinsWithinPreset(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-check', 'style-green', 'style-red', ''),
            $this->makeStyle('s2', 'video', 'format', 'eq', ['HEVC'], 'fa-star', 'style-blue', '', ''),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('fa-check', $deco->icon);
        $this->assertSame('style-green', $deco->iconColor);
        $this->assertSame('style-red', $deco->borderColor);
        $this->assertSame('', $deco->textColor);
    }

    public function testIconOnlyReachesTheWinningDecoration(): void
    {
        $style = $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-star');
        $decoration = $style['decoration'];
        self::assertIsArray($decoration);
        $decoration['iconOnly'] = true;
        $style['decoration'] = $decoration;

        $deco = $this->evaluator([$this->makePreset(1, 'Test', [$style])])->evaluate('video.format', 'HEVC');

        self::assertNotNull($deco);
        self::assertTrue($deco->iconOnly);
    }

    public function testFillColorReachesTheWinningDecoration(): void
    {
        $style = $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC']);
        $decoration = $style['decoration'];
        self::assertIsArray($decoration);
        $decoration['fillColor'] = 'style-red';
        $style['decoration'] = $decoration;

        $deco = $this->evaluator([$this->makePreset(1, 'Test', [$style])])->evaluate('video.format', 'HEVC');

        self::assertNotNull($deco);
        self::assertSame('style-red', $deco->fillColor);
    }

    /**
     * An `@group` on either File Extension column expands through the groups, as a filter's
     * does, and keeps the style's decoration. The same value on another column stays literal.
     */
    public function testAnExtensionGroupStyleMatchesEachExtensionOfTheGroup(): void
    {
        $preset = $this->makePreset(1, 'Groups', [
            $this->makeStyle('s1', 'file', 'file_extension', 'eq', ['@video'], 'fa-film'),
            $this->makeStyle('s2', 'general', 'file_extension', 'eq', ['@video', 'nfo'], 'fa-file'),
            $this->makeStyle('s3', 'video', 'format', 'eq', ['@video'], 'fa-star'),
        ]);
        $evaluator = new StyleEvaluator(
            [$preset],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
            extensionGroups: ['video' => ['mkv', 'mp4']],
        );

        self::assertSame('fa-film', $evaluator->evaluate('file.file_extension', 'mp4')?->icon);
        self::assertNull($evaluator->evaluate('file.file_extension', 'srt'));
        self::assertNull($evaluator->evaluate('file.file_extension', '@video'));
        self::assertSame('fa-file', $evaluator->evaluate('general.file_extension', 'mkv')?->icon);
        self::assertSame('fa-file', $evaluator->evaluate('general.file_extension', 'nfo')?->icon);
        self::assertSame('fa-star', $evaluator->evaluate('video.format', '@video')?->icon);
    }

    public function testUnavailableSourceStylesStayStoredButAreInactive(): void
    {
        $preset = $this->makePreset(1, 'Portable', [
            $this->makeStyle('s1', 'plex_title', 'title', 'eq', ['Alien'], 'fa-star'),
        ]);
        $visibility = new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers());

        $evaluator = new StyleEvaluator([$preset], $visibility, new StyleConditionEvaluator());

        self::assertNull($evaluator->evaluate('plex_title.title', 'Alien'));
        $storedStyles = $preset->config['styles'] ?? null;
        self::assertIsArray($storedStyles);
        self::assertCount(1, $storedStyles);
    }

    public function testFirstMatchWinsAcrossPresets(): void
    {
        $presetA = $this->makePreset(1, 'First', [
            $this->makeStyle('a1', 'video', 'format', 'eq', ['HEVC'], 'fa-a', 'style-red'),
        ]);
        $presetB = $this->makePreset(2, 'Second', [
            $this->makeStyle('b1', 'video', 'format', 'eq', ['HEVC'], 'fa-b', 'style-blue'),
        ]);

        $evaluator = $this->evaluator([$presetA, $presetB]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('fa-a', $deco->icon);
        $this->assertSame('style-red', $deco->iconColor);
    }

    // per-column short-circuit

    public function testColumnWithNoStylesReturnsNull(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-check'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $this->assertNull($evaluator->evaluate('audio.language', 'eng'));
    }

    public function testNoActivePresetsReturnsNull(): void
    {
        $evaluator = $this->evaluator([]);
        $this->assertNull($evaluator->evaluate('video.format', 'HEVC'));
    }

    // raw-before-transform

    public function testEvaluatesRawValueNotDisplay(): void
    {
        // Boolean column: DB stores 1/0, display shows Yes/No.
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'default', 'eq', ['1'], 'fa-check', 'style-green'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.default', '1');

        $this->assertNotNull($deco);
        $this->assertSame('style-green', $deco->iconColor);
    }

    // disabled rules

    public function testDisabledRuleIsSkipped(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-star', 'style-blue', '', '', enabled: false),
            $this->makeStyle('s2', 'video', 'format', 'eq', ['HEVC'], 'fa-check', 'style-green'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('fa-check', $deco->icon);
        $this->assertSame('style-green', $deco->iconColor);
    }

    // decoration types

    public function testIconOnlyDecoration(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-clapperboard', 'style-purple'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('fa-clapperboard', $deco->icon);
        $this->assertSame('', $deco->borderColor);
    }

    public function testBorderOnlyDecoration(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], '', '', 'style-orange'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('', $deco->icon);
        $this->assertSame('style-orange', $deco->borderColor);
    }

    public function testNoDecorationWhenNoColorsAndNoIcon(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], '', '', '', ''),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        self::assertSame(['', '', '', '', ''], [$deco->icon, $deco->iconColor, $deco->borderColor, $deco->fillColor, $deco->textColor]);
    }

    public function testTextColorOnlyDecoration(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], '', '', '', 'style-green'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('', $deco->icon);
        $this->assertSame('', $deco->borderColor);
        $this->assertSame('style-green', $deco->textColor);
    }

    // hasStyles

    public function testHasStyles(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC']),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $this->assertTrue($evaluator->hasStyles('video.format'));
        $this->assertFalse($evaluator->hasStyles('audio.language'));
    }

    // inline style vars

    public function testInlineStyleVarsForTokenColors(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-icon', 'style-red', 'style-blue', 'style-green'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $vars = $deco->inlineStyleVars();
        $this->assertStringContainsString('--style-deco-icon-color:var(--style-red)', $vars);
        $this->assertStringContainsString('--style-deco-border-color:var(--style-blue)', $vars);
        $this->assertStringContainsString('--style-deco-text-color:var(--style-green-text)', $vars);
        $this->assertSame(' data-style-border="true"', $deco->dataAttrs());
    }

    public function testInlineStyleVarsForHexColors(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-icon', '#ff0000', '#00ff00'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $vars = $deco->inlineStyleVars();
        $this->assertStringContainsString('--style-deco-icon-color:#ff0000', $vars);
        $this->assertStringContainsString('--style-deco-border-color:#00ff00', $vars);
        $this->assertStringNotContainsString('--style-deco-text-color', $vars);
    }

    public function testInlineStyleVarsOmitsEmptyColors(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-icon', 'style-red'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $vars = $deco->inlineStyleVars();
        $this->assertStringContainsString('--style-deco-icon-color:var(--style-red)', $vars);
        $this->assertStringNotContainsString('--style-deco-border-color', $vars);
        $this->assertStringNotContainsString('--style-deco-text-color', $vars);
    }

    public function testNoBorderDataAttrWhenBorderColorEmpty(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('s1', 'video', 'format', 'eq', ['HEVC'], 'fa-icon', 'style-red'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $deco = $evaluator->evaluate('video.format', 'HEVC');

        $this->assertNotNull($deco);
        $this->assertSame('', $deco->dataAttrs());
    }

    // SQL match sets: rules the cell text cannot answer

    /**
     * The whole point of a match set. A General-grain `extra` cell is a 512-char preview, and
     * on the production library 518 of the 607 `"IsTruncated"` keys sit past it. So the text
     * the renderer holds says "no match" for a file that genuinely carries the key. Once the
     * database has decided the rule, membership answers it and the truncated text is never
     * consulted.
     */
    public function testAMatchSetDecidesTheRuleInsteadOfTheTruncatedCellText(): void
    {
        $preset = $this->makePreset(1, 'Damaged', [
            $this->makeStyle('d1', 'general', 'extra', 'contains', ['"IsTruncated"'], 'fa-triangle-exclamation'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $rules = $evaluator->rulesFor('general.extra');
        self::assertCount(1, $rules);

        $evaluator->applyMatchSet($rules[0]['ref'], [42 => true]);

        // The preview text carries no trace of the key, yet file 42 still decorates …
        $deco = $evaluator->evaluate('general.extra', '{"Attachments":"cover.jpg"}', 42);
        self::assertNotNull($deco);
        self::assertSame('fa-triangle-exclamation', $deco->icon);

        // … and a file outside the set does not, even though its text WOULD have matched.
        self::assertNull($evaluator->evaluate('general.extra', '{"IsTruncated":"Yes"}', 43));
    }

    /**
     * A rule carrying a match set is skipped when the row has no id to look up, rather than
     * silently falling back to the preview text. That fallback is the bug the match set
     * exists to remove, and it would reappear for exactly the rows it hurts most.
     */
    public function testAMatchSetRuleIsSkippedWithoutAMediaFileId(): void
    {
        $preset = $this->makePreset(1, 'Damaged', [
            $this->makeStyle('d1', 'general', 'extra', 'contains', ['"IsTruncated"'], 'fa-triangle-exclamation'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $evaluator->applyMatchSet($evaluator->rulesFor('general.extra')[0]['ref'], [42 => true]);

        self::assertNull($evaluator->evaluate('general.extra', '{"IsTruncated":"Yes"}'));
    }

    /**
     * Only the rule that got a set changes behavior. A second rule on the same column. And
     * every rule on any other column. Keeps its ordinary in-memory evaluation, which is also
     * what a rule whose query FAILED falls back to.
     */
    public function testRulesWithoutAMatchSetStillEvaluateFromTheValue(): void
    {
        $preset = $this->makePreset(1, 'Mixed', [
            $this->makeStyle('m1', 'general', 'extra', 'contains', ['"IsTruncated"'], 'fa-from-sql'),
            $this->makeStyle('m2', 'general', 'extra', 'contains', ['Attachments'], 'fa-from-text'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $rules = $evaluator->rulesFor('general.extra');
        self::assertCount(2, $rules);

        // Only the FIRST rule is decided in SQL; it does not match file 7.
        $evaluator->applyMatchSet($rules[0]['ref'], [99 => true]);

        $deco = $evaluator->evaluate('general.extra', '{"Attachments":"cover.jpg"}', 7);
        self::assertNotNull($deco);
        self::assertSame('fa-from-text', $deco->icon, 'the un-set rule must still read the value');
    }

    /**
     * The ref is positional, not the rule's own `id`: two imported copies of a shipped
     * template carry the same `style_lang_en`, and keying match sets on that would let one
     * rule's set decide the other's rows.
     */
    public function testRefsAreDistinctForRulesSharingAnId(): void
    {
        $presetA = $this->makePreset(1, 'A', [
            $this->makeStyle('shared_id', 'general', 'extra', 'contains', ['"NeedleA"'], 'fa-a'),
        ]);
        $presetB = $this->makePreset(2, 'B', [
            $this->makeStyle('shared_id', 'general', 'extra', 'contains', ['"NeedleB"'], 'fa-b'),
        ]);

        $evaluator = $this->evaluator([$presetA, $presetB]);
        $rules = $evaluator->rulesFor('general.extra');

        self::assertCount(2, $rules);
        self::assertNotSame($rules[0]['ref'], $rules[1]['ref']);

        // Give only the SECOND rule a set; the first must not inherit it. Neither needle
        // appears in the text, so a decoration can only come from the set.
        $evaluator->applyMatchSet($rules[1]['ref'], [5 => true]);

        $deco = $evaluator->evaluate('general.extra', '{"Attachments":"cover.jpg"}', 5);
        self::assertNotNull($deco);
        self::assertSame('fa-b', $deco->icon);
    }

    /** A disabled rule is not indexed at all, so it never claims a ref or a match set. */
    public function testDisabledRulesAreAbsentFromRefs(): void
    {
        $preset = $this->makePreset(1, 'Test', [
            $this->makeStyle('off', 'general', 'extra', 'contains', ['x'], 'fa-off', enabled: false),
            $this->makeStyle('on', 'general', 'extra', 'contains', ['y'], 'fa-on'),
        ]);

        $evaluator = $this->evaluator([$preset]);
        $rules = $evaluator->rulesFor('general.extra');

        self::assertCount(1, $rules);
        self::assertSame('fa-on', $rules[0]['rule']->decorationIcon);
    }

    /** A column with no styles hands out no refs. */
    public function testRulesForAnUnstyledColumnIsEmpty(): void
    {
        $evaluator = $this->evaluator([]);

        self::assertSame([], $evaluator->rulesFor('general.extra'));
    }

    /**
     * A style on track 2 decorates the second value of a multi-track cell and no other,
     * while a style on any track still decorates every matching value.
     */
    public function testAStyleOnATrackPositionDecoratesOnlyThatPartOfTheCell(): void
    {
        $onSecond = ['track' => 2] + $this->makeStyle('s1', 'audio', 'language_normalized', 'eq', ['en'], 'fa-flag');
        $onLast = ['track' => 'last'] + $this->makeStyle('s2', 'audio', 'format', 'eq', ['AAC'], 'fa-music');
        $evaluator = $this->evaluator([$this->makePreset(1, 'Tracks', [$onSecond, $onLast])]);

        self::assertNull($evaluator->evaluate('audio.language_normalized', 'en', null, 0, 3));
        self::assertNotNull($evaluator->evaluate('audio.language_normalized', 'en', null, 1, 3));
        self::assertNull($evaluator->evaluate('audio.format', 'AAC', null, 1, 3));
        self::assertNotNull($evaluator->evaluate('audio.format', 'AAC', null, 2, 3));

        $anyTrack = $this->evaluator([$this->makePreset(1, 'Any', [
            $this->makeStyle('s3', 'audio', 'language_normalized', 'eq', ['en'], 'fa-flag'),
        ])]);
        self::assertNotNull($anyTrack->evaluate('audio.language_normalized', 'en', null, 0, 3));
        self::assertNotNull($anyTrack->evaluate('audio.language_normalized', 'en', null, 2, 3));
    }

    /**
     * A style reads a size, a bitrate or a duration with its unit, as a filter does, and a
     * number written without one still matches as before.
     */
    public function testAStyleReadsAValueWithItsUnitAsAFilterDoes(): void
    {
        $evaluator = $this->evaluator([$this->makePreset(1, 'Units', [
            $this->makeStyle('size', 'file', 'file_size', 'gte', ['40GB'], textColor: 'style-red'),
            $this->makeStyle('rate', 'general', 'overall_bit_rate', 'lt', ['2Mbps'], textColor: 'style-orange'),
            $this->makeStyle('long', 'general', 'duration', 'gte', ['3h'], textColor: 'style-purple'),
            $this->makeStyle('plain', 'video', 'width', 'gte', ['3840'], textColor: 'style-amber'),
        ])]);

        self::assertNotNull($evaluator->evaluate('file.file_size', 41_000_000_000));
        self::assertNull($evaluator->evaluate('file.file_size', 39_000_000_000));
        self::assertNotNull($evaluator->evaluate('general.overall_bit_rate', '1500000'));
        self::assertNull($evaluator->evaluate('general.overall_bit_rate', '2500000'));
        self::assertNotNull($evaluator->evaluate('general.duration', 10_800));
        self::assertNull($evaluator->evaluate('general.duration', 10_799));
        self::assertNotNull($evaluator->evaluate('video.width', 3840));
    }

    /**
     * A style on a date column is decided by the database for a page, as a filter is, so Recently
     * Added marks the files its group's answer names and leaves the rest plain.
     */
    public function testAStyleOnADateIsTheAnswerOfItsOwnGroup(): void
    {
        $evaluator = $this->evaluator([$this->makePreset(1, 'Recent', [
            $this->makeStyle('file', 'file', 'created_at', 'gte', ['7 days ago'], textColor: 'style-green'),
        ])]);

        $groups = $evaluator->whenGroupsFor(['file.created_at']);
        self::assertCount(1, $groups);
        $group = array_values($groups)[0];
        self::assertSame([['source' => 'file', 'field' => 'created_at', 'operator' => 'gte', 'values' => ['7 days ago'], 'connector' => 'and', 'enabled' => true]], $group['rules']);
        self::assertNull($group['cell_source']);

        $yesterday = gmdate('Y-m-d H:i:s', time() - 86_400);
        self::assertNull($evaluator->evaluate('file.created_at', $yesterday, 1), 'no answer marks nothing');
        $groupKey = array_key_first($groups);
        self::assertIsString($groupKey);
        $evaluator->applyWhenMatches($groupKey, [1 => true]);
        self::assertNotNull($evaluator->evaluate('file.created_at', $yesterday, 1));
        self::assertNull($evaluator->evaluate('file.created_at', $yesterday, 2));
    }

    /**
     * A folder's value is drawn on one file's row and stands for every file that holds it. A rule
     * that reads a file, an Only When group, a date's group, or a match set, marks the value only
     * when it marks each of those files, and a rule on the value alone reads the value.
     */
    public function testAValueThatStandsForSeveralFilesTakesAFileRuleOnlyWhenEachTakesIt(): void
    {
        $evaluator = $this->evaluator([$this->makePreset(1, 'Folder', [
            ['id' => 'when', 'columns' => [['source' => 'file', 'field' => 'file_extension']], 'operator' => 'eq', 'values' => ['mkv'],
                'when' => [['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => ['200']]], 'decoration' => ['icon' => 'fa-star']],
            ['id' => 'track', 'columns' => [['source' => 'audio', 'field' => 'language']], 'operator' => 'is_not_null', 'values' => [],
                'when' => [['source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1'], 'track' => 'same']], 'decoration' => ['icon' => 'fa-flag']],
            $this->makeStyle('date', 'file', 'file_mtime', 'gte', ['2026-06-01'], textColor: 'style-green'),
            $this->makeStyle('size', 'file', 'file_size', 'gte', ['200'], textColor: 'style-red'),
            $this->makeStyle('json', 'general', 'extra', 'contains', ['"IsTruncated"'], 'fa-triangle-exclamation'),
        ])]);
        $groups = $evaluator->whenGroupsFor(['file.file_extension', 'audio.language', 'file.file_mtime']);
        self::assertCount(3, $groups);
        [$when, $track, $date] = array_keys($groups);
        $evaluator->applyWhenMatches($when, [1 => true, 2 => true]);
        $evaluator->applyWhenMatches($track, [1 => [0 => true, 1 => true], 2 => [1 => true], 3 => [1 => true]]);
        $evaluator->applyWhenMatches($date, [4 => true]);
        $evaluator->applyMatchSet($evaluator->rulesFor('general.extra')[0]['ref'], [1 => true, 2 => true]);

        self::assertNotNull($evaluator->evaluate('file.file_extension', 'mkv', 1), 'No value stands for another file yet, so file 1 reads its own.');
        $evaluator->valuesStandFor([1 => [
            'file.file_extension' => [1, 3],
            'audio.language' => [1, 2, 3],
            'file.file_mtime' => [4],
            'file.file_size' => [1, 3],
            'general.extra' => [1, 2],
        ]]);

        self::assertNull($evaluator->evaluate('file.file_extension', 'mkv', 1), 'File 3 is under 200 bytes.');
        self::assertSame([null, 'fa-flag'], [$evaluator->evaluate('audio.language', 'en', 1, 0, 2)?->icon, $evaluator->evaluate('audio.language', 'en', 1, 1, 2)?->icon], 'Each file has its second track default, and file 1 alone its first.');
        self::assertSame('style-green', $evaluator->evaluate('file.file_mtime', 1_800_000_000, 1)?->textColor, 'The newest date is file 4\'s, which its group marks.');
        self::assertSame('style-red', $evaluator->evaluate('file.file_size', 300, 1)?->textColor, 'A rule on the value alone reads the total.');
        self::assertSame('fa-triangle-exclamation', $evaluator->evaluate('general.extra', '{}', 1)?->icon);
        self::assertNotNull($evaluator->evaluate('file.file_extension', 'mkv', 2), 'Another file\'s row stands for itself.');

        $evaluator->valuesStandFor([1 => ['file.file_extension' => [1, 2], 'file.file_mtime' => []]]);
        self::assertNotNull($evaluator->evaluate('file.file_extension', 'mkv', 1), 'Files 1 and 2 are each 200 bytes or more.');
        self::assertNull($evaluator->evaluate('file.file_mtime', 1_800_000_000, 1), 'A value that stands for no file takes no rule that reads one.');
    }

    /**
     * Tabularr Default's cutoff mark draws on a file whose media manager says the quality cutoff
     * is not met, while a media manager is usable. With none usable, as on a copy of a database
     * whose connection keys are blank, a style on a media manager's column marks nothing, as a
     * filter with the same condition finds nothing, although the column still shows the stored
     * Yes. A browser check of FIX-COLOR-PICKS on such a copy saw the mark missing for that reason.
     */
    public function testTabularrDefaultMarksAFileBelowItsCutoffWhileAMediaManagerIsUsable(): void
    {
        $template = Json::decodeArrayOrEmpty((string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/templates/style/tabularr-default.json'));
        $preset = new UiPreset(1, 'style', 'Tabularr Default', false, false, Cast::toStringKeyedArray($template['config'] ?? null), '', '');
        $evaluator = static fn(StubConnectionRegistry $connections): StyleEvaluator => new StyleEvaluator([$preset], new MediaServerGroupVisibility($connections->providers()));
        $key = 'mediamanager_file.quality_cutoff_not_met';

        $usable = $evaluator(StubConnectionRegistry::withTypes('sonarr'));
        $mark = $usable->evaluate($key, 1, 7);
        self::assertSame('fa-triangle-exclamation', $mark?->icon);
        self::assertSame('style-red', $mark->fillColor);
        self::assertNotNull($usable->evaluate($key, '1', 7), 'a value read as text marks the same');
        self::assertNull($usable->evaluate($key, 0, 7), 'a file that meets its cutoff takes no mark');

        $blankKey = $evaluator(StubConnectionRegistry::of([StubConnectionRegistry::connection('sonarr', apiKey: '')]));
        self::assertFalse($blankKey->hasStyles($key));
        self::assertNull($blankKey->evaluate($key, 1, 7));
        self::assertSame(['mediamanager_file'], $blankKey->unconnectedSourcesOn(['file.filename', $key, 'mediamanager_file.quality_cutoff']), 'the page says why the column takes no mark');
        self::assertSame([], $blankKey->unconnectedSourcesOn(['file.filename']), 'a column the table does not show is not named');
        self::assertSame([], $usable->unconnectedSourcesOn([$key]));
    }

    /** A disabled style needs no connection, so its column is not named. */
    public function testADisabledStyleOnAnUnconnectedSourceIsNotNamed(): void
    {
        $style = ['id' => 's', 'columns' => [['source' => 'plex_title', 'field' => 'title']], 'operator' => 'is_not_null', 'values' => [], 'when' => [], 'decoration' => ['textColor' => 'style-red']];
        $named = static fn(bool $enabled): array => new StyleEvaluator(
            [new UiPreset(1, 'style', 'Plex', false, false, ['version' => 2, 'styles' => [['enabled' => $enabled] + $style]], '', '')],
            new MediaServerGroupVisibility(StubConnectionRegistry::withTypes('sonarr')->providers()),
        )->unconnectedSourcesOn(['plex_title.title']);

        self::assertSame(['plex_title'], $named(true));
        self::assertSame([], $named(false));
    }
}

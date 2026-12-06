<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TitleTagChip;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP half of the shared chip fixture. The JS half (tests/js/tag-chip.test.js) runs the
 * same tests/Fixtures/title-tag-chip-parity.json cases through
 * web/assets/js/app/tag-chip.js. If the two renderers drift, one of the two gates goes
 * red on the byte that differs.
 *
 * Byte equality rather than "same attributes" is the point. A chip rendered by the server
 * and one rendered by the browser sit next to each other in the tag modal and in the
 * import list, and anything that differs between them is a difference the user can see.
 */
final class TitleTagChipParityTest extends TestCase
{
    /**
     * @param array{label?: string, color?: string, icon?: string, href?: string, automatic?: bool, tooltip?: string, extraClass?: string} $spec
     */
    #[DataProvider('parityCases')]
    public function testRenderMatchesFixtureExpectation(array $spec, string $expected): void
    {
        self::assertSame($expected, TitleTagChip::render(
            [
                'label' => $spec['label'] ?? '',
                'color' => $spec['color'] ?? '',
                'icon' => $spec['icon'] ?? '',
            ],
            href: $spec['href'] ?? null,
            automatic: $spec['automatic'] ?? false,
            tooltip: $spec['tooltip'] ?? null,
            extraClass: $spec['extraClass'] ?? '',
        ));
    }

    /**
     * The model and the row shape are two spellings of one tag, so they render one chip.
     * The media table carries the array and everything else carries the model; a
     * difference here would be a chip that changes when you scroll to it.
     */
    public function testTheModelAndTheRowShapeRenderTheSameChip(): void
    {
        $tag = new \App\Library\TitleTags\Models\TitleTag(
            id: 7,
            tagKey: 'anime',
            label: 'Anime',
            labelNormalized: 'anime',
            description: '',
            color: 'style-red',
            icon: 'fa-tag',
            isArchived: false,
            sortOrder: 0,
            createdAt: '',
            updatedAt: '',
        );

        self::assertSame(
            TitleTagChip::render(['label' => 'Anime', 'color' => 'style-red', 'icon' => 'fa-tag']),
            TitleTagChip::render($tag),
        );
    }

    /**
     * A chip for something other than one tag wraps its label the same way, and markup
     * that belongs inside it follows the label rather than joining it. The collapsed
     * chip's hover panel inside the label element would be cut off with the text.
     */
    public function testAPlainChipWrapsItsLabelAheadOfItsInnerMarkup(): void
    {
        self::assertSame(
            '<span class="title-tag-chip title-tag-count-chip" data-title-tag-hover>'
            . '<span class="title-tag-chip-label"><bdi>5 tags</bdi></span><span class="panel"></span></span>',
            TitleTagChip::plain(
                '5 tags',
                extraClass: 'title-tag-count-chip',
                innerHtml: '<span class="panel"></span>',
                attributes: ['data-title-tag-hover' => ''],
            ),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function parityCases(): iterable
    {
        $path = dirname(__DIR__, 3) . '/Fixtures/title-tag-chip-parity.json';
        $json = file_get_contents($path);
        self::assertIsString($json, 'Could not read the title-tag-chip parity fixture.');
        /** @var array{cases: list<array{name: string, spec: array<string, mixed>, expected: string}>} $data */
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            yield $case['name'] => [$case['spec'], $case['expected']];
        }
    }

    public function testPlainAttributesEscapeTheirValuesAndRenderingDefaultsToManual(): void
    {
        self::assertSame('<span class="title-tag-chip" data-key="a&amp;&quot;b"><span class="title-tag-chip-label"><bdi>X</bdi></span></span>', TitleTagChip::plain('X', attributes: ['data-key' => 'a&"b']));
        self::assertSame(TitleTagChip::render(['label' => 'X'], automatic: false), TitleTagChip::render(['label' => 'X']));
    }
}

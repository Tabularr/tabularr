<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\LanguageListField;
use App\Web\ValueCatalogs\CatalogEntry;
use PHPUnit\Framework\TestCase;

final class LanguageListFieldTest extends TestCase
{
    public function testTheHostCarriesTheStoredCodesAndTheOfferedLanguages(): void
    {
        $options = self::options(LanguageListField::html('langs', 'page-field', 'new_subtitles.languages', 'EN, ,pt', 'Languages to list', [new CatalogEntry('en', 'English')]));

        self::assertSame('new_subtitles.languages', $options['name']);
        self::assertSame(['en', 'pt'], $options['values']);
        self::assertSame(['entries' => [(new CatalogEntry('en', 'English'))->toArray()], 'library' => null], $options['source']);
        self::assertSame('Languages to list', $options['label']);
        self::assertSame(',', $options['separator']);
        self::assertFalse($options['freeText']);
    }

    public function testAnEmptyValueIsAnEmptyList(): void
    {
        self::assertSame([], self::options(LanguageListField::html('a', 'page-field', 'b', '', 'c', []))['values']);
    }

    public function testTheIdAndTheClassAreEscaped(): void
    {
        $html = LanguageListField::html('a"><script>', 'x" onclick="y', 'b', '', 'c', []);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('" onclick="', $html);
        self::assertSame('a"><script>', self::element($html)->getAttribute('id'));
        self::assertStringEndsWith('></div>', $html);
    }

    /** @return array<string, mixed> */
    private static function options(string $html): array
    {
        $decoded = json_decode(self::element($html)->getAttribute('data-token-field'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function element(string $html): \DOMElement
    {
        $document = new \DOMDocument();
        $document->loadHTML('<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $element = $document->getElementsByTagName('div')->item(0);
        self::assertInstanceOf(\DOMElement::class, $element);

        return $element;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ExtensionListField;
use PHPUnit\Framework\TestCase;

final class ExtensionListFieldTest extends TestCase
{
    public function testTheHostCarriesTheStoredListAsTokenFieldOptions(): void
    {
        $options = self::options(ExtensionListField::html('enrich-only', 'page-field', 'library.enrich.only_extensions', '@audio, , .MKV ,@video', 'Extensions to enrich'));

        self::assertSame('library.enrich.only_extensions', $options['name']);
        self::assertSame(['@audio', '.MKV', '@video'], $options['values']);
        self::assertSame('extension', $options['catalog']);
        self::assertSame('settings', $options['surface']);
        self::assertSame('Extensions to enrich', $options['label']);
        self::assertSame(['lowercase' => true, 'dropLeading' => '.'], $options['normalize']);
        self::assertSame(', ', $options['separator']);
        self::assertTrue($options['prefetch']);
    }

    public function testTheHostIsOneClosedElement(): void
    {
        self::assertStringEndsWith('></div>', ExtensionListField::html('a', 'page-field', 'b', '', 'c', 'nfo'));
    }

    public function testAnEmptyValueIsAnEmptyList(): void
    {
        self::assertSame([], self::options(ExtensionListField::html('a', 'page-field', 'b', '', 'c'))['values']);
    }

    public function testTheSuggestedValueIsAnAttributeOnlyWhenGiven(): void
    {
        $with = self::element(ExtensionListField::html('exclude-ignore', 'page-field', 'n', '', 'l', 'nfo, "txt"'));
        $without = self::element(ExtensionListField::html('exclude-ignore', 'page-field', 'n', '', 'l'));

        self::assertSame('nfo, "txt"', $with->getAttribute('data-suggested-value'));
        self::assertFalse($without->hasAttribute('data-suggested-value'));
        self::assertSame('exclude-ignore', $with->getAttribute('id'));
        self::assertSame('page-field', $with->getAttribute('class'));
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

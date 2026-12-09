<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/generate-font-awesome-solid-catalog.php';

/**
 * The catalog generator reads Font Awesome's search terms from a release's metadata and from
 * the terms file it keeps beside the alias file.
 *
 * Mirrors: tools/generate-font-awesome-solid-catalog.php
 */
final class FontAwesomeSearchTermsTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fa-terms-' . bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
    }

    public function testItKeepsTheFreeSolidIconsTermsLowercasedOnceEachAndKeyedByClass(): void
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'icons.json';
        file_put_contents($path, json_encode([
            // json_decode() gives a digit icon an integer key, which is still an icon.
            '0'     => ['free' => ['solid'], 'search' => ['terms' => ['Digit Zero', 'none']]],
            'cube'  => ['free' => ['solid'], 'search' => ['terms' => ['3d', 'Block', ' block ', '']]],
            'clock' => ['free' => ['regular', 'solid'], 'search' => ['terms' => ['time']]],
            'pro'   => ['free' => [], 'search' => ['terms' => ['paid']]],
            'brand' => ['free' => ['brands'], 'search' => ['terms' => ['logo']]],
        ], JSON_THROW_ON_ERROR));

        self::assertSame([
            'fa-0'     => ['digit zero', 'none'],
            'fa-clock' => ['time'],
            'fa-cube'  => ['3d', 'block'],
        ], font_awesome_search_terms_from_metadata($path));
    }

    public function testTheTermsFileItWritesReadsBackAsTheSameTerms(): void
    {
        $terms = ['fa-0' => ['digit zero'], 'fa-masks-theater' => ['theatre', 'o’clock']];
        $file = font_awesome_search_terms_file($terms);

        $decoded = json_decode($file, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('6.5.1', $decoded['version']);
        self::assertSame('MIT', $decoded['license']);
        self::assertSame($terms, $decoded['terms']);
        self::assertStringContainsString("\n    \"fa-0\": [\"digit zero\"],\n", $file);
        self::assertStringEndsWith("}\n", $file);
    }

    public function testTheCatalogCarriesTheTermsOfEveryIcon(): void
    {
        $terms = font_awesome_search_terms();

        self::assertContains('block', $terms['fa-cube']);
        self::assertContains('movie', $terms['fa-film']);
        self::assertStringContainsString(
            '"terms": ["3d","block","dice","package","square","tesseract"],',
            font_awesome_solid_catalog_source(),
        );
    }
}

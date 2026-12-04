<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\OnlinePresets;

use App\MediaTable\OnlinePresets\OnlinePresetLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A pasted text is a preset's link only when it is the website's page of one preset, and the id is all
 * that is taken of it.
 */
final class OnlinePresetLinkTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function links(): iterable
    {
        yield 'bare' => ['https://presets.tabularr.com/p/a1b2c3d4', 'a1b2c3d4'];
        yield 'with its name' => ['https://presets.tabularr.com/p/a1b2c3d4/old-codecs-in-4k', 'a1b2c3d4'];
        yield 'a slash at the end' => ['https://presets.tabularr.com/p/a1b2c3d4/', 'a1b2c3d4'];
        yield 'a query and a fragment' => ['https://presets.tabularr.com/p/a1b2c3d4/x?from=tabularr#rate', 'a1b2c3d4'];
        yield 'spaces and a line around it' => ["  https://presets.tabularr.com/p/a1b2c3d4\n", 'a1b2c3d4'];
        yield 'the host in capitals' => ['https://PRESETS.Tabularr.com/p/a1b2c3d4', 'a1b2c3d4'];
    }

    #[DataProvider('links')]
    public function testTheWebsitesPageOfOnePresetIsALink(string $text, string $id): void
    {
        self::assertSame($id, OnlinePresetLink::presetId($text));
        self::assertTrue(OnlinePresetLink::isLink($text));
    }

    /** @return iterable<string, array{string}> */
    public static function notLinks(): iterable
    {
        yield 'plain http' => ['http://presets.tabularr.com/p/a1b2c3d4'];
        yield 'another host' => ['https://presets.tabularr.com.example.org/p/a1b2c3d4'];
        yield 'a host that ends the same' => ['https://evilpresets.tabularr.com/p/a1b2c3d4'];
        yield 'a user in it' => ['https://someone@presets.tabularr.com/p/a1b2c3d4'];
        yield 'a port' => ['https://presets.tabularr.com:8443/p/a1b2c3d4'];
        yield 'an id in capitals' => ['https://presets.tabularr.com/p/A1B2C3D4'];
        yield 'a short id' => ['https://presets.tabularr.com/p/a1b2c3'];
        yield 'a long id' => ['https://presets.tabularr.com/p/a1b2c3d4e'];
        yield 'another page' => ['https://presets.tabularr.com/submit'];
        yield 'a path that climbs' => ['https://presets.tabularr.com/p/../p/a1b2c3d4'];
        yield 'a file' => ['{"version": 1, "preset_type": "filter"}'];
        yield 'two links' => ["https://presets.tabularr.com/p/a1b2c3d4\nhttps://presets.tabularr.com/p/b1b2c3d4"];
        yield 'empty' => [''];
    }

    #[DataProvider('notLinks')]
    public function testAnythingElseIsNone(string $text): void
    {
        self::assertNull(OnlinePresetLink::presetId($text));
    }

    public function testACollectionsPageIsACollectionsLink(): void
    {
        self::assertSame('c0ffee12', OnlinePresetLink::collectionId('https://presets.tabularr.com/c/c0ffee12/a-4k-hdr-library'));
        self::assertNull(OnlinePresetLink::collectionId('https://presets.tabularr.com/p/c0ffee12'));
        self::assertNull(OnlinePresetLink::presetId('https://presets.tabularr.com/c/c0ffee12'));
        self::assertTrue(OnlinePresetLink::isLink('https://presets.tabularr.com/c/c0ffee12'));
    }

    public function testATextThatOnlyLooksLikeTheWebsiteIsNoLink(): void
    {
        // A file that names the link inside it is a file.
        self::assertFalse(OnlinePresetLink::isLink('{"source": {"link": "https://presets.tabularr.com/p/a1b2c3d4"}}'));
        self::assertTrue(OnlinePresetLink::looksLikeLink('https://presets.tabularr.com/nothing'));
        self::assertFalse(OnlinePresetLink::looksLikeLink('{"source": {"link": "https://presets.tabularr.com/p/a1b2c3d4"}}'));
    }
}

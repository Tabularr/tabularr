<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\ServarrTagName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The name of a tag created in Sonarr, Radarr or Lidarr: lowercase words joined by dashes. */
final class ServarrTagNameTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function labels(): array
    {
        return [
            'spaces become dashes' => ['Keep Forever', 'keep-forever'],
            'an apostrophe joins its word' => ["Don't Encode", 'dont-encode'],
            'a typographic apostrophe joins its word' => ['Don’t Encode', 'dont-encode'],
            'runs of separators become one dash' => ['Waiting  for _ subs!', 'waiting-for-subs'],
            'edges lose their dashes' => [' -rawr- ', 'rawr'],
            'a dashed name stays as it is' => ['dont-dl-x265', 'dont-dl-x265'],
            'letters beyond ASCII stay' => ['Série Noire', 'série-noire'],
            'digits stay' => ['4K HDR', '4k-hdr'],
            'nothing to keep' => ['!!', ''],
        ];
    }

    #[DataProvider('labels')]
    public function testFromLabel(string $label, string $expected): void
    {
        self::assertSame($expected, ServarrTagName::fromLabel($label));
    }
}

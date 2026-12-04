<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\TitleFormat;

use App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens;
use PHPUnit\Framework\TestCase;

final class TrackTitleTokensTest extends TestCase
{
    public function testIdsIncludeEveryDocumentedTokenPlusLegacyAlias(): void
    {
        $ids = TrackTitleTokens::ids();

        foreach ([
            'language_name', 'language_code', 'language_code_upper', 'properties',
            'codec', 'codec_full', 'channels', 'channel_mode', 'channel_layout',
            'bitrate', 'sample_rate', 'bit_depth', 'resolution', 'hdr', 'position',
            'source_title', 'channel_summary',
        ] as $token) {
            $this->assertContains($token, $ids, "Missing token: {$token}");
        }
    }

    public function testCatalogExcludesLegacyAliasButKeepsItValid(): void
    {
        $catalogIds = array_column(TrackTitleTokens::catalog(), 'id');

        // channel_summary is a valid (parseable) token but is not offered as a chip.
        $this->assertContains('channel_summary', TrackTitleTokens::ids());
        $this->assertNotContains('channel_summary', $catalogIds);
        $this->assertContains('language_name', $catalogIds);
    }

    public function testCatalogEntriesCarryLabelDescriptionAndKinds(): void
    {
        foreach (TrackTitleTokens::catalog() as $entry) {
            $this->assertArrayHasKey('id', $entry);
            $this->assertNotSame('', $entry['label']);
            $this->assertNotSame('', $entry['description']);
            $this->assertNotSame([], $entry['kinds']);
            foreach ($entry['kinds'] as $kind) {
                $this->assertContains($kind, ['video', 'audio', 'text']);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Fences the short header-tag dictionary consumed by
 * {@see \App\Web\Presenters\HeaderLabelResolver}.
 *
 * Every assertion folds over the live registries. `groupColumns()`,
 * `MediaServerColumnGroups::allGroups()`, `CalculatedFieldCatalog::subgroups()`. Never a
 * list copied into this file. A fence anchored on a copy never fires: a new group (or a
 * new media-server service) would arrive untagged and the test would still pass while the
 * table quietly lost its ability to disambiguate that group.
 */
final class MediaColumnHeaderTagsTest extends TestCase
{
    /** Untagged groups cannot be qualified at all, so this is the load-bearing one. */
    public function testEveryCatalogGroupHasATag(): void
    {
        $tags = MediaColumnReferenceCatalog::groupHeaderTags();

        foreach (array_keys(MediaColumnReferenceCatalog::groupColumns()) as $group) {
            self::assertArrayHasKey($group, $tags, "Column group '{$group}' has no short header tag.");
        }

        foreach (array_keys(CalculatedFieldCatalog::subgroups()) as $group) {
            self::assertArrayHasKey($group, $tags, "Calculated group '{$group}' has no short header tag.");
        }
    }

    public function testEveryTagIsNonEmptyAsciiAndFreeOfTheLabelSeparator(): void
    {
        foreach (MediaColumnReferenceCatalog::groupHeaderTags() as $group => $levels) {
            foreach ($levels as $level => $tag) {
                self::assertNotSame('', $tag, "Group '{$group}' has an empty level-{$level} tag.");
                self::assertMatchesRegularExpression(
                    '/^[A-Za-z0-9-]+$/',
                    $tag,
                    "Tag '{$tag}' for group '{$group}' must stay ASCII and must not contain the ':' separator.",
                );
            }
        }
    }

    /**
     * Level 2 is the escalation target, so it is the level that actually has to separate
     * two groups. Level 1 is deliberately *not* unique. A shared level-1 tag is the
     * signal that triggers the escalation.
     */
    public function testLevelTwoTagsAreUniqueAcrossEveryGroup(): void
    {
        $seen = [];
        foreach (MediaColumnReferenceCatalog::groupHeaderTags() as $group => [, $levelTwo]) {
            self::assertArrayNotHasKey(
                $levelTwo,
                $seen,
                "Groups '{$group}' and '" . ($seen[$levelTwo] ?? '') . "' share the level-2 tag '{$levelTwo}'.",
            );
            $seen[$levelTwo] = $group;
        }
    }

    public function testMediaServerGroupsShareAFamilyTagAndDifferByGrain(): void
    {
        $tags = MediaColumnReferenceCatalog::groupHeaderTags();

        /** @var array<string, list<string>> $byService */
        $byService = [];
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            self::assertArrayHasKey($group['key'], $tags, "Media-server group '{$group['key']}' has no tag.");
            $byService[$group['service']->value][] = $tags[$group['key']][0];
        }

        foreach ($byService as $service => $familyTags) {
            self::assertCount(
                1,
                array_unique($familyTags),
                "Every grain of '{$service}' must share one level-1 tag, or a Plex-vs-Plex collision could not escalate.",
            );
        }
    }

    /** A level-2 tag must genuinely narrow its level-1 tag, never repeat it. */
    public function testGroupedFamiliesEscalateToADistinctSecondLevel(): void
    {
        foreach (MediaColumnReferenceCatalog::groupHeaderTags() as $group => [$levelOne, $levelTwo]) {
            if (str_contains($group, '_')) {
                self::assertNotSame($levelOne, $levelTwo, "Group '{$group}' cannot escalate — both tag levels are '{$levelOne}'.");
                self::assertStringStartsWith($levelOne . '-', $levelTwo, "Group '{$group}' level-2 tag should extend its level-1 tag.");
                continue;
            }

            self::assertSame($levelOne, $levelTwo, "Standalone group '{$group}' has no family, so both levels should match.");
        }
    }

    /** The curated tags for the groups a user meets most often. */
    public function testCuratedTagsForTheCommonGroups(): void
    {
        $tags = MediaColumnReferenceCatalog::groupHeaderTags();

        self::assertSame(['V', 'V'], $tags['video']);
        self::assertSame(['A', 'A'], $tags['audio']);
        self::assertSame(['S', 'S'], $tags['text']);
        self::assertSame(['T', 'T'], $tags['title']);
        self::assertSame(['MM', 'MM-T'], $tags['mediamanager_title']);
        self::assertSame(['Plex', 'Plex-E'], $tags['plex_entry']);
        self::assertSame(['JF', 'JF-T'], $tags['jellyfin_title']);
        self::assertSame(['Emby', 'Emby-F'], $tags['emby_file']);
        self::assertSame(['Calc', 'Calc-Vol'], $tags['calc_volume']);
    }
}

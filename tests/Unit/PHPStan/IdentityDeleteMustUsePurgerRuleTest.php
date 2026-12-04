<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\IdentityDeleteMustUsePurgerRule;

/**
 * @extends RuleTestCase<IdentityDeleteMustUsePurgerRule>
 */
final class IdentityDeleteMustUsePurgerRuleTest extends RuleTestCase
{
    private const string MESSAGE = '%s outside the sanctioned purge path is not allowed. Media '
        . 'identity (media_titles → media_volumes → media_entries → media_items) is durable: a scan, '
        . 'a missing file, or a library removal soft-deletes media_files and keeps media_item_id, so '
        . 'a returning file reconnects to the same item id and keeps its tags, Servarr links and '
        . 'probe state. Only the explicit user-confirmed purge (LibraryDataPurger) may delete '
        . 'identity. See docs/MEDIA_IDENTITY.md and CODING_STANDARDS.md "Media identity is '
        . 'durable — never auto-delete it".';

    protected function getRule(): Rule
    {
        return new IdentityDeleteMustUsePurgerRule(
            'App\Library\Identity\MediaIdentityPurgeRepository',
            [
                'deleteOrphanedMediaItems',
                'deleteOrphanedMediaEntries',
                'deleteOrphanedMediaVolumes',
                'deleteOrphanedMediaTitles',
            ],
            ['media_titles', 'media_volumes', 'media_entries', 'media_entry_items', 'media_items'],
            // The fixture's stand-in for LibraryDataPurger. The fixture must not
            // redeclare the real class.
            ['Tests\PHPStan\data\IdentityDelete\SanctionedPurger'],
            [],
            // The fixture's stand-in for MediaIdentityRepository, which rewrites entry links.
            ['Tests\PHPStan\data\IdentityDelete\ChainRepositoryRewritingLinks'],
        );
    }

    public function testFlagsIdentityDeletesOutsideThePurgeAndLeavesTheSanctionedCallerAlone(): void
    {
        $call = 'Call to App\Library\Identity\MediaIdentityPurgeRepository::%s()';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/identity-delete-must-use-purger.php'],
            [
                // Half one. The repository methods, fenced by receiver type.
                [\sprintf(self::MESSAGE, \sprintf($call, 'deleteOrphanedMediaItems')), 29],
                [\sprintf(self::MESSAGE, \sprintf($call, 'deleteOrphanedMediaTitles')), 30],

                // Half two. Raw SQL that never touches those methods: plain, quoted,
                // and interpolated (the spelling every real one in the repository uses).
                [\sprintf(self::MESSAGE, 'Raw `DELETE FROM media_titles`'), 68],
                [\sprintf(self::MESSAGE, 'Raw `DELETE FROM media_items`'), 69],
                [\sprintf(self::MESSAGE, 'Raw `DELETE FROM media_entry_items`'), 74],

                // An SQL owner writes its own identity SQL and is still fenced from the methods.
                [\sprintf(self::MESSAGE, \sprintf($call, 'deleteOrphanedMediaItems')), 143],
            ],
        );
    }
}

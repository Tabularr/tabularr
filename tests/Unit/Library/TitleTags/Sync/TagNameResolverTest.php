<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameIndex;
use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagSyncResolution;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use PHPUnit\Framework\TestCase;

/**
 * The resolution order with former links, the bracketed name, archived tags and Link same-named
 * tags.
 */
final class TagNameResolverTest extends TestCase
{
    private const int SONARR = 1;
    private const int RADARR = 2;

    private TagNameResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new TagNameResolver(new TagNameSmartCaseConverter());
    }

    public function testARenamedTagStillCatchesAnotherConnectionsSameNamedTag(): void
    {
        // Sonarr's dont-encode was renamed Don't Encode here, so only its link remembers it.
        $index = self::index([[7, "Don't Encode"]], [[self::SONARR, 'Sonarr Main', 'dont-encode', 7]]);

        $resolution = $this->resolve($index, 'DONT-encode');

        self::assertSame(TagSyncResolution::LinkedName, $resolution->resolution);
        self::assertSame(7, $resolution->tagId);
        self::assertSame("Don't Encode", $resolution->label);
        self::assertSame('Sonarr Main', $resolution->linkedConnectionName);
    }

    public function testTheOldestLinkOfTheNameWins(): void
    {
        $index = self::index(
            [[7, 'Kids'], [8, 'Kids Other']],
            [[3, 'Plex Main', 'kids', 7], [self::SONARR, 'Sonarr Main', 'Kids', 8]],
        );

        self::assertSame(7, $this->resolve($index, 'kids')->tagId);
    }

    public function testALinkOnTheSameConnectionIsNotAnotherApp(): void
    {
        $index = self::index([[7, 'Anime Here']], [[self::RADARR, 'Radarr Main', 'anime', 7]]);

        $resolution = $this->resolve($index, 'anime');

        self::assertSame(TagSyncResolution::Created, $resolution->resolution);
        self::assertSame('anime', $resolution->label);
    }

    public function testATagHereWithTheLabelIsReusedIgnoringCase(): void
    {
        $index = self::index([[4, 'Anime']], []);

        $resolution = $this->resolve($index, 'ANIME');

        self::assertSame(TagSyncResolution::Label, $resolution->resolution);
        self::assertSame(4, $resolution->tagId);
    }

    /**
     * The label step compares as the tag catalog does, whose unique label key collapses runs of
     * whitespace, while a link's remote name matches only apart from case.
     */
    public function testTheLabelStepCollapsesWhitespaceAndALinkNameDoesNot(): void
    {
        $byLabel = $this->resolve(self::index([[4, 'Kids Shows']], []), 'Kids  Shows');

        self::assertSame(TagSyncResolution::Label, $byLabel->resolution);
        self::assertSame(4, $byLabel->tagId);

        $byLink = $this->resolve(self::index([[7, 'Kids Here']], [[self::SONARR, 'Sonarr Main', 'Kids Shows', 7]]), 'Kids  Shows');

        self::assertSame(TagSyncResolution::Created, $byLink->resolution);
        self::assertNotSame(7, $byLink->tagId);
    }

    public function testSeparatorsAreNotFoldedSoTwoSpellingsStayApart(): void
    {
        $index = self::index([[4, 'waiting_for_subs']], [[self::SONARR, 'Sonarr Main', 'waiting_for_subs', 4]]);

        $resolution = $this->resolve($index, 'waiting-for-subs');

        self::assertSame(TagSyncResolution::Created, $resolution->resolution);
        self::assertSame('waiting-for-subs', $resolution->label);
        self::assertFalse($resolution->nameTaken);
    }

    public function testACleanedLabelAnotherTagHoldsGetsTheConnectionNameInBrackets(): void
    {
        $index = self::index([[4, 'Waiting For Subs']], [[self::SONARR, 'Sonarr Main', 'waiting_for_subs', 4]]);

        $resolution = $this->resolve($index, 'waiting-for-subs', clean: true);

        self::assertSame(TagSyncResolution::Created, $resolution->resolution);
        self::assertSame('Waiting For Subs (Radarr Main)', $resolution->label);
        self::assertTrue($resolution->nameTaken);
        self::assertSame(4, $resolution->takenByTagId);
    }

    public function testABracketedLabelAlreadyTakenGetsANumber(): void
    {
        $index = self::index([[4, 'Kids'], [5, 'Kids (Radarr Main)']], []);

        $resolution = $this->resolve($index, 'kids', link: false);

        self::assertSame('kids (Radarr Main) 2', $resolution->label);
    }

    public function testTurningLinkingOffStopsBothNameStepsUnderS24(): void
    {
        $index = self::index([[4, 'anime'], [7, 'Kids']], [[self::SONARR, 'Sonarr Main', 'kids', 7]]);

        $anime = $this->resolve($index, 'anime', link: false);
        $kids = $this->resolve($index, 'kids', link: false);

        self::assertSame(TagSyncResolution::Created, $anime->resolution);
        self::assertSame('anime (Radarr Main)', $anime->label);
        self::assertSame(TagSyncResolution::Created, $kids->resolution);
        self::assertSame('kids (Radarr Main)', $kids->label);
    }

    public function testATagTheAppDeletedIsRestoredUnderS23(): void
    {
        $index = self::index([[4, 'Anime', true, 'remote_deleted']], []);

        $resolution = $this->resolve($index, 'anime');

        self::assertSame(TagSyncResolution::Label, $resolution->resolution);
        self::assertSame(4, $resolution->tagId);
        self::assertTrue($resolution->restoresTag);
    }

    public function testATagTheUserArchivedRefusesTheRemoteTagUnderS23(): void
    {
        $byLabel = self::index([[4, 'Kids', true, 'user']], []);
        $byLink = self::index([[4, 'Kids', true, null]], [[self::SONARR, 'Sonarr Main', 'kids', 4]]);

        foreach ([$byLabel, $byLink] as $index) {
            $resolution = $this->resolve($index, 'kids');
            self::assertSame(TagSyncSkipReason::ArchivedHere, $resolution->skipReason);
            self::assertSame(4, $resolution->tagId);
            self::assertSame('Kids', $resolution->label);
        }
    }

    /**
     * Cleanup named Radarr's `waiting_for_subs` Waiting For Subs, and the link is gone after an
     * unlink or a remote delete. Its former link still finds the tag, before any other step and
     * whatever the linking switch says.
     */
    public function testAFormerLinkOnThisConnectionFindsATagWhoseLabelDiffers(): void
    {
        foreach ([true, false] as $link) {
            $index = self::index(
                [[4, 'Waiting For Subs'], [5, 'Other']],
                [[self::SONARR, 'Sonarr Main', 'waiting_for_subs', 5]],
                [[self::RADARR, 'Radarr Main', 'waiting_for_subs', 4]],
            );

            $resolution = $this->resolve($index, 'WAITING_FOR_SUBS', $link, clean: true);

            self::assertSame(TagSyncResolution::FormerLink, $resolution->resolution);
            self::assertSame(4, $resolution->tagId);
            self::assertSame('Radarr Main', $resolution->linkedConnectionName);
            self::assertFalse($resolution->restoresTag);
            self::assertNotSame(4, $this->resolve($index, 'waiting_for_subs', $link, clean: true)->tagId, 'a former link is taken once');
        }
    }

    public function testAFormerLinkElsewhereComesAfterALiveLinkAndFollowsTheSwitch(): void
    {
        $index = self::index(
            [[4, 'Dont Encode', true, 'remote_deleted'], [5, 'Kids'], [6, 'Kids Old']],
            [[self::SONARR, 'Sonarr Main', 'kids', 5]],
            [[self::SONARR, 'Sonarr Main', 'dont-encode', 4], [3, 'Plex Main', 'kids', 6]],
        );

        $restored = $this->resolve($index, 'dont-encode', clean: true);
        self::assertSame(TagSyncResolution::FormerLink, $restored->resolution);
        self::assertSame(4, $restored->tagId);
        self::assertSame('Sonarr Main', $restored->linkedConnectionName);
        self::assertTrue($restored->restoresTag);
        self::assertSame(5, $this->resolve($index, 'kids')->tagId, 'a live link wins over a former one');

        $off = self::index([[4, 'Dont Encode']], [], [[self::SONARR, 'Sonarr Main', 'dont-encode', 4]]);
        self::assertSame(TagSyncResolution::Created, $this->resolve($off, 'dont-encode', link: false, clean: true)->resolution);
    }

    public function testAFormerTagTheUserArchivedRefusesTheRemoteTag(): void
    {
        $index = self::index([[4, 'Waiting For Subs', true, 'user']], [], [[self::RADARR, 'Radarr Main', 'waiting_for_subs', 4]]);

        $resolution = $this->resolve($index, 'waiting_for_subs', clean: true);

        self::assertSame(TagSyncSkipReason::ArchivedHere, $resolution->skipReason);
        self::assertSame(4, $resolution->tagId);
    }

    /**
     * The live Sonarr Main carries `-hbo` and `hbo`. Cleanup names the first HBO, and the second
     * must not land on it by label, whichever comes first.
     */
    public function testALinkedTagIsNotReachedByItsLabelInEitherOrder(): void
    {
        $dashFirst = self::index([], []);
        $first = $this->resolve($dashFirst, '-hbo', clean: true);
        $second = $this->resolve($dashFirst, 'hbo', clean: true);
        self::assertSame(['HBO', 'HBO (Radarr Main)'], [$first->label, $second->label]);
        self::assertSame(TagSyncResolution::Created, $second->resolution);

        $plainFirst = self::index([], []);
        $first = $this->resolve($plainFirst, 'hbo', clean: true);
        $second = $this->resolve($plainFirst, '-hbo', clean: true);
        self::assertSame(['HBO', 'HBO (Radarr Main)'], [$first->label, $second->label]);

        $synced = self::index([[4, 'HBO']], [[self::SONARR, 'Sonarr Main', '-hbo', 4]]);
        $later = $this->resolve($synced, 'hbo', clean: true);
        self::assertSame(TagSyncResolution::Created, $later->resolution, 'a tag linked in an earlier sync too');
        self::assertSame(4, $later->takenByTagId);
    }

    public function testATagHereIsReachedByLabelOnlyOnce(): void
    {
        $index = self::index([[4, 'Anime']], []);

        self::assertSame(4, $this->resolve($index, 'anime')->tagId);
        self::assertSame(TagSyncResolution::Created, $this->resolve($index, 'ANIME')->resolution);
    }

    public function testANameThatCannotBeALabelIsRefused(): void
    {
        $index = self::index([], []);

        self::assertSame(TagSyncSkipReason::InvalidName, $this->resolve($index, '---', clean: true)->skipReason);
        self::assertSame(TagSyncSkipReason::InvalidName, $this->resolve($index, str_repeat('x', 81))->skipReason);
        self::assertSame(TagSyncSkipReason::InvalidName, $this->resolve($index, "Caf\xe9")->skipReason);
        self::assertSame(TagSyncSkipReason::InvalidName, $this->resolve($index, "a\x07\xe9")->skipReason);
    }

    /** A label chosen in the preview replaces the cleaned one, and a taken one is bracketed. */
    public function testAChosenLabelNamesTheCreatedTag(): void
    {
        $index = self::index([[7, 'Kids']], []);

        $free = $this->resolver->resolve($index, self::RADARR, 'Radarr Main', 'cutoff-met', true, true, true, true, 'Cutoff');
        $taken = $this->resolver->resolve($index, self::RADARR, 'Radarr Main', 'children', true, true, true, true, 'kids');

        self::assertSame(TagSyncResolution::Created, $free->resolution);
        self::assertSame('Cutoff', $free->label);
        self::assertTrue($index->isTaken('cutoff'));
        self::assertSame('kids (Radarr Main)', $taken->label);
        self::assertTrue($taken->nameTaken);
        self::assertSame(7, $taken->takenByTagId);
    }

    /** A former-link landing prevents a different remote name from taking the tag by label. */
    public function testFormerLinkClaimsItsTagBeforeTheLabelStep(): void
    {
        $index = self::index([[4, 'Anime']], [], [[self::RADARR, 'Radarr Main', 'old-name', 4]]);

        $former = $this->resolve($index, 'old-name');
        $label = $this->resolve($index, 'anime');

        self::assertSame(TagSyncResolution::FormerLink, $former->resolution);
        self::assertSame(4, $former->tagId);
        self::assertSame(TagSyncResolution::Created, $label->resolution);
        self::assertSame('anime (Radarr Main)', $label->label);
    }

    /** Label limits count characters and preserve the maximum accepted length. */
    public function testChosenLabelTrimsWhitespaceAndAcceptsEightyUnicodeCharacters(): void
    {
        $label = str_repeat('é', 80);
        $resolution = $this->resolver->resolve(self::index([], []), self::RADARR, 'Radarr Main', 'remote', false, false, false, false, '  ' . $label . '  ');

        self::assertSame(TagSyncResolution::Created, $resolution->resolution);
        self::assertSame($label, $resolution->label);
        self::assertNull($resolution->skipReason);
        $refused = $this->resolver->resolve(self::index([], []), self::RADARR, 'Radarr Main', 'remote', false, false, false, false, $label . 'é');
        self::assertSame(TagSyncSkipReason::InvalidName, $refused->skipReason);
    }

    private function resolve(TagNameIndex $index, string $name, bool $link = true, bool $clean = false): TagNameResolution
    {
        return $this->resolver->resolve($index, self::RADARR, 'Radarr Main', $name, $link, $clean, $clean, true);
    }

    /**
     * @param list<array{0: int, 1: string, 2?: bool, 3?: ?string}> $tags id, label, archived, archive kind
     * @param list<array{0: int, 1: string, 2: string, 3: int}> $links connection id, connection name, remote name, tag id
     * @param list<array{0: int, 1: string, 2: string, 3: int}> $formerLinks the same fields for removed links
     */
    private static function index(array $tags, array $links, array $formerLinks = []): TagNameIndex
    {
        $rows = static fn(array $link): array => [
            'connection_id' => $link[0],
            'connection_name' => $link[1],
            'remote_name' => $link[2],
            'tag_id' => $link[3],
        ];

        return new TagNameIndex(
            array_map(static fn(array $tag): array => [
                'id' => $tag[0],
                'label' => $tag[1],
                'label_normalized' => mb_strtolower($tag[1]),
                'is_archived' => ($tag[2] ?? false) ? 1 : 0,
                'archive_kind' => $tag[3] ?? null,
            ], $tags),
            array_map($rows, $links),
            array_map($rows, $formerLinks),
        );
    }
}

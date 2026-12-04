<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagSyncChoice;
use PHPUnit\Framework\TestCase;

/** One staged preview choice carries what it was given. */
final class TagSyncChoiceTest extends TestCase
{
    public function testItCarriesTheRemoteKeyAndWhatWasChosen(): void
    {
        $choice = new TagSyncChoice('7', 'Kids', null, true);

        self::assertSame('7', $choice->remoteKey);
        self::assertSame('Kids', $choice->label);
        self::assertNull($choice->tagId);
        self::assertTrue($choice->import);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\TitleAppTagEditorLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins each link's identities, appearance and push direction. */
final class TitleAppTagEditorLinkTest extends TestCase
{
    #[DataProvider('directions')]
    public function testFromRowAndPushDirection(string $direction, int $enabled, bool $pushes): void
    {
        $link = TitleAppTagEditorLink::fromRow(['id' => 1, 'label' => 'Anime', 'color' => 'style-red',
            'mapping_id' => 10, 'connection_id' => 2, 'remote_key' => '33', 'remote_name' => 'anime-remote',
            'direction' => $direction, 'enabled' => $enabled], ['33', 'anime-remote']);
        self::assertSame(
            [10, 2, '33', 'anime-remote', 1, 'Anime', 'style-red', ['33', 'anime-remote']],
            [$link->id, $link->connectionId, $link->remoteKey, $link->remoteName, $link->tag->id, $link->tag->label, $link->tag->color, $link->values],
        );
        self::assertSame($pushes, $link->pushes());
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function directions(): iterable
    {
        yield 'pull' => ['inbound', 1, false];
        yield 'outbound' => ['outbound', 1, true];
        yield 'both ways' => ['bidirectional', 1, true];
        yield 'disabled' => ['bidirectional', 0, false];
    }
}

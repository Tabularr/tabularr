<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\RemoteTagRole;
use PHPUnit\Framework\TestCase;

/** The role values are the stored keys of `mediamanager_tags.roles_json`, in their stored order. */
final class RemoteTagRoleTest extends TestCase
{
    public function testTheStoredKeysAndTheirOrderAreFixed(): void
    {
        self::assertSame(
            ['auto_tag_rule', 'release_profile', 'delay_profile', 'indexer', 'download_client', 'notification', 'import_list'],
            array_map(static fn(RemoteTagRole $role): string => $role->value, RemoteTagRole::cases()),
        );
    }
}

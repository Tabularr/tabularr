<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Only an adapter's own task names a product in its label, per the rule in
 * docs/MEDIA_MANAGERS.md "The role and the adapter". A media server's Update and Sync tasks
 * carry its type, and their handles name that type and no other product.
 */
final class TaskLabelNamesAProductTest extends TestCase
{
    /** @var list<string> */
    private const array PRODUCT_TOKENS = ['arr', 'bazarr', 'emby', 'jellyfin', 'lidarr', 'plex', 'radarr', 'servarr', 'sonarr', 'tdarr'];

    /** Tasks that name the one product they work on, each with its reason. */
    private const array NAMES_ITS_PRODUCT = [
        'set-episode-order-in-plex' => 'It sets the order in Plex alone, and was named for it (2026-11-26).',
    ];

    public function testOnlyAnAdaptersOwnTaskNamesAProduct(): void
    {
        $named = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $products = array_values(array_intersect(explode('-', $definition->handle()), self::PRODUCT_TOKENS));
            $type = $definition->getMediaServerType();
            if ($products !== [] && $products !== [$type] && !isset(self::NAMES_ITS_PRODUCT[$definition->handle()])) {
                $named[] = $definition->handle();
            }
        }

        self::assertSame([], $named);
    }

    public function testEveryMediaServerTaskNamesItsType(): void
    {
        $unnamed = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $type = $definition->getMediaServerType();
            if ($type !== null && !in_array($type, explode('-', $definition->handle()), true)) {
                $unnamed[] = $definition->handle();
            }
        }

        self::assertSame([], $unnamed);
    }
}

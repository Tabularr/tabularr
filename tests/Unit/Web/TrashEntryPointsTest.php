<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;

/**
 * The web UI trashes files only through the Delete dialog, which previews the scope and
 * refuses a post whose selection changed since. The API keeps its own endpoint.
 */
final class TrashEntryPointsTest extends TestCase
{
    public function testOnlyTheDeleteDialogLaunchesATrashFromTheWebUi(): void
    {
        $root = dirname(__DIR__, 3) . '/src/Web/Controllers';
        $launchers = [];
        foreach (glob($root . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (str_contains($source, 'fileTrashLauncher->launch(') || str_contains($source, 'keyFor(DeleteTitle::class)')) {
                $launchers[] = basename($file);
            }
        }

        self::assertSame(['SelectionTrashController.php'], $launchers);
    }

    public function testNoWebRoutePostsATrashButTheDeleteDialog(): void
    {
        $routes = [];
        foreach (glob(dirname(__DIR__, 3) . '/src/Web/Routing/*.php') ?: [] as $file) {
            preg_match_all("~->post\('([^']*/trash)'~", (string) file_get_contents($file), $matches);
            array_push($routes, ...$matches[1]);
        }

        self::assertSame(['/partials/ctx-dialog/trash'], $routes);
    }
}

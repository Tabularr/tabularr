<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;

/** The trash page and both histories submit restores through the shared file action. */
final class RestoreEntryPointsTest extends TestCase
{
    public function testEveryRestoreSurfaceUsesTheSharedFileRoute(): void
    {
        $root = dirname(__DIR__, 3) . '/src/Web';
        $surfaces = [];
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/Views'));
        foreach ($views as $view) {
            if (!$view instanceof \SplFileInfo || !$view->isFile() || $view->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($view->getPathname());
            self::assertIsString($source);
            preg_match_all('~hx-post="(/ui/files/[^"\r\n]+/restore)"~', $source, $matches);
            foreach ($matches[1] as $route) {
                self::assertMatchesRegularExpression('~^/ui/files/<\?=.*\?>/restore$~', $route);
                $surfaces[] = $view->getBasename();
            }
        }
        sort($surfaces);
        self::assertSame(['history-file-table.php', 'task-monitor-row.php', 'trash-table.php'], $surfaces);
        $routes = file_get_contents($root . '/Routing/FileRoutes.php');
        self::assertIsString($routes);
        self::assertStringContainsString("\$router->post('/ui/files/{mediaFileId}/restore', fn(Request \$request): Response => \$actionsController->restore(\$request));", $routes);
    }
}

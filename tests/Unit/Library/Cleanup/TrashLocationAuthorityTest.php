<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Keeps destination decisions in the trash resolver and configuration readers. */
final class TrashLocationAuthorityTest extends TestCase
{
    public function testOnlyAuthorizedReadersAccessTheConfiguredTrashRoot(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $allowed = [
            'Config/Config.php', 'Core/Files/AppDirectories.php',
            'Library/Cleanup/TrashLocations.php', 'Web/Controllers/SettingsTrashController.php',
        ];
        $files = 0;
        $offenders = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $files++;
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source);
            if (!in_array($relative, $allowed, true) && $this->readsConfiguredRoot($source)) {
                $offenders[] = $relative;
            }
        }
        self::assertGreaterThan(1000, $files);
        self::assertTrue($this->readsConfiguredRoot('<?php $config->getTrashDir();'));
        self::assertSame([], $offenders);
    }

    private function readsConfiguredRoot(string $source): bool
    {
        return preg_match('/(?:->|::)\s*getTrashDir\s*\(/', $source) === 1;
    }
}

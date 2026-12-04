<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Confirm;

use App\Web\Confirm\Consequence;
use PHPUnit\Framework\TestCase;

/** Every list of confirm lines reaches its dialog, and every declared consequence is held by a test that runs its action. */
final class ConfirmLinesDeclarationTest extends TestCase
{
    public function testEachNameTheBrowserReadsIsDeclaredByAPageAndEachDeclaredNameIsRead(): void
    {
        $read = [];
        foreach (self::files('web/assets/js/app', 'js') as $source) {
            preg_match_all('/\bconfirmLines\(([^)]*)\)/', $source, $calls);
            foreach ($calls[1] as $arguments) {
                preg_match_all('/"(\w+)"/', $arguments, $names);
                array_push($read, ...$names[1]);
            }
        }
        $declared = [];
        foreach (self::files('src/Web/Views', 'php') as $source) {
            preg_match_all("/'(\w+)' => ConfirmLines::of\(/", $source, $names);
            array_push($declared, ...$names[1]);
        }

        self::assertNotSame([], $read);
        self::assertSame(self::sorted($declared), self::sorted($read));
    }

    public function testEachConsequenceIsHeldByATestThatRunsItsAction(): void
    {
        $tests = implode("\n", array_filter(
            self::files('tests/Integration/Web/Confirm', 'php'),
            static fn(string $source): bool => str_contains($source, 'assertConfirmListsTheWrites('),
        ));
        $enums = [];
        foreach (self::files('src/Web/Confirm', 'php') as $path => $source) {
            $class = 'App\\Web\\Confirm\\' . basename($path, '.php');
            if (enum_exists($class) && is_subclass_of($class, Consequence::class)) {
                $enums[] = $class;
                self::assertStringContainsString('use ' . $class . ';', $tests, $class . ' is declared and no test runs its action.');
            }
        }

        self::assertGreaterThanOrEqual(2, count($enums));
    }

    /** @return array<string, string> source by path */
    private static function files(string $folder, string $extension): array
    {
        $sources = [];
        $root = dirname(__DIR__, 4) . '/' . $folder;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === $extension) {
                $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $sources;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }
}

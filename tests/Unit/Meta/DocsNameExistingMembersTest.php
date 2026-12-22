<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use Tests\Support\Docs\DocsTree;

/**
 * Every method and test a topic doc names as `Class::method()` is one the class has, so a doc never
 * sends a developer to code that was renamed or removed.
 *
 * A name is checked when a PHP file of the repository is named after the class. A class of PHP or of
 * a library is left alone, and so is a pattern, such as `Config::setting*()`.
 */
final class DocsNameExistingMembersTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /**
     * Members a doc names although no class file declares them, each with the reason.
     *
     * @var array<string, string>
     */
    private const array NOT_DECLARED = [
        'MediaKind::cases' => 'PHP gives every enum cases().',
    ];

    /** @var array<string, list<string>>|null the PHP files by the class they are named after */
    private static ?array $files = null;

    public function testEveryMethodATopicDocNamesIsOneItsClassHas(): void
    {
        $missing = [];
        $checked = 0;
        foreach ((new DocsTree(self::ROOT))->topicDocs() as $path) {
            $text = (string) file_get_contents(self::ROOT . '/' . $path);
            preg_match_all('/`(?:\w+\\\\)*([A-Z]\w+)::(\w+)(\([^`*]*\))?`/', $text, $named, PREG_SET_ORDER);
            foreach ($named as $name) {
                [$class, $member] = [$name[1], $name[2]];
                $isMember = isset($name[3]) || str_starts_with($member, 'test');
                if (!$isMember || !isset(self::files()[$class]) || isset(self::NOT_DECLARED[$class . '::' . $member])) {
                    continue;
                }
                $checked++;
                if (!self::declares($class, $member, 0)) {
                    $missing[] = $path . ': ' . $class . '::' . $member . '()';
                }
            }
        }

        self::assertGreaterThan(500, $checked, 'The docs named almost no method, so the scan read nothing.');
        self::assertSame([], array_values(array_unique($missing)), 'These docs name a method its class does not have.');
    }

    /** Whether the class, or a class, an interface, or a trait it takes from, declares the method. */
    private static function declares(string $class, string $member, int $depth): bool
    {
        foreach (self::files()[$class] ?? [] as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match('/function\s+&?' . $member . '\s*\(/', $code) === 1) {
                return true;
            }
            preg_match_all('/(?:\b(?:extends|implements)|^\s+use)\s+([\w\\\\,\s]+?)\s*(?=[{;]|\bimplements\b)/m', $code, $taken);
            foreach (preg_split('/[,\s]+/', implode(',', $taken[1])) ?: [] as $parent) {
                $parent = substr($parent, (int) strrpos('\\' . $parent, '\\'));
                if ($depth < 5 && $parent !== $class && isset(self::files()[$parent]) && self::declares($parent, $member, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, list<string>> */
    private static function files(): array
    {
        if (self::$files === null) {
            self::$files = [];
            foreach (['src', 'tests', 'tools', 'bin', 'site/src', 'presets/src', 'feedback/src'] as $folder) {
                $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
                foreach ($walk as $file) {
                    if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                        self::$files[$file->getBasename('.php')][] = $file->getPathname();
                    }
                }
            }
        }

        return self::$files;
    }
}

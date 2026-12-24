<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Tests\Support\Web\ViewEchoScanner;

/**
 * The small lists {@see ViewEchoScanner} trusts, pinned to the code they describe.
 *
 * The scanner proves an echo safe by construction everywhere it can. Two places it cannot,
 * because a view holds `$dateFormatter` and not its class name, and reading a whole
 * presenter would make the checker a taint analyzer:
 *
 *  - `ESCAPED_MARKUP_MEMBERS`. Member NAMES whose one declaration builds markup and
 *    escapes every variable part of it;
 *  - `ESCAPING_STATIC_CALLS`. `Class::method` pairs that run `htmlspecialchars()` over
 *    what they are given.
 *  - `MARKUP_ARGUMENT_STATIC_CALLS`. `Class::method` pairs that escape everything but
 *    their first argument, which the scanner classifies in the call's place.
 *
 * Matching a bare name is the risk. `eventHtml` is safe because `DateFormatter::eventHtml()`
 * is safe and is the only `eventHtml()` in the application; the day somebody writes a
 * second one on another class, every view that echoes it is silently trusted. So each name
 * is asserted to be declared EXACTLY ONCE, in the class the list names. Which is also what
 * caught `wrapperAttributes` being declared twice, and is why the hint's copy is now
 * `wrapperAttributesHtml`.
 *
 * This does not re-derive that the bodies escape; a human read them and the list says which
 * ones. It fails when the thing that was read stops being the thing that is matched.
 */
final class ViewEchoScannerTrustedMembersTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../../src';

    /** @return array<string, class-string> */
    private static function constant(string $name): array
    {
        /** @var array<string, class-string> $value */
        $value = (new ReflectionClass(ViewEchoScanner::class))->getConstant($name);

        return $value;
    }

    public function testEveryTrustedMemberIsDeclaredOnTheClassTheListNames(): void
    {
        foreach (self::constant('ESCAPED_MARKUP_MEMBERS') as $member => $class) {
            self::assertTrue(
                class_exists($class) || enum_exists($class),
                sprintf('%s is listed for %s, which does not exist', $member, $class),
            );

            $reflection = new ReflectionClass($class);
            self::assertTrue(
                $reflection->hasMethod($member) || $reflection->hasProperty($member),
                sprintf('%s declares no %s', $class, $member),
            );
        }
    }

    public function testNoOtherClassDeclaresATrustedMemberName(): void
    {
        foreach (self::constant('ESCAPED_MARKUP_MEMBERS') as $member => $class) {
            $expected = self::fileFor($class);
            $found    = self::filesDeclaring($member);

            self::assertSame(
                [$expected],
                $found,
                sprintf(
                    "`%s` is trusted by NAME, so it has to have exactly one declaration.\n"
                    . "Expected only %s; found: %s\n"
                    . 'Either rename the new one, or read it and decide whether it belongs in the list too.',
                    $member,
                    $expected,
                    implode(', ', $found),
                ),
            );
        }
    }

    public function testEveryEscapingStaticCallResolvesToItsClass(): void
    {
        foreach (self::constant('ESCAPING_STATIC_CALLS') + self::constant('MARKUP_ARGUMENT_STATIC_CALLS') as $call => $class) {
            [$short, $method] = explode('::', $call, 2);

            self::assertTrue(class_exists($class), sprintf('%s is listed for %s, which does not exist', $call, $class));

            $reflection = new ReflectionClass($class);
            self::assertSame(
                $short,
                $reflection->getShortName(),
                sprintf('%s is matched by its short name, which is not %s', $class, $short),
            );
            self::assertTrue($reflection->hasMethod($method), sprintf('%s declares no %s()', $class, $method));
            self::assertTrue(
                $reflection->getMethod($method)->isStatic(),
                sprintf('%s::%s() is matched as a static call but is not one', $class, $method),
            );
        }
    }

    /**
     * A view writes `SettingsUnitChip::html(...)`, so the scanner matches the SHORT name.
     * Two classes with that short name in different namespaces would be indistinguishable.
     */
    public function testNoTwoClassesShareAnEscapingStaticCallShortName(): void
    {
        foreach (self::constant('ESCAPING_STATIC_CALLS') + self::constant('MARKUP_ARGUMENT_STATIC_CALLS') as $call => $class) {
            [$short] = explode('::', $call, 2);
            $found   = self::filesDeclaringClass($short);

            self::assertSame(
                [self::fileFor($class)],
                $found,
                sprintf('`%s` is matched by short name; found more than one: %s', $short, implode(', ', $found)),
            );
        }
    }

    /** @return list<string> repository-relative paths */
    private static function filesDeclaring(string $member): array
    {
        $method   = '/\bfunction\s+' . preg_quote($member, '/') . '\s*\(/';
        $property = '/\bpublic\s+(?:readonly\s+)?[\\\\\w|?]+\s+\$' . preg_quote($member, '/') . '\b/';

        return self::filesMatching([$method, $property]);
    }

    /** @return list<string> repository-relative paths */
    private static function filesDeclaringClass(string $short): array
    {
        return self::filesMatching(['/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|enum|interface|trait)\s+'
            . preg_quote($short, '/') . '\b/m']);
    }

    /**
     * @param  list<string> $patterns
     * @return list<string>
     */
    private static function filesMatching(array $patterns): array
    {
        $found = [];
        foreach (self::sources() as $path => $code) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $found[] = $path;

                    break;
                }
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Every PHP file of the app by its repository-relative path, read once in a process, because
     * each trusted name is looked for in all of them.
     *
     * @return array<string, string>
     */
    private static function sources(): array
    {
        /** @var array<string, string> $sources */
        static $sources = [];
        if ($sources !== []) {
            return $sources;
        }

        /** @var iterable<SplFileInfo> $it */
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::APP_DIR, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $sources[self::relative($file->getPathname())] = (string) file_get_contents($file->getPathname());
        }
        self::assertGreaterThan(1000, count($sources));

        return $sources;
    }

    /** @param class-string $class */
    private static function fileFor(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();

        return self::relative($file === false ? '' : $file);
    }

    private static function relative(string $path): string
    {
        $root = (string) realpath(self::APP_DIR . '/..');
        $real = realpath($path);
        $abs  = $real === false ? $path : $real;

        return str_replace(chr(92), '/', substr($abs, strlen($root) + 1));
    }
}

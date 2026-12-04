<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\HostPlatformMustBeAskedRule;

/**
 * @extends RuleTestCase<HostPlatformMustBeAskedRule>
 */
final class HostPlatformMustBeAskedRuleTest extends RuleTestCase
{
    private const string SUFFIX = ' HostPlatform is the one place a platform such as macOS is decided. '
        . 'See CODING_STANDARDS.md "The host platform".';

    private ?HostPlatformMustBeAskedRule $rule = null;

    protected function getRule(): Rule
    {
        return $this->rule ?? new HostPlatformMustBeAskedRule(
            ['tests/PHPStan/data/host-platform'],
            'App\Fixture\HostPlatform\Authority',
        );
    }

    public function testFlagsEveryWayOfReadingTheOperatingSystem(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/host-platform/reads-the-host.php'],
            [
                [self::message('PHP_OS_FAMILY'), 11],
                [self::message('PHP_OS'), 16],
                [self::message('it from DIRECTORY_SEPARATOR'), 21],
                [self::message('it from DIRECTORY_SEPARATOR'), 26],
                [self::message('it from DIRECTORY_SEPARATOR'), 31],
                [self::message('it from DIRECTORY_SEPARATOR'), 31],
                [self::message('PHP_OS_FAMILY'), 55],
            ],
        );
    }

    public function testLeavesCodeOutsideTheCheckedDirectoriesAlone(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/host-platform-outside-app.php'],
            [],
        );
    }

    /**
     * The default directories reach the real `src/`, which a scope that matched nothing
     * would pass every other case here while checking no file at all. The authority is
     * renamed so the enum's own read is reported.
     */
    public function testTheDefaultScopeCoversTheRealAppDirectory(): void
    {
        $this->rule = new HostPlatformMustBeAskedRule(authority: 'App\Fixture\HostPlatform\NotTheEnum');

        $errors = $this->gatherAnalyserErrors([__DIR__ . '/../../../src/Core/Platform/HostPlatform.php']);

        self::assertNotSame([], $errors);
        foreach ($errors as $error) {
            self::assertSame(self::message('PHP_OS_FAMILY'), $error->getMessage());
        }
    }

    public function testTheEnumItselfReadsTheHost(): void
    {
        $this->rule = new HostPlatformMustBeAskedRule();

        $this->analyse([__DIR__ . '/../../../src/Core/Platform/HostPlatform.php'], []);
    }

    private static function message(string $read): string
    {
        return 'Ask HostPlatform::current() which operating system this is instead of reading '
            . $read . '.' . self::SUFFIX;
    }
}

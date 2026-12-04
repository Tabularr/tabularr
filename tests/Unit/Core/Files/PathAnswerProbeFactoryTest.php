<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PathAnswerChild;
use App\Core\Files\PathAnswerProbeFactory;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each platform gets the child it can run, and a machine with nothing to run asks in process.
 *
 * Both platforms are pinned from either one. The Windows child asks only shares, which is how
 * the two are told apart here.
 */
final class PathAnswerProbeFactoryTest extends TestCase
{
    public function testWindowsAsksThroughItsOwnPhpCliAndOnlyAboutShares(): void
    {
        $child = PathAnswerProbeFactory::childFor(true, ['C:/Program Files/Tabularr/runtime/frankenphp/php.exe'], static fn(): bool => true);

        self::assertInstanceOf(PathAnswerChild::class, $child);
        self::assertTrue($child->asks('//nas/media/Movies'));
        self::assertTrue($child->asks('\\\\nas\\media\\Movies'));
        self::assertFalse($child->asks('C:/media/Movies'));
    }

    /** @return array<string, array{list<string>, bool}> */
    public static function windowsHostsWithNoChild(): array
    {
        return [
            'a PHP CLI file that is not there' => [['C:/runtime/php.exe'], false],
            'a bare php off PATH' => [['php'], true],
            'frankenphp php-cli' => [['C:/runtime/frankenphp.exe', 'php-cli'], true],
        ];
    }

    /** @param list<string> $php */
    #[DataProvider('windowsHostsWithNoChild')]
    public function testWindowsWithNoUsablePhpCliAsksInProcess(array $php, bool $exists): void
    {
        self::assertNull(PathAnswerProbeFactory::childFor(true, $php, static fn(): bool => $exists));
    }

    public function testPosixAsksThroughTheShellAboutEveryPath(): void
    {
        $child = PathAnswerProbeFactory::childFor(false, [], static fn(string $path): bool => $path === '/bin/sh');

        self::assertInstanceOf(PathAnswerChild::class, $child);
        self::assertTrue($child->asks('/srv/library/media/Movies'));
        self::assertTrue($child->asks('//nas/media/Movies'));
    }

    /**
     * A host with bash asks under bash, because only bash closes every descriptor the child
     * inherited. A bash that is not there falls back to the shell.
     */
    public function testPosixAsksUnderBashWhereItHasBash(): void
    {
        $bash = PathAnswerProbeFactory::childFor(false, [], static fn(): bool => true, '/usr/bin/bash');
        $noBash = PathAnswerProbeFactory::childFor(false, [], static fn(string $path): bool => $path === '/bin/sh', '/usr/bin/bash');

        self::assertSame('/usr/bin/bash', self::shellOf($bash));
        self::assertSame('/bin/sh', self::shellOf($noBash));
    }

    /**
     * The question about a library path's server is asked under the same shell, and a Windows
     * host asks its own question, because its child already tells a silent SMB server.
     */
    public function testTheServerQuestionPicksItsShellAsEveryQuestionDoes(): void
    {
        $bash = PathAnswerProbeFactory::childFor(false, [], static fn(): bool => true, '/usr/bin/bash', PathAnswerChild::POSIX_SERVER_SCRIPT);
        $shell = PathAnswerProbeFactory::childFor(false, [], static fn(string $path): bool => $path === '/bin/sh', '/usr/bin/bash', PathAnswerChild::POSIX_SERVER_SCRIPT);
        $windows = PathAnswerProbeFactory::childFor(true, ['C:/php/php.exe'], static fn(): bool => true, '', PathAnswerChild::POSIX_SERVER_SCRIPT);

        self::assertSame('/usr/bin/bash', self::shellOf($bash));
        self::assertStringEndsWith(PathAnswerChild::POSIX_SERVER_SCRIPT, self::scriptOf($bash));
        self::assertSame('/bin/sh', self::shellOf($shell));
        self::assertStringEndsWith(PathAnswerChild::POSIX_SERVER_SCRIPT, self::scriptOf($shell));
        self::assertStringNotContainsString('df -P', (string) json_encode(self::prefixOf($windows)));
    }

    /**
     * The stall duty asks a Linux folder and then its server, because an SMB client answers the
     * folder from its cache while its server is silent. A Mac and Windows ask as they do today.
     */
    public function testTheStallDutyAsksTheServerTooOnLinuxOnly(): void
    {
        self::assertSame(PathAnswerChild::POSIX_FOLDER_AND_SERVER_SCRIPT, PathAnswerProbeFactory::stallScriptFor(HostPlatform::Linux));
        self::assertNull(PathAnswerProbeFactory::stallScriptFor(HostPlatform::MacOs));
        self::assertNull(PathAnswerProbeFactory::stallScriptFor(HostPlatform::Windows));
        self::assertStringStartsWith('for p do test -d "$p" && true < "$p";', PathAnswerChild::POSIX_FOLDER_AND_SERVER_SCRIPT);
        self::assertStringContainsString('/dev/tcp/', PathAnswerChild::POSIX_FOLDER_AND_SERVER_SCRIPT);
    }

    public function testPosixWithNoShellAsksInProcess(): void
    {
        self::assertNull(PathAnswerProbeFactory::childFor(false, [], static fn(): bool => false));
    }

    private static function scriptOf(?PathAnswerChild $child): string
    {
        $script = self::prefixOf($child)[2] ?? null;
        self::assertIsString($script);

        return $script;
    }

    /** @return array<mixed> */
    private static function prefixOf(?PathAnswerChild $child): array
    {
        self::assertInstanceOf(PathAnswerChild::class, $child);
        $prefix = (new \ReflectionProperty(PathAnswerChild::class, 'prefix'))->getValue($child);
        self::assertIsArray($prefix);

        return $prefix;
    }

    private static function shellOf(?PathAnswerChild $child): mixed
    {
        self::assertInstanceOf(PathAnswerChild::class, $child);
        $prefix = (new \ReflectionProperty(PathAnswerChild::class, 'prefix'))->getValue($child);
        self::assertIsArray($prefix);

        return $prefix[0] ?? null;
    }
}

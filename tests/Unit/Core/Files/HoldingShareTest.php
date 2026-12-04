<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\HoldingShare;
use App\Core\Files\MountTable;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The share that holds a path is named as a person finds it, and it is asked whether it answers
 * only when the path is on a share.
 */
final class HoldingShareTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The drive type `GetDriveTypeW` gives a mapped network drive. */
    private const int DRIVE_REMOTE = 4;

    /** The drive type `GetDriveTypeW` gives a fixed disk. */
    private const int DRIVE_FIXED = 3;

    /** @var list<array<int|string, mixed>> */
    private array $asked = [];

    private string $mounts = '';

    protected function setUp(): void
    {
        $this->mounts = $this->createTemporaryDirectory('holding-share') . '/mounts';
        file_put_contents($this->mounts, "/dev/sda1 / ext4 rw 0 0\n//nas/media /mnt/smb cifs rw 0 0\nnas:/export /mnt/nfs nfs4 rw 0 0\n");
    }

    /** @return iterable<string, array{string, HostPlatform, string}> */
    public static function namedShares(): iterable
    {
        yield 'a UNC path on Windows, in its own letter case' => ['//NAS/Media/Shows/Show', HostPlatform::Windows, '//NAS/Media'];
        yield 'a UNC path with backslashes' => ['\\\\nas\\media\\Shows', HostPlatform::Windows, '//nas/media'];
        yield 'a mapped drive' => ['z:/Shows/Show', HostPlatform::Windows, 'Z:'];
        yield 'a local drive' => ['C:/Media/Shows', HostPlatform::Windows, ''];
        yield 'a CIFS mount on Linux' => ['/mnt/smb/Shows/Show', HostPlatform::Linux, '/mnt/smb'];
        yield 'an NFS mount on Linux' => ['/mnt/nfs/Shows', HostPlatform::Linux, '/mnt/nfs'];
        yield 'a local disk on Linux' => ['/srv/local/TV', HostPlatform::Linux, ''];
        yield 'no path' => ['', HostPlatform::Linux, ''];
    }

    #[DataProvider('namedShares')]
    public function testTheShareIsNamedAsAPersonFindsIt(string $path, HostPlatform $platform, string $expected): void
    {
        self::assertSame($expected, $this->share($platform, answers: true)->nameOf($path));
    }

    public function testAShareWhoseRootIsSilentDoesNotAnswer(): void
    {
        self::assertSame('/mnt/smb', $this->share(HostPlatform::Linux, answers: false)->notAnswering('/mnt/smb/Shows/Show'));
        self::assertSame([['/mnt/smb']], $this->asked);
    }

    /** Windows answers at once for a share whose server refuses the connection, and the root does not open. */
    public function testAShareWhoseRootAnswersButDoesNotOpenDoesNotAnswer(): void
    {
        self::assertSame('//nas/media', $this->share(HostPlatform::Windows, answers: true, opens: false)->notAnswering('//nas/media/Shows'));
    }

    public function testAShareWhoseRootOpensAnswers(): void
    {
        self::assertSame('', $this->share(HostPlatform::Linux, answers: true)->notAnswering('/mnt/nfs/Shows'));
    }

    /** A drive letter is asked with its root folder, because `Z:` alone names the drive's current folder. */
    public function testAMappedDriveIsAskedAtItsRootFolder(): void
    {
        self::assertSame('Z:', $this->share(HostPlatform::Windows, answers: false)->notAnswering('Z:/Shows'));
        self::assertSame([['Z:/']], $this->asked);
    }

    /** A child that did not start says nothing about the share, so it is not called silent. */
    public function testAProbeThatDidNotStartSaysNothing(): void
    {
        self::assertSame('', $this->share(HostPlatform::Linux, answers: null)->notAnswering('/mnt/smb/Shows'));
    }

    /** A local path is never asked, because only a share goes silent this way. */
    public function testALocalPathIsNeverAsked(): void
    {
        self::assertSame('', $this->share(HostPlatform::Linux, answers: false)->notAnswering('/srv/local/TV'));
        self::assertSame([], $this->asked);
    }

    /** @param ?bool $answers Whether the root answers, or null for a child that did not start. */
    private function share(HostPlatform $platform, ?bool $answers, bool $opens = true): HoldingShare
    {
        $table = new MountTable($this->mounts);
        /** @param list<string> $paths */
        $record = function (array $paths): void {
            $this->asked[] = $paths;
        };
        $probe = new class ($answers, $record) implements PathAnswerProbe {
            /** @param \Closure(list<string>): void $record */
            public function __construct(private readonly ?bool $answers, private readonly \Closure $record) {}

            public function await(array $paths, float $patienceSeconds, \Closure $onSilence, float $startSeconds = SettingsRegistry::CHILD_START_SECONDS): PathAnswers
            {
                ($this->record)($paths);

                return match ($this->answers) {
                    true => PathAnswers::answered(),
                    false => PathAnswers::silent($paths),
                    null => PathAnswers::notStarted($paths),
                };
            }
        };
        $driveType = static fn(string $root): int => strtoupper($root[0]) === 'Z' ? self::DRIVE_REMOTE : self::DRIVE_FIXED;

        return new HoldingShare(
            new NetworkShareLookup($table, $platform, $driveType),
            $table,
            $platform,
            static fn(): PathAnswerProbe => $probe,
            static fn(string $root): bool => $opens,
        );
    }
}

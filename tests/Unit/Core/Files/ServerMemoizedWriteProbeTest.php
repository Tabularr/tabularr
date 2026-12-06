<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Loading\DirectoryValidator;
use App\Core\Files\ServerMemoizedWriteProbe;
use App\Core\Files\WriteProbeResult;
use App\Core\Lifecycle\ServerProcessMemo;
use App\Core\Platform\WindowsVersion;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Under `php -S`, every request boots, so the write probes of the app's folders and the session
 * folder, and the read of the Windows version, ran on every request and cost about a second a page
 * on Windows. A server now asks each of them until it has an answer that holds and keeps it for its
 * later requests, as a FrankenPHP worker keeps them for its life. These tests fail when a request
 * pays for them again.
 */
final class ServerMemoizedWriteProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    public function testALaterRequestOfTheServerWritesNoProbeFile(): void
    {
        $folder = $this->createTemporaryDirectory('probe');
        $memoFile = $this->createTemporaryDirectory('memo') . '/1-8841.json';
        $writes = 0;

        foreach ([1, 2, 3] as $request) {
            $result = self::counting(new ServerProcessMemo('cli-server', $memoFile), $writes)->probe($folder, requireOwnership: true);
            self::assertTrue($result->isWritable(), 'request ' . $request);
        }

        self::assertSame(1, $writes, 'Only the first request of the server writes into the folder.');
    }

    public function testAFolderThatRefusesIsAskedAgainOnTheNextRequest(): void
    {
        $memoFile = $this->createTemporaryDirectory('memo') . '/1-8841.json';
        $missing = $this->createTemporaryDirectory('probe') . '/missing';
        $writes = 0;

        foreach ([1, 2] as $request) {
            self::assertFalse(self::counting(new ServerProcessMemo('cli-server', $memoFile), $writes)->probe($missing)->isWritable());
        }

        self::assertSame(2, $writes);
    }

    public function testEveryOtherProcessWritesEveryTime(): void
    {
        $folder = $this->createTemporaryDirectory('probe');
        $memoFile = $this->createTemporaryDirectory('memo') . '/1-0.json';
        $writes = 0;

        foreach (['frankenphp', 'frankenphp'] as $sapi) {
            self::assertTrue(self::counting(new ServerProcessMemo($sapi, $memoFile), $writes)->probe($folder)->isWritable());
        }

        self::assertSame(2, $writes);
    }

    public function testALaterRequestOfTheServerDoesNotAskWindowsForItsVersion(): void
    {
        $memoFile = $this->createTemporaryDirectory('memo') . '/1-8841.json';
        $reads = 0;
        $read = static function () use (&$reads): WindowsVersion {
            $reads++;

            return new WindowsVersion('Windows 11 Pro', '24H2', 26100, 2314);
        };

        $first = WindowsVersion::readKept(new ServerProcessMemo('cli-server', $memoFile), $read);
        $second = WindowsVersion::readKept(new ServerProcessMemo('cli-server', $memoFile), $read);

        self::assertSame(1, $reads);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame('Windows 11 Pro, version 24H2, build 26100.2314', $second->label());
        self::assertSame($first->label(), $second->label());
    }

    public function testAWindowsVersionThatCouldNotBeReadIsAskedAgain(): void
    {
        $memoFile = $this->createTemporaryDirectory('memo') . '/1-8841.json';
        $reads = 0;
        $read = static function () use (&$reads): ?WindowsVersion {
            $reads++;

            return null;
        };

        WindowsVersion::readKept(new ServerProcessMemo('cli-server', $memoFile), $read);
        WindowsVersion::readKept(new ServerProcessMemo('cli-server', $memoFile), $read);

        self::assertSame(2, $reads);
    }

    /**
     * The boot's own probes are the kept ones: the directory validator's by default, and the web
     * kernel's session folder probe, so a change that goes back to a plain probe fails here.
     */
    public function testTheBootProbesAreTheKeptOnes(): void
    {
        $validator = new \ReflectionProperty(DirectoryValidator::class, 'directoryWriteProbe');
        self::assertInstanceOf(ServerMemoizedWriteProbe::class, $validator->getValue(new DirectoryValidator()));

        $kernel = (string) file_get_contents(__DIR__ . '/../../../../src/Web/WebKernel.php');
        self::assertStringNotContainsString('new DirectoryWriteProbe(', $kernel);
        self::assertStringContainsString('new ServerMemoizedWriteProbe()', $kernel);

        $windows = (string) file_get_contents(__DIR__ . '/../../../../src/Core/Platform/WindowsVersion.php');
        self::assertMatchesRegularExpression('/function ofThisComputer\(\).*?self::readKept\(ServerProcessMemo::forThisProcess\(\)/s', $windows);
    }

    /** @param int $writes counts each probe that writes into the folder */
    private static function counting(ServerProcessMemo $memo, int &$writes): ServerMemoizedWriteProbe
    {
        return new class ($memo, $writes) extends ServerMemoizedWriteProbe {
            /** @var int */
            private $writes;

            public function __construct(ServerProcessMemo $memo, int &$writes)
            {
                parent::__construct($memo);
                $this->writes = &$writes;
            }

            protected function probeByWriting(string $directory, bool $requireOwnership): WriteProbeResult
            {
                $this->writes++;

                return parent::probeByWriting($directory, $requireOwnership);
            }
        };
    }
}

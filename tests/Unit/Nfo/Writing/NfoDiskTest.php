<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Writing;

use App\Config\Config;
use App\Core\Files\NfoWriteGate;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Nfo\Scan\NfoRole;
use App\Nfo\Writing\NfoDisk;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoTarget;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\NfoWriteGates;
use Tests\Support\FileTransferFactory;
use Tests\Support\FixedInstallationId;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Windows client of a Samba share whose server changed a file itself keeps answering the old bytes
 * while the file's size is already the new one. Such a read is no reading of the file. While Allow
 * Tabularr to Write NFO Files is off, nothing is written and nothing is copied to the trash.
 */
final class NfoDiskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        StaleShareStream::$bytes = '<movie><title>Old</title></movie>';
        StaleShareStream::$size = strlen(StaleShareStream::$bytes);
        stream_wrapper_register('stalenfo', StaleShareStream::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister('stalenfo');
    }

    public function testBytesOfAnotherSizeThanTheFileAreNoReading(): void
    {
        StaleShareStream::$size = 12;

        $read = $this->disk()->read('stalenfo://share/movie.nfo');

        self::assertTrue($read->isFailure());
        self::assertStringContainsString('changed while it was read', $read->getMessage());
    }

    public function testBytesOfTheFilesSizeAreRead(): void
    {
        $read = $this->disk()->read('stalenfo://share/movie.nfo');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(StaleShareStream::$bytes, $read->getValue()->bytes);
    }

    /**
     * A plan to replace or fill a file writes nothing and copies nothing to the trash while the switch is
     * off, because the gate is asked before the copy.
     */
    public function testAPlanIsRefusedBeforeItsCopyWhileTheSwitchIsOff(): void
    {
        $root = $this->createTemporaryDirectory('nfo-disk-switch');
        $trash = $root . '/trash';
        mkdir($trash);
        $path = $root . '/movie.nfo';
        file_put_contents($path, '<movie><title>Theirs</title></movie>');
        $found = hash('xxh128', '<movie><title>Theirs</title></movie>', true);

        foreach ([NfoPlanKind::Replace, NfoPlanKind::Fill, NfoPlanKind::Change] as $kind) {
            $plan = new NfoPlan($kind, new NfoTarget($path, NfoRole::Movie, 1, $root), bytes: '<movie><title>Ours</title></movie>', foundHash: $found);
            $written = $this->disk(NfoWriteGates::off(), $trash)->write($plan);

            self::assertTrue($written->isFailure(), $kind->name);
            self::assertStringContainsString(NfoWriteGate::BECAUSE, $written->getMessage());
        }
        $created = $this->disk(NfoWriteGates::off(), $trash)->write(new NfoPlan(NfoPlanKind::Create, new NfoTarget($root . '/tvshow.nfo', NfoRole::Series, 1, $root), bytes: '<tvshow/>'));

        self::assertTrue($created->isFailure());
        self::assertFileDoesNotExist($root . '/tvshow.nfo');
        self::assertSame('<movie><title>Theirs</title></movie>', file_get_contents($path));
        self::assertSame([], array_values(array_diff(scandir($trash) ?: [], ['.', '..'])), 'Nothing was copied to the trash.');
    }

    public function testTheSamePlanIsWrittenWhileTheSwitchIsOn(): void
    {
        $root = $this->createTemporaryDirectory('nfo-disk-switch');
        $trash = $root . '/trash';
        mkdir($trash);
        $path = $root . '/movie.nfo';
        file_put_contents($path, '<movie><title>Theirs</title></movie>');
        $plan = new NfoPlan(NfoPlanKind::Replace, new NfoTarget($path, NfoRole::Movie, 1, $root), bytes: '<movie><title>Ours</title></movie>', foundHash: hash('xxh128', '<movie><title>Theirs</title></movie>', true));

        $written = $this->disk(NfoWriteGates::on(), $trash)->write($plan);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame('<movie><title>Ours</title></movie>', file_get_contents($path));
    }

    /**
     * The copy of the NFO file a write replaces asks the trash disk for its room, as every output
     * asks, so a trash disk without it copies nothing and the file stays as it was.
     */
    public function testAFullTrashDiskRefusesTheCopyAndTheFileStays(): void
    {
        $root = $this->createTemporaryDirectory('nfo-disk-full');
        $trash = $root . '/trash';
        mkdir($trash);
        $path = $root . '/movie.nfo';
        file_put_contents($path, '<movie><title>Theirs</title></movie>');
        $plan = new NfoPlan(NfoPlanKind::Replace, new NfoTarget($path, NfoRole::Movie, 1, $root), bytes: '<movie><title>Ours</title></movie>', foundHash: hash('xxh128', '<movie><title>Theirs</title></movie>', true));

        $written = $this->disk(NfoWriteGates::on(), $trash, 10.0)->write($plan);

        self::assertTrue($written->isFailure());
        self::assertStringContainsString('movie.nfo that Tabularr keeps in the trash needs, so it was not written.', $written->getMessage());
        self::assertSame('<movie><title>Theirs</title></movie>', file_get_contents($path));
        self::assertSame([], array_values(array_diff(scandir($trash) ?: [], ['.', '..'])));
    }

    private function disk(?Config $config = null, ?string $trash = null, ?float $free = null): NfoDisk
    {
        $trash ??= sys_get_temp_dir();

        return new NfoDisk($free === null ? FileTransferFactory::sameDevice() : FileTransferFactory::sameDeviceWithFreeSpace($free), new FlatTrashPathProvider(static fn(): string => $trash), new ResultHandler(self::createStub(LoggerInterface::class)), new FixedInstallationId(), $config ?? NfoWriteGates::on());
    }
}

/** A file on a share: the size the server reports and the bytes the client's cache hands out. */
final class StaleShareStream
{
    public static string $bytes = '';

    public static int $size = 0;

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$bytes, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$bytes);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0o100644, 'size' => strlen(self::$bytes)];
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0o100644, 'size' => self::$size, 'mtime' => 0];
    }
}

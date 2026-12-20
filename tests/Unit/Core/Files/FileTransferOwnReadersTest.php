<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileTransfer;
use App\Core\Files\OwnFileReaders;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Kernel\Definitions\CoreDefinitions;
use App\Streaming\TabularrFileReaders;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Windows refuses to take a file away while a program reads it, so the engine asks Tabularr's own
 * readers to let go of a file right before each hop that renames, replaces, or deletes it, and a move
 * that never reaches such a hop asks nobody.
 */
#[CoversClass(FileTransfer::class)]
final class FileTransferOwnReadersTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private string $dir = '';

    /** @var list<string> the paths the readers were asked to let go of, each with whether it was still there */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->dir = str_replace('\\', '/', $this->createTemporaryDirectory('own-readers'));
        mkdir($this->dir . '/to');
    }

    public function testAMoveAsksForTheFileItTakesAway(): void
    {
        foreach ([true, false] as $sameDevice) {
            $this->asked = [];
            $source = $this->file('one.mkv');

            $moved = $this->transfer($sameDevice)->move($source, $this->dir . '/to/one' . (int) $sameDevice . '.mkv', TransferOptions::labeled('move-task'));

            self::assertTrue($moved->isSuccess(), $moved->getMessage());
            self::assertSame([$source . ' there'], $this->asked, $sameDevice ? 'a rename' : 'a copy, whose source goes last');
        }
    }

    public function testAFolderAndAReplacedFileAreAskedFor(): void
    {
        mkdir($this->dir . '/Show');
        $this->file('Show/one.mkv');
        self::assertTrue($this->transfer()->renameFolder($this->dir . '/Show', $this->dir . '/to/Show')->isSuccess());
        self::assertSame([$this->dir . '/Show there'], $this->asked);

        $this->asked = [];
        $original = $this->file('two.mkv');
        mkdir($this->dir . '/.tmp');
        $new = $this->file('.tmp/two.mkv');
        // The engine itself is the subject, so nothing records the replacement as FileInstaller does.
        self::assertTrue($this->transfer()->installNewVersion($original, $new, $this->dir . '/to/two.mkv', $original)->isSuccess());
        self::assertContains($original . ' there', $this->asked, 'The original is asked for before it goes to the trash.');
    }

    /** A run that is refused ends nothing a person watches. */
    public function testAMoveThatIsRefusedAsksNobody(): void
    {
        $source = $this->file('one.mkv');
        $taken = $this->file('to/one.mkv');

        self::assertTrue($this->transfer()->move($source, $taken, TransferOptions::labeled('move-task'))->isFailure());
        self::assertTrue($this->transfer(policy: FixedWritePolicy::readOnlyUnder([$this->dir]))->move($source, $this->dir . '/to/two.mkv', TransferOptions::labeled('move-task'))->isFailure());
        self::assertTrue($this->transfer()->copy($source, $this->dir . '/to/copy.mkv', TransferOptions::labeled('copy-task'))->isSuccess());

        self::assertSame([], $this->asked);
    }

    /** PHP-DI leaves an optional parameter out unless it is named, and then no video that plays could be moved on Windows. */
    public function testTheContainerHandsTheEngineTabularrsReaders(): void
    {
        $this->pinTemporaryDataRoot();
        try {
            mkdir($this->pinnedDataRoot . '/databases', 0775, true);
            $builder = new ContainerBuilder();
            $builder->addDefinitions(CoreDefinitions::definitions(), [WritePolicy::class => FixedWritePolicy::readAndWrite()]);
            $transfer = $builder->build()->get(FileTransfer::class);
            self::assertInstanceOf(FileTransfer::class, $transfer);
            self::assertInstanceOf(TabularrFileReaders::class, new \ReflectionProperty(FileTransfer::class, 'readers')->getValue($transfer));
        } finally {
            $this->unpinTemporaryDataRoot();
        }
    }

    private function file(string $name): string
    {
        file_put_contents($this->dir . '/' . $name, 'a video');

        return $this->dir . '/' . $name;
    }

    private function transfer(bool $sameDevice = true, ?WritePolicy $policy = null): FileTransfer
    {
        $readers = self::createStub(OwnFileReaders::class);
        $readers->method('letGoOf')->willReturnCallback(function (string $path): void {
            $this->asked[] = $path . (file_exists($path) ? ' there' : ' gone');
        });

        return FileTransferFactory::withReaders($readers, $sameDevice, $policy);
    }
}

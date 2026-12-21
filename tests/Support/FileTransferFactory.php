<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FilePermissions;
use App\Core\Files\FileTransfer;
use App\Core\Files\HoldingShare;
use App\Core\Files\InheritedPermissions;
use App\Core\Files\MountTable;
use App\Core\Files\NativeFilePermissions;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\OutputRoom;
use App\Core\Files\OwnFileReaders;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\FormerNamesShowingFileTransfer;
use Tests\Support\Files\ScriptedSourceFileTransfer;
use Tests\Support\Files\SourceRefusingFileTransfer;

/**
 * Builds a real {@see FileTransfer} for tests whose subject is something else.
 *
 * It is real rather than stubbed, because what these collaborators are asked for is the file
 * actually moving. A stub would report success over a destination nothing wrote, and every
 * assertion downstream would be about a filesystem the test invented.
 *
 * The one thing worth standing in for is the device answer. A development host has a single
 * filesystem, so `sameDevice()` there is always true and the cross-device rung is unreachable
 * without saying otherwise. That rung is the only half of the engine that copies, verifies and
 * then deletes the user's original. {@see crossDevice()} says otherwise.
 *
 * Permissions are the host's own, which a Windows host does not have, so the rule in
 * {@see InheritedPermissions} does nothing here. {@see withPermissions()} hands it a fake for
 * the tests that are about it.
 *
 * The clock is a constant. Nothing built here tests a duration or the progress throttle, and a
 * constant reading keeps those out of the picture.
 */
final class FileTransferFactory
{
    /** The plain truth for a test working inside one temp tree. */
    public static function sameDevice(): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker());
    }

    /** The plain engine on one device, which tells `$notice` of each move before the disk changes. */
    public static function sameDeviceTelling(\App\Core\Files\MoveNotice $notice): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker(), moveNotice: $notice);
    }

    /**
     * The plain engine on one device, whose disks have `$free` bytes free, or a free space that
     * cannot be read when false, so a test reaches the refusal of a nearly full disk.
     */
    public static function sameDeviceWithFreeSpace(float|false $free): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker(), outputRoom: new OutputRoom(static fn(string $folder): float|false => $free));
    }

    /**
     * The plain engine on one device, whose disks answer each free space question with what
     * `$freeSpace` gives, so a test makes a disk fill between two writes.
     *
     * @param callable(string): (float|false) $freeSpace
     */
    public static function sameDeviceWithRoom(callable $freeSpace): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker(), outputRoom: new OutputRoom($freeSpace));
    }

    /** The plain engine on one device, which reads whether a folder is on a network share from `$shares`. */
    public static function sameDeviceWithShares(NetworkShareLookup $shares): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker(), shares: $shares);
    }

    /**
     * The plain engine on one device, which tells `$onMove` the source and destination of each
     * move it makes, so a test reads the order of an install's steps.
     *
     * @param \Closure(string, string): void $onMove
     */
    public static function recordingMoves(\Closure $onMove): FileTransfer
    {
        return new class ($onMove, self::device(true), self::config(), self::tempFiles(), self::inheritedPermissions()) extends FileTransfer {
            /** @param \Closure(string, string): void $onMove */
            public function __construct(private readonly \Closure $onMove, DeviceIdentity $device, Config $config, TempFileRegistry $tempFiles, InheritedPermissions $permissions)
            {
                parent::__construct($device, new FrozenClock(), FileTransferFactory::silentLogger(), $config, $tempFiles, FixedWritePolicy::readAndWrite(), $permissions, new DirectoryMaker());
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                ($this->onMove)($source, $destination);

                return parent::move($source, $destination, $options);
            }
        };
    }

    /**
     * The plain engine, which tells `$onMove` the source and destination of each rename and move before it
     * makes it, so a test stops a run there with an exception, as a worker that is killed stops.
     *
     * @param \Closure(string, string): void $onMove
     */
    public static function beforeEachMove(\Closure $onMove): FileTransfer
    {
        return new class ($onMove, self::device(true), self::config(), self::tempFiles(), self::inheritedPermissions()) extends FileTransfer {
            /** @param \Closure(string, string): void $onMove */
            public function __construct(private readonly \Closure $onMove, DeviceIdentity $device, Config $config, TempFileRegistry $tempFiles, InheritedPermissions $permissions)
            {
                parent::__construct($device, new FrozenClock(), FileTransferFactory::silentLogger(), $config, $tempFiles, FixedWritePolicy::readAndWrite(), $permissions, new DirectoryMaker());
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                ($this->onMove)($source, $destination);

                return parent::move($source, $destination, $options);
            }

            #[\Override]
            public function rename(string $source, string $destination): Result
            {
                ($this->onMove)($source, $destination);

                return parent::rename($source, $destination);
            }
        };
    }

    /**
     * The plain engine on disks that `$onOneDisk` tells apart, which answers whether two folders are on
     * one, so a move between two of them is a copy. With `$stopInMove`, that move between two disks
     * stops with an exception once its copy took the name and before its source is removed.
     *
     * @param \Closure(string, string): bool $onOneDisk
     */
    public static function onDisks(\Closure $onOneDisk, int $stopInMove = 0): FileTransfer
    {
        $device = new class ($onOneDisk) extends DeviceIdentity {
            /**
             * @param \Closure(string, string): bool $onOneDisk
             * @noinspection PhpMissingParentConstructorInspection
             */
            public function __construct(private readonly \Closure $onOneDisk) {}

            #[\Override]
            public function sameDevice(string $sourcePath, string $destinationDirectory): bool
            {
                return ($this->onOneDisk)(dirname($sourcePath), $destinationDirectory);
            }
        };

        return new class ($device, $stopInMove, self::config(), self::tempFiles(), self::inheritedPermissions()) extends FileTransfer {
            private int $copies = 0;

            public function __construct(private readonly DeviceIdentity $device, private readonly int $stopInMove, Config $config, TempFileRegistry $tempFiles, InheritedPermissions $permissions)
            {
                parent::__construct($device, new FrozenClock(), FileTransferFactory::silentLogger(), $config, $tempFiles, FixedWritePolicy::readAndWrite(), $permissions, new DirectoryMaker());
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                if ($this->device->sameDevice($source, dirname($destination)) === false && ++$this->copies === $this->stopInMove) {
                    copy($source, $destination);
                    touch($destination, (int) filemtime($source));
                    // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                    throw new \RuntimeException('The run stopped in the move of ' . basename($source) . '.');
                }

                return parent::move($source, $destination, $options);
            }
        };
    }

    /**
     * The plain engine on one device, or with every folder on its own disk, that lets `$moves`
     * moves, renames, and finished moves through and stops at the next one with an exception
     * before it touches anything, as a run that is killed between two of its moves leaves the disk.
     */
    public static function stoppingAfterMoves(int $moves, bool $sameDevice = true): FileTransfer
    {
        return new class ($moves, self::device($sameDevice), self::config(), self::tempFiles(), self::inheritedPermissions()) extends FileTransfer {
            private int $made = 0;

            public function __construct(private readonly int $moves, DeviceIdentity $device, Config $config, TempFileRegistry $tempFiles, InheritedPermissions $permissions)
            {
                parent::__construct($device, new FrozenClock(), FileTransferFactory::silentLogger(), $config, $tempFiles, FixedWritePolicy::readAndWrite(), $permissions, new DirectoryMaker());
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                $this->step($source);

                return parent::move($source, $destination, $options);
            }

            #[\Override]
            public function rename(string $source, string $destination): Result
            {
                $this->step($source);

                return parent::rename($source, $destination);
            }

            #[\Override]
            public function finishMove(string $source, string $destination, \App\Core\Files\FileStamp $copied, TransferOptions $options): Result
            {
                $this->step($source);

                return parent::finishMove($source, $destination, $copied, $options);
            }

            private function step(string $source): void
            {
                if ($this->made >= $this->moves) {
                    // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                    throw new \RuntimeException('The run stopped before it moved ' . basename($source) . '.');
                }
                $this->made++;
            }
        };
    }

    /**
     * The plain engine on one device that lets `$moves` moves, renames, and folder renames through and fails the
     * next one, as a file another program holds open fails, before it touches anything. With `$staysAway` every
     * later one fails too, as a share that went away does.
     */
    public static function failingAfterMoves(int $moves, bool $staysAway = false): FileTransfer
    {
        return new class ($moves, $staysAway, self::device(true), self::config(), self::tempFiles(), self::inheritedPermissions()) extends FileTransfer {
            private int $made = 0;

            public function __construct(private readonly int $moves, private readonly bool $staysAway, DeviceIdentity $device, Config $config, TempFileRegistry $tempFiles, InheritedPermissions $permissions)
            {
                parent::__construct($device, new FrozenClock(), FileTransferFactory::silentLogger(), $config, $tempFiles, FixedWritePolicy::readAndWrite(), $permissions, new DirectoryMaker());
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                return $this->fails() ? Result::fileSystemFailure('another program has it open') : parent::move($source, $destination, $options);
            }

            #[\Override]
            public function rename(string $source, string $destination): Result
            {
                return $this->fails() ? Result::fileSystemFailure('another program has it open') : parent::rename($source, $destination);
            }

            #[\Override]
            public function renameFolder(string $folder, string $destination): Result
            {
                return $this->fails() ? Result::fileSystemFailure('another program has it open') : parent::renameFolder($folder, $destination);
            }

            private function fails(): bool
            {
                $this->made++;

                return $this->made === $this->moves + 1 || ($this->staysAway && $this->made > $this->moves);
            }
        };
    }

    /**
     * The plain engine on one device while Allow Tabularr to Write NFO Files is off, so every change
     * to the bytes of an NFO file is refused.
     */
    public static function nfoWritingOff(): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(nfoWriting: false), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker());
    }

    /** The same, asking `$policy` whether each path may be written. */
    public static function withPolicy(WritePolicy $policy): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), $policy, self::inheritedPermissions(), new DirectoryMaker());
    }

    /** An engine that asks the filesystem which device each path is on, as production does. */
    public static function measuringDevices(): FileTransfer
    {
        return new FileTransfer(new DeviceIdentity(self::silentLogger(), self::inheritedPermissions()), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker());
    }

    /** The plain truth for a test working inside one temp tree, creating folders through `$maker`. */
    /** @param ?HoldingShare $share The shares the engine knows of, none when null. */
    public static function sameDeviceMakingFoldersWith(DirectoryMaker $maker, ?HoldingShare $share = null): FileTransfer
    {
        return new FileTransfer(
            self::device(true),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            self::tempFiles(),
            FixedWritePolicy::readAndWrite(),
            self::inheritedPermissions(),
            $maker,
            holdingShare: $share ?? self::noShares(),
        );
    }

    /** An engine that asks these readers of Tabularr's own to let go of a file before it takes the file away. */
    public static function withReaders(OwnFileReaders $readers, bool $sameDevice = true, ?WritePolicy $writePolicy = null): FileTransfer
    {
        return new FileTransfer(
            self::device($sameDevice),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            self::tempFiles(),
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            self::inheritedPermissions(),
            new DirectoryMaker(),
            null,
            static function (int $seconds): void {},
            holdingShare: self::noShares(),
            readers: $readers,
        );
    }

    /**
     * Shares read from an empty mount table, so no path but a UNC spelling is on a share and the
     * machine that runs the tests decides nothing.
     */
    public static function noShares(): HoldingShare
    {
        $table = new MountTable(__DIR__ . '/no-mount-table');

        return new HoldingShare(new NetworkShareLookup($table, HostPlatform::Linux), $table, HostPlatform::Linux);
    }

    /**
     * An engine whose permission rule reads and sets through `$permissions`.
     *
     * @param string $dataRoot The data root the rule leaves alone, or '' for none.
     */
    public static function withPermissions(FilePermissions $permissions, bool $sameDevice = true, string $dataRoot = ''): FileTransfer
    {
        return new FileTransfer(
            self::device($sameDevice),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            self::tempFiles(),
            FixedWritePolicy::readAndWrite(),
            self::inheritedPermissions($permissions, $dataRoot),
            new DirectoryMaker(),
            null,
            static function (int $seconds): void {},
        );
    }

    /**
     * The permission rule over `$permissions`, or over the host's own when none is given.
     *
     * @param string $dataRoot The data root the rule leaves alone, or '' for none.
     */
    public static function inheritedPermissions(?FilePermissions $permissions = null, string $dataRoot = ''): InheritedPermissions
    {
        return new InheritedPermissions($permissions ?? new NativeFilePermissions(), self::config($dataRoot));
    }

    /**
     * A same-device engine that may not write anywhere under one root.
     *
     * It is for the callers whose subject is what the engine does when library access
     * refuses a path, rather than how the refusal was decided.
     */
    public static function readOnlyUnder(string $root): FileTransfer
    {
        return new FileTransfer(
            self::device(true),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            self::tempFiles(),
            FixedWritePolicy::readOnlyUnder([$root]),
            self::inheritedPermissions(),
            new DirectoryMaker(),
        );
    }

    /**
     * A ledger that accepts every write, because these tests are about the engine.
     *
     * The real registry needs a database. What FileTransfer asks of it is that a staging file be
     * remembered before it is written and forgotten once it is gone, and a stub answers both
     * without one.
     */
    private static function tempFiles(): FakeTempFileRegistry
    {
        return new FakeTempFileRegistry();
    }

    /** The same, watching what the engine tells the log. The caller supplies the observer. */
    public static function sameDeviceLoggingTo(LoggerInterface $logger): FileTransfer
    {
        return new FileTransfer(self::device(true), new FrozenClock(), $logger, self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker());
    }

    /**
     * The engine told the two paths are on different filesystems, so every move takes the
     * streamed-copy rung.
     *
     * @param bool $everyWriteFails Refuse every chunk, which is what makes the ordering
     *                              assertion reachable at all: a move that could not copy must
     *                              never have removed the source.
     */
    /**
     * A cross-device engine whose sync of the placed copy and delete of the source answer as the
     * closures say, for the moments a development host never produces.
     *
     * @param (\Closure(string): bool)|null $removeSource
     * @param (\Closure(string): ?string)|null $syncPlaced
     * @param (callable(resource, string): (int|false))|null $chunkWriter
     */
    public static function scriptedSource(
        FakeTempFileRegistry $ledger,
        ?\Closure $removeSource = null,
        ?\Closure $syncPlaced = null,
        ?callable $chunkWriter = null,
        ?LoggerInterface $logger = null,
    ): ScriptedSourceFileTransfer {
        return new ScriptedSourceFileTransfer(self::device(false), new FrozenClock(), $logger ?? self::silentLogger(), self::config(), $ledger, $removeSource, $syncPlaced, $chunkWriter);
    }

    /**
     * A cross-device engine whose every chunk goes through `$chunkWriter`, for a copy that lands
     * other bytes than it read, as a failing disk or a share does.
     *
     * @param callable(resource, string): (int|false) $chunkWriter
     * @param ?HoldingShare $share The shares the engine knows of, none when null.
     */
    public static function crossDeviceWritingWith(callable $chunkWriter, ?HoldingShare $share = null): FileTransfer
    {
        return new FileTransfer(
            self::device(false),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            self::tempFiles(),
            FixedWritePolicy::readAndWrite(),
            self::inheritedPermissions(),
            new DirectoryMaker(),
            $chunkWriter,
            static function (int $seconds): void {},
            holdingShare: $share ?? self::noShares(),
        );
    }

    /**
     * The plain engine across two devices, whose disks have `$free` bytes free, so a test reaches
     * the refusal of a move to another drive that is nearly full.
     */
    public static function crossDeviceWithFreeSpace(float $free): FileTransfer
    {
        return new FileTransfer(self::device(false), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker(), null, static function (int $seconds): void {}, outputRoom: new OutputRoom(static fn(string $folder): float => $free));
    }

    public static function crossDevice(bool $everyWriteFails = false): FileTransfer
    {
        return new FileTransfer(
            self::device(false),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            self::tempFiles(),
            FixedWritePolicy::readAndWrite(),
            self::inheritedPermissions(),
            new DirectoryMaker(),
            $everyWriteFails
                ? static fn($handle, string $chunk): false => false
                : null,
            static function (int $seconds): void {},
        );
    }

    /** A same-device engine on a share that shows a name a killed rename took, see {@see FormerNamesShowingFileTransfer}. */
    public static function showingFormerNames(): FormerNamesShowingFileTransfer
    {
        return new FormerNamesShowingFileTransfer(self::device(true), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker());
    }

    /**
     * A cross-device engine that takes every pair of paths for the two ends of a stopped move, as
     * the checks do on a share whose file numbers say two files where there is one.
     */
    public static function believingEveryMoveStopped(): FileTransfer
    {
        return new class (self::device(false), new FrozenClock(), self::silentLogger(), self::config(), self::tempFiles(), FixedWritePolicy::readAndWrite(), self::inheritedPermissions(), new DirectoryMaker()) extends FileTransfer {
            #[\Override]
            public function isStoppedMove(string $source, string $destination): bool
            {
                return true;
            }
        };
    }

    /**
     * A same-device engine that refuses the hops from the given source paths.
     *
     * It is for the callers whose subject is a multi-hop sequence and its rollback. A restore
     * displaces a squatter, moves the trashed copy back, and must undo the displacement if that
     * second hop fails. Only one of those three hops may fail for the test to be about
     * anything, so making every write fail is the wrong instrument, and there is no seam left on
     * the caller to reach for.
     */
    public static function refusingToMoveFrom(string ...$sourcePaths): FileTransfer
    {
        return new class (self::device(true), new FrozenClock(), self::silentLogger(), self::config(), array_values($sourcePaths)) extends FileTransfer {
            /** @param list<string> $failSources */
            public function __construct(
                DeviceIdentity          $deviceIdentity,
                MonotonicClock          $clock,
                LoggerInterface         $logger,
                Config                  $config,
                private readonly array $failSources,
            ) {
                parent::__construct(
                    $deviceIdentity,
                    $clock,
                    $logger,
                    $config,
                    new FakeTempFileRegistry(),
                    FixedWritePolicy::readAndWrite(),
                    FileTransferFactory::inheritedPermissions(),
                    new DirectoryMaker(),
                );
            }

            #[\Override]
            public function renameFolder(string $folder, string $destination): Result
            {
                return in_array($folder, $this->failSources, true)
                    ? Result::fileSystemFailure('simulated move failure for ' . $folder)->withCategory('FileTransferFactory')
                    : parent::renameFolder($folder, $destination);
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                if (in_array($source, $this->failSources, true)) {
                    return Result::fileSystemFailure('simulated move failure for ' . $source)
                        ->withCategory('FileTransferFactory');
                }

                return parent::move($source, $destination, $options);
            }
        };
    }

    /**
     * A same-device engine that refuses to rename the given files, as Windows refuses a file that
     * another program holds open without sharing its deletion, and renames every other file.
     */
    public static function refusingToRenameFrom(string ...$sourcePaths): FileTransfer
    {
        return new class (self::device(true), new FrozenClock(), self::silentLogger(), self::config(), array_values($sourcePaths)) extends FileTransfer {
            /** @param list<string> $failSources */
            public function __construct(
                DeviceIdentity          $deviceIdentity,
                MonotonicClock          $clock,
                LoggerInterface         $logger,
                Config                  $config,
                private readonly array $failSources,
            ) {
                parent::__construct(
                    $deviceIdentity,
                    $clock,
                    $logger,
                    $config,
                    new FakeTempFileRegistry(),
                    FixedWritePolicy::readAndWrite(),
                    FileTransferFactory::inheritedPermissions(),
                    new DirectoryMaker(),
                );
            }

            #[\Override]
            public function rename(string $source, string $destination): Result
            {
                return in_array($source, $this->failSources, true)
                    ? Result::fileSystemFailure('The process cannot access the file because it is being used by another process: ' . $source)->withCategory('FileTransferFactory')
                    : parent::rename($source, $destination);
            }
        };
    }

    /**
     * A cross-device engine whose copy loop refuses every chunk for one source path.
     *
     * Both hops of the install swap take the streamed rung on a cross-device engine, and a
     * test about the install hop's own failure needs the trash hop to land first. Refusing
     * by source path is what separates them, and it is the only way to reach
     * `failAfterAttempts()` from inside `installNewVersion()`.
     *
     * @param list<string> $sourcePaths
     */
    public static function crossDeviceRefusingCopyFrom(array $sourcePaths): FileTransfer
    {
        return new SourceRefusingFileTransfer(
            self::device(false),
            new FrozenClock(),
            self::silentLogger(),
            self::config(),
            $sourcePaths,
        );
    }

    /**
     * A Config that answers every registered key with its registry default.
     *
     * The engine's one setting read is `transfer.verify_full_hash`, and the default, off, is
     * what nearly every caller wants to be running against. The tests that are about the full
     * hash pass the override on TransferOptions instead, which is what that field is for. It is
     * subclassed rather than constructed, because a real Config loads a real config.json and
     * none of these tests are about that.
     */
    private static function config(string $dataRoot = '', bool $nfoWriting = true): Config
    {
        return new class ($dataRoot, $nfoWriting) extends Config {
            /**
             * @noinspection PhpMissingParentConstructorInspection
             * A real Config loads a real config.json.
             */
            public function __construct(private readonly string $root, private readonly bool $nfoWriting) {}

            #[\Override]
            public function settingBool(string $key): bool
            {
                return $key === NfoWriteGate::SETTING ? $this->nfoWriting : SettingsRegistry::defaultBool($key);
            }

            #[\Override]
            public function getDataDir(): string
            {
                return $this->root;
            }

            #[\Override]
            public function fileSettingString(string $key): string
            {
                return '';
            }
        };
    }

    private static function device(bool $same): DeviceIdentity
    {
        return new class ($same) extends DeviceIdentity {
            /**
             * @noinspection PhpMissingParentConstructorInspection
             * The real one only needs a logger to narrate a probe.
             */
            public function __construct(private readonly bool $same) {}

            #[\Override]
            public function sameDevice(string $sourcePath, string $destinationDirectory): bool
            {
                return $this->same;
            }
        };
    }

    /** A logger that says nothing, for collaborators that only need one to exist. */
    /** Sidecar renames through a same-device engine that logs nothing. */
    public static function sidecarFiles(): SidecarFiles
    {
        return new SidecarFiles(self::sameDevice(), new ResultHandler(self::silentLogger()), FixedLongNameConfig::policy(), \Tests\Support\Library\OwedSidecarMovesFactory::repository());
    }

    /** A rename name fitter over the given stored `library.long_names` mode on a Linux host. */
    public static function renamedNameFitter(string $mode = 'fit_file_names', int $windowsPathLimit = 259): RenamedNameFitter
    {
        return new RenamedNameFitter(FixedLongNameConfig::policy($mode, $windowsPathLimit), self::sidecarFiles());
    }

    public static function silentLogger(): LoggerInterface
    {
        return new class implements LoggerInterface {
            public function echo(string|array $message): void {}

            public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function warning(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function error(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function log(
                \App\Core\Models\LogLevel $level,
                string|array              $message,
                ?string                   $category = null,
                ?string                   $origin = null,
                ?string                   $subtype = null,
                ?\App\Core\Logging\EventChain $chain = null,
            ): void {}

            public function logThrowable(\Throwable $e, bool $logToMain = true): void {}

            public function detail(string $message, ?string $category = null): void {}
        };
    }
}

/** A clock that never moves, because no test built through this factory is about a duration. */
final class FrozenClock implements MonotonicClock
{
    public function now(): float
    {
        return 0.0;
    }
}

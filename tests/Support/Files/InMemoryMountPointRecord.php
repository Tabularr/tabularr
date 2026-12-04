<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Models\Result;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Scanner\MountPointRecord;
use App\Library\Scanner\ShareMountPoints;
use Override;
use Tests\Support\Logging\SpyLogger;

/**
 * The record of mounts a scan saw, held in memory, and a {@see ShareMountPoints} over it with
 * no fstab and no mount table, which is a host with nothing mounted and nothing recorded.
 */
final class InMemoryMountPointRecord extends MountPointRecord
{
    /** @var array<string, array{0: string, 1: string}> */
    public array $rows = [];

    /** @param list<string> $points Mount points recorded before the test, as an NFS share. */
    public function __construct(array $points = [])
    {
        foreach ($points as $point) {
            $this->rows[$point] = ['nfs4', 'nas:/export'];
        }
    }

    /**
     * A {@see ShareMountPoints} that reads no fstab, no mount table and an empty record. With
     * no fstab it never asks `$files` what is indexed.
     */
    public static function noShares(MediaFileScopeRepository $files): ShareMountPoints
    {
        return new ShareMountPoints(
            new self(),
            $files,
            new SpyLogger(),
            new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
            new MountTable('/nonexistent/mounts'),
        );
    }

    /** {@see noShares()} for a test with no scope repository, which it never asks. */
    public static function noSharesAnywhere(): ShareMountPoints
    {
        return self::noShares((new \ReflectionClass(MediaFileScopeRepository::class))->newInstanceWithoutConstructor());
    }

    #[Override]
    public function recordSeen(array $mounts): Result
    {
        $written = 0;
        foreach ($mounts as $point => $mount) {
            if (($this->rows[$point] ?? null) !== $mount) {
                $this->rows[$point] = $mount;
                $written++;
            }
        }

        return Result::successWithInt($written);
    }

    #[Override]
    public function forget(array $points): Result
    {
        $removed = 0;
        foreach ($points as $point) {
            if (isset($this->rows[$point])) {
                unset($this->rows[$point]);
                $removed++;
            }
        }

        return Result::successWithInt($removed);
    }

    #[Override]
    public function points(): Result
    {
        return Result::successWithArray(array_keys($this->rows));
    }
}

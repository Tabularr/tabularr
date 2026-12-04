<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Files\VolumeIdentity;
use App\Core\Platform\HostPlatform;
use App\Library\Cleanup\TrashRootJudgment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * A missing trash root is gone only when the folder above it is on the volume its copies went
 * to. A share mounted by hand or by a systemd unit leaves its mount point behind when it goes,
 * and a Windows drive letter can be taken by another disk. Either way the folder that answers
 * is on another volume, so the root reads as offline and its records stay. A root that is
 * there on another volume than the recorded one is offline for the same reason, and a copy
 * with no recorded volume is never gone.
 */
final class TrashRootJudgmentTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $base;
    private string $root;
    private TrashRootJudgment $judgment;
    private VolumeIdentity $volumes;

    protected function setUp(): void
    {
        $this->base = $this->createTemporaryDirectory('trash-judgment');
        // The mount point a hand mount leaves behind: a folder that holds something of its own.
        mkdir($this->base . '/share');
        file_put_contents($this->base . '/share/left-behind.txt', 'x');
        $this->root = $this->base . '/share/.trash';
        $this->volumes = new VolumeIdentity();
        $this->judgment = new TrashRootJudgment(new ConfiguredMounts(TrashLocationsFactory::NO_FSTAB), $this->volumes);
    }

    public function testARootThatIsThereIsPresentOnItsOwnVolumeOrWithNoneRecorded(): void
    {
        mkdir($this->root);
        $volume = $this->volumes->of($this->root);
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }

        self::assertSame(TrashRootJudgment::PRESENT, $this->judgment->state($this->root, false, [], $volume));
        self::assertSame(TrashRootJudgment::PRESENT, $this->judgment->state($this->root, false, [], null));
    }

    /**
     * Another disk took the drive letter and holds the same folders. The root answers, but from
     * another volume, so each copy is judged by itself and none is read as missing.
     */
    public function testARootThatIsThereOnAnotherVolumeIsElsewhere(): void
    {
        mkdir($this->root);

        self::assertSame(TrashRootJudgment::ELSEWHERE, $this->judgment->state($this->root, false, [], 'cifs://nas/media'));
        self::assertSame(TrashRootJudgment::ELSEWHERE, $this->judgment->state($this->root, false, [], 'serial:00000000'));
    }

    /**
     * A copy missing from a folder is missing only when the folder is on the recorded volume. No
     * record and no reading are not that volume. A device number is taken as it stands.
     */
    public function testAFolderIsOnTheRecordedVolumeOnlyWhenTheNamesMatch(): void
    {
        self::assertTrue(TrashRootJudgment::onRecordedVolume('serial:7ee482b6', 'serial:7ee482b6'));
        self::assertFalse(TrashRootJudgment::onRecordedVolume('serial:7ee482b6', 'serial:7ee92f98'));
        self::assertFalse(TrashRootJudgment::onRecordedVolume('cifs://nas/media', null));
        self::assertFalse(TrashRootJudgment::onRecordedVolume(null, 'serial:7ee482b6'));
        self::assertFalse(TrashRootJudgment::onRecordedVolume('', ''));
        self::assertTrue(TrashRootJudgment::onRecordedVolume(VolumeIdentity::DEVICE_PREFIX . '905969710', VolumeIdentity::DEVICE_PREFIX . '905969712'));
    }

    /**
     * A device number changes each time macOS mounts a disk or share, so a root named by one is
     * taken as it stands rather than read as offline after every remount.
     */
    public function testARootNamedByADeviceNumberIsPresentWhateverTheNumber(): void
    {
        mkdir($this->root);

        self::assertSame(TrashRootJudgment::PRESENT, $this->judgment->state($this->root, false, [], VolumeIdentity::DEVICE_PREFIX . '1'));
    }

    /** The folder above answers on the volume the copies went to, so the root was removed. */
    public function testAMissingRootOnItsOwnVolumeIsGone(): void
    {
        $volume = $this->volumes->of($this->base . '/share');
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }

        self::assertSame(TrashRootJudgment::GONE, $this->judgment->state($this->root, false, [], $volume));
    }

    /**
     * A share mounted by hand, with no fstab line, went away. Its mount point answers and holds
     * a file, so before volumes were recorded this read as gone. The copies went to the share.
     */
    public function testAMissingRootWhoseMountPointIsOnAnotherVolumeIsOffline(): void
    {
        self::assertSame(TrashRootJudgment::OFFLINE, $this->judgment->state($this->root, false, [], 'cifs://nas/media'));
        self::assertFalse($this->judgment->isGone($this->root, false, [], 'uuid:0b6f3c1e-share'));
    }

    /** Another disk took the drive letter. The letter answers, with another serial. */
    public function testADriveLetterAnotherDiskTookReadsAsOffline(): void
    {
        $serial = $this->volumes->of($this->base);
        if ($serial === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }
        $other = $serial === 'serial:00000001' ? 'serial:00000002' : 'serial:00000001';
        $windows = new VolumeIdentity(new MountTable($this->base . '/no-mounts'), $this->base . '/absent', HostPlatform::Windows);
        $judgment = new TrashRootJudgment(new ConfiguredMounts(TrashLocationsFactory::NO_FSTAB), $windows);

        self::assertSame(TrashRootJudgment::OFFLINE, $judgment->state($this->root, false, [], $other));
        self::assertSame(
            TrashRootJudgment::GONE,
            $judgment->state($this->root, false, [], $windows->of($this->base . '/share')),
            'The disk the copies went to answers, so the root was removed.',
        );
    }

    /**
     * A copy trashed before volumes were recorded is never gone. Its folder may be on a disk that
     * took another's place, and nothing can tell, so it stays offline until Forget clears it.
     */
    public function testARootWithNoRecordedVolumeIsNeverGone(): void
    {
        self::assertSame(TrashRootJudgment::OFFLINE, $this->judgment->state($this->root, false, [], null));
        self::assertFalse($this->judgment->isGone($this->root, false, [], null));
    }

    /** A root the configuration names is never gone, on any volume. */
    public function testAClaimedRootIsOfflineEvenOnItsOwnVolume(): void
    {
        self::assertSame(TrashRootJudgment::OFFLINE, $this->judgment->state($this->root, true, [], $this->volumes->of($this->base . '/share')));
    }
}

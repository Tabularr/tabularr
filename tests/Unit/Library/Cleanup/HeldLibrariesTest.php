<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Cleanup\HeldLibraries;
use App\Library\Cleanup\HeldRecord;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\TestCase;

/**
 * A hold record that does not read never reads as no hold, because the Bulk Delete Guard would
 * then let a write of the libraries make the removal it holds.
 */
final class HeldLibrariesTest extends TestCase
{
    public function testAHoldRecordThatDoesNotReadIsAFailureAndNeverNoHold(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKeys')->willReturn(Result::databaseFailure('app_settings is locked'));
        $held = $this->held($settings);

        self::assertTrue($held->isHeld()->isFailure(), 'A write of the libraries waits rather than goes on while nobody knows whether a removal is held.');
        self::assertTrue($held->current()->isFailure(), 'Settings, Status says the hold could not be read rather than that nothing is held.');
    }

    /**
     * A record that has the count of the files the removal takes and no live total still holds the
     * libraries, and it reads as a record with no live total rather than as no hold.
     */
    public function testARecordWithoutItsLiveTotalIsAHeldRecordWithNoTotal(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKeys')->willReturn(Result::successWithArray([HeldConfigRemoval::KEY_AFFECTED => 900]));

        $record = (new HeldConfigRemoval($settings, new ResultHandler(self::createStub(LoggerInterface::class))))->record()->getValue();

        self::assertInstanceOf(HeldRecord::class, $record);
        self::assertSame([900, null], [$record->affected, $record->liveTotal]);
        self::assertNull($record->assessment(), 'With no live total there is no share to measure.');
    }

    /** One read takes both counts, so no refusal another process records falls between them. */
    public function testBothCountsComeFromOneRead(): void
    {
        $settings = self::createMock(AppSettingsRepository::class);
        $settings->expects(self::never())->method('getByKey');
        $settings->expects(self::once())->method('getByKeys')
            ->with([HeldConfigRemoval::KEY_AFFECTED, HeldConfigRemoval::KEY_LIVE_TOTAL])
            ->willReturn(Result::successWithArray([HeldConfigRemoval::KEY_LIVE_TOTAL => 1000, HeldConfigRemoval::KEY_AFFECTED => 900]));

        $record = (new HeldConfigRemoval($settings, new ResultHandler(self::createStub(LoggerInterface::class))))->record()->getValue();

        self::assertInstanceOf(HeldRecord::class, $record);
        self::assertSame([900, 1000], [$record->affected, $record->liveTotal]);
    }

    public function testNoRecordIsNoHold(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKeys')->willReturn(Result::successWithArray([]));
        $held = $this->held($settings);

        self::assertFalse($held->isHeld()->getValue());
        self::assertNull($held->current()->getValue());
    }

    private function held(AppSettingsRepository $settings): HeldLibraries
    {
        return new HeldLibraries(
            new HeldConfigRemoval($settings, new ResultHandler(self::createStub(LoggerInterface::class))),
            self::createStub(Config::class),
            (new \ReflectionClass(ConfigJsonStore::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ConfigNormalizer::class))->newInstanceWithoutConstructor(),
            self::createStub(LibraryRepository::class),
            self::createStub(MediaFileScopeRepository::class),
        );
    }
}

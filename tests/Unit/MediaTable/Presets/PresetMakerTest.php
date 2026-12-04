<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\AppVersion;
use App\MediaTable\Presets\PresetMaker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers {@see PresetMaker}: what a file may say made it, and the words for it. */
final class PresetMakerTest extends TestCase
{
    public function testAPackagedBuildWritesItsReleaseAndAnyOtherWritesDev(): void
    {
        self::assertSame(AppVersion::composeFull(AppVersion::VERSION, '', AppVersion::CHANNEL), PresetMaker::ofThisApp(true));
        self::assertSame('dev', PresetMaker::ofThisApp(false));
        self::assertSame('dev', PresetMaker::ofThisApp(), 'A test run is no packaged build.');
    }

    public function testWhatThisAppWritesIsReadBack(): void
    {
        foreach ([true, false] as $packaged) {
            self::assertSame(PresetMaker::ofThisApp($packaged), PresetMaker::fromFile(PresetMaker::ofThisApp($packaged))?->version);
            self::assertFalse(PresetMaker::fromFile(PresetMaker::ofThisApp($packaged))->isLater());
        }
    }

    /**
     * A file that names an earlier build of the running release is no later version, which a
     * comparison against the bare release would get wrong, because a missing build number is 0
     * and every build number is above it.
     */
    public function testAnEarlierBuildOfTheRunningReleaseIsNotLater(): void
    {
        $maker = PresetMaker::fromFile('0.1.0.5-beta');

        self::assertNotNull($maker);
        self::assertFalse($maker->isLater('0.1.0.19600-beta'));
        self::assertTrue($maker->isLater('0.1.0.4-beta'));
        self::assertSame('The preset was made with Tabularr 0.1.0.5-beta.', $maker->sentence('0.1.0.19600-beta'));
    }

    /** @return array<string, array{string, bool, string}> */
    public static function versions(): array
    {
        return [
            'a development build' => ['dev', false, 'The preset was made with a development build of Tabularr.'],
            'an earlier release' => ['0.0.9-beta', false, 'The preset was made with Tabularr 0.0.9-beta.'],
            // A build number of 0 is never above this build's, stamped or not.
            'an earlier build of this release' => [AppVersion::VERSION . '.0-beta', false, 'The preset was made with Tabularr ' . AppVersion::VERSION . '.0-beta.'],
            'a later build of this release' => [AppVersion::VERSION . '.99999999-beta', true, 'The preset was made with a later version, Tabularr ' . AppVersion::VERSION . '.99999999-beta.'],
            'a numbered channel' => ['9998.0.0-rc.1', true, 'The preset was made with a later version, Tabularr 9998.0.0-rc.1.'],
            'a later release' => ['9998.0.0', true, 'The preset was made with a later version, Tabularr 9998.0.0.'],
        ];
    }

    #[DataProvider('versions')]
    public function testTheSentenceSaysWhetherTheVersionIsLater(string $version, bool $later, string $sentence): void
    {
        $maker = PresetMaker::fromFile($version);

        self::assertNotNull($maker);
        self::assertSame([$later, $sentence], [$maker->isLater(), $maker->sentence()]);
    }

    /** @return array<string, array{mixed}> */
    public static function notVersions(): array
    {
        return [
            'none' => [null], 'a number' => [2], 'a list' => [['9.0.0']], 'no text' => [''], 'a word' => ['later'],
            'two parts' => ['9.0'], 'a fifth part' => ['9.0.0.1.2'], 'a line after it' => ["9.0.0\n"], 'markup' => ['9.0.0-<b>'],
            'a sentence' => ['9.0.0-beta. Download it at example'], 'a long number' => ['99999.0.0'], 'a reversing character' => ["9.0.0-\u{202E}beta"],
        ];
    }

    #[DataProvider('notVersions')]
    public function testAnythingElseIsNoMaker(mixed $value): void
    {
        self::assertNull(PresetMaker::fromFile($value));
    }
}

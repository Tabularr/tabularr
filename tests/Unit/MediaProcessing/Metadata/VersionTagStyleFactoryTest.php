<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\AppVersion;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins stored styles, preview overrides, enum fallbacks, and prefix validation. */
final class VersionTagStyleFactoryTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function renameFlags(): iterable
    {
        yield 'enabled' => [true];
        yield 'disabled' => [false];
    }

    #[DataProvider('renameFlags')]
    public function testStoredStyleReadsEverySettingAndTheRunFlag(bool $enabled): void
    {
        self::assertEquals(new VersionTagStyle($enabled, 'AbCd', VersionTagWrap::Parens, VersionTagPlacement::BeforeQuality, 'episode layout', 'movie layout'), $this->factory($enabled)->fromConfig());
    }

    public function testPreviewUsesStoredValuesAndAlwaysEnablesStamping(): void
    {
        self::assertEquals(new VersionTagStyle(true, 'AbCd', VersionTagWrap::Parens, VersionTagPlacement::BeforeQuality, 'episode layout', 'movie layout'), $this->factory(false)->fromPreviewFields([]));
    }

    public function testPreviewOverridesEveryPostedField(): void
    {
        self::assertEquals(new VersionTagStyle(true, 'Preview', VersionTagWrap::Dotted, VersionTagPlacement::End, '', 'posted movie'), $this->factory(false)->fromPreviewFields([
            'tasks.version_tag.prefix' => ' Preview ', 'tasks.version_tag.wrap' => 'dotted',
            'tasks.version_tag.placement' => 'end', 'library.sonarr_episode_filename_layout' => '',
            'library.radarr_movie_filename_layout' => 'posted movie',
        ]));
    }

    public function testUnknownEnumsFallBackWithoutChangingLayouts(): void
    {
        self::assertEquals(new VersionTagStyle(false, AppVersion::INITIALS, VersionTagWrap::Automatic, VersionTagPlacement::Automatic, 'ep', 'mv'), $this->factory(false)->make(false, '', 'unknown', 'unknown', 'ep', 'mv'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function prefixes(): iterable
    {
        yield 'trimmed' => [' AbCd ', 'AbCd'];
        yield 'maximum' => ['AbCdEfGh', 'AbCdEfGh'];
        yield 'minimum' => ['z', 'z'];
        foreach (['', '   ', 'AbCdEfGhi', 'ab1', 'a-b', 'é', "Ab\0c", '{Ab}'] as $index => $prefix) {
            yield 'invalid ' . $index => [$prefix, AppVersion::INITIALS];
        }
    }

    #[DataProvider('prefixes')]
    public function testPrefixIsTrimmedLettersWithinTheLengthLimit(string $input, string $expected): void
    {
        self::assertSame($expected, VersionTagStyleFactory::normalizePrefix($input));
    }

    /** Builds a factory whose settings differ so crossed keys change the result. */
    private function factory(bool $enabled): VersionTagStyleFactory
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => [
            'tasks.version_tag.prefix' => ' AbCd ', 'tasks.version_tag.wrap' => 'parens',
            'tasks.version_tag.placement' => 'before_quality', 'library.sonarr_episode_filename_layout' => 'episode layout',
            'library.radarr_movie_filename_layout' => 'movie layout',
        ][$key]);
        $options = self::createStub(RunOptions::class);
        $options->method('isUpdateVersionTag')->willReturn($enabled);
        return new VersionTagStyleFactory($config, $options);
    }
}

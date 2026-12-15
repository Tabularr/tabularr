<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Model\MountMap;
use App\Config\Model\NamingFormat;
use App\Core\Files\FittedFileName;
use App\Core\Files\LongNameFailure;
use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\TitleCutRules;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;

#[CoversClass(LongNamePolicy::class)]
final class LongNamePolicyTest extends TestCase
{
    /** An episode name of 300 bytes, whose title carries the excess. */
    private static function longEpisodeName(int $titleRepeat = 24): string
    {
        return 'Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', $titleRepeat)) . ' [WEBDL-1080p][x264]-GRP.mkv';
    }

    /** @return iterable<string, array{HostPlatform, LongNameMode}> */
    public static function automaticByHost(): iterable
    {
        yield 'Windows fits Windows paths' => [HostPlatform::Windows, LongNameMode::FitWindowsPaths];
        yield 'Linux fits file names' => [HostPlatform::Linux, LongNameMode::FitFileNames];
        yield 'macOS fits file names' => [HostPlatform::MacOs, LongNameMode::FitFileNames];
    }

    #[DataProvider('automaticByHost')]
    public function testAutomaticResolvesForTheHost(HostPlatform $platform, LongNameMode $expected): void
    {
        $policy = FixedLongNameConfig::policyOver(new FixedLongNameConfig(['library.long_names' => 'auto']), $platform);

        self::assertSame($expected, $policy->mode());
    }

    public function testAnUnknownStoredValueReadsAsAutomatic(): void
    {
        $policy = FixedLongNameConfig::policyOver(new FixedLongNameConfig(['library.long_names' => 'shorten_somehow']), HostPlatform::Linux);

        self::assertSame(LongNameMode::FitFileNames, $policy->mode());
    }

    public function testASavedChangeIsSeenOnTheNextCall(): void
    {
        $config = new FixedLongNameConfig(['library.long_names' => 'fit_file_names']);
        $policy = FixedLongNameConfig::policyOver($config, HostPlatform::Linux);
        $path = '/media/tv/Show/' . self::longEpisodeName();

        self::assertTrue($policy->fit($path)->isSuccess());

        $config->store('library.long_names', 'refuse');
        self::assertSame(LongNameMode::Refuse, $policy->mode());
        self::assertTrue($policy->fit($path)->isFailure());

        $config->storeWindowsPathLimit(400);
        self::assertSame(400, $policy->windowsPathLimit());
    }

    /** A task's own mode replaces the setting for that call, and the refusal names the option. */
    public function testAnOverrideReplacesTheSettingForOneCall(): void
    {
        $policy = FixedLongNameConfig::policy('fit_file_names');
        $path = '/media/tv/Show/' . self::longEpisodeName();

        $refused = $policy->fit($path, override: LongNameMode::Refuse);
        $fitted = $policy->fit($path);

        self::assertTrue($refused->isFailure());
        self::assertStringEndsWith(LongNamePolicy::TASK_OPTION_REFERENCE . '.', $refused->getMessage());
        self::assertSame(LongNameFailure::Refused, $refused->getFailureReason());
        self::assertTrue($fitted->isSuccess());
        self::assertTrue(FixedLongNameConfig::policy('refuse')->fit($path, override: LongNameMode::FitFileNames)->isSuccess());
        self::assertSame(LongNamePolicy::SETTINGS_REFERENCE, LongNamePolicy::reference(null));
        self::assertSame(LongNamePolicy::TASK_OPTION_REFERENCE, LongNamePolicy::reference(LongNameMode::Refuse));
    }

    public function testAFittingNameIsReturnedUnchanged(): void
    {
        $path = '/media/tv/Show/Show (2020) - S01E01 - Pilot [WEBDL-1080p]-GRP.mkv';

        $result = FixedLongNameConfig::policy()->fit($path);

        self::assertTrue($result->isSuccess());
        self::assertSame($path, $result->getValue());
    }

    public function testFitFileNamesCutsTheTitleAndKeepsTheFolder(): void
    {
        $folder = '/media/tv/Show (2020)/Season 01/';
        $name = self::longEpisodeName();
        self::assertGreaterThan(FittedFileName::MAX_LENGTH, strlen($name));

        $result = FixedLongNameConfig::policy()->fit($folder . $name);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $fitted = $result->getValue();
        self::assertStringStartsWith($folder, $fitted);
        self::assertLessThanOrEqual(FittedFileName::MAX_LENGTH, strlen(basename($fitted)));
        self::assertStringStartsWith('Show (2020) - S01E01 - Long Title', basename($fitted));
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', basename($fitted));
    }

    public function testRefuseNamesTheSettingAndTheName(): void
    {
        $name = self::longEpisodeName();

        $result = FixedLongNameConfig::policy('refuse')->fit('/media/tv/Show/' . $name);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The name ' . $name . ' cannot be written.', $result->getMessage());
        self::assertStringContainsString(LongNamePolicy::SETTINGS_REFERENCE, $result->getMessage());
    }

    public function testAPairedSidecarIsRefusedRatherThanCut(): void
    {
        $name = substr(self::longEpisodeName(), 0, -4) . '.en.srt';

        $result = FixedLongNameConfig::policy()->fit('/media/tv/Show/' . $name, pairedSidecar: true);

        self::assertTrue($result->isFailure());
    }

    public function testFitWindowsPathsMeasuresTheMappedClientPath(): void
    {
        $serverRoot = '/srv/storage/pool-01/media/' . str_repeat('deep/', 30);
        $name = 'Show (2020) - S01E01 - ' . str_pad('The Pilot Episode', 60, '!') . ' [WEBDL-1080p]-GRP.mkv';
        $path = $serverRoot . 'Show/' . $name;
        self::assertGreaterThan(259, strlen($path));

        $mapped = new FixedLongNameConfig(['library.long_names' => 'fit_windows_paths'], 259, new MountMap(['Z:' => $serverRoot]));
        self::assertSame($path, FixedLongNameConfig::policyOver($mapped, HostPlatform::Linux)->fit($path)->getValue(), 'Z:/Show/ and the name fit.');

        $unmapped = new FixedLongNameConfig(['library.long_names' => 'fit_windows_paths']);
        $fitted = FixedLongNameConfig::policyOver($unmapped, HostPlatform::Linux)->fit($path)->getValue();
        self::assertSame(259, strlen($fitted), 'An unmapped server path is measured as it is and cut to the limit.');
        self::assertStringStartsWith($serverRoot . 'Show/Show (2020) - S01E01 - The Pilot Episode', $fitted);
    }

    /**
     * Shorten Long Paths for Windows fits Windows paths to its own target whatever the setting says,
     * cutting the title at whole words, and a name that cannot fit has no fitted name.
     */
    public function testShortenAtWholeWordsUsesTheTargetWhateverTheSetting(): void
    {
        $path = '/media/tv/Show/Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 10)) . ' [WEBDL-1080p]-GRP.mkv';
        $policy = FixedLongNameConfig::policy('refuse', 300);
        $rules = new TitleCutRules(3, false, 3);

        $fitted = $policy->shortenAtWholeWords($path, [], false, 100, $rules);
        $refused = $policy->shortenAtWholeWords($path, [], false, 64, $rules);

        self::assertNotNull($fitted->fittedName);
        self::assertStringEndsWith('Long Title Long... [WEBDL-1080p]-GRP.mkv', $fitted->fittedName);
        self::assertLessThanOrEqual(100 - strlen('.en.forced'), $fitted->fittedPathUnits);
        self::assertNull($refused->fittedName);
        self::assertSame(64, $refused->pathLimit);
        self::assertSame(basename($path), $policy->shortenAtWholeWords($path, [], false, 400, $rules)->fittedName);
    }

    public function testFitFileNamesIgnoresThePathLength(): void
    {
        $path = '/srv/' . str_repeat('deep/', 60) . 'Show (2020) - S01E01 - Pilot [WEBDL-1080p]-GRP.mkv';

        self::assertSame($path, FixedLongNameConfig::policy()->fit($path)->getValue());
    }

    public function testExactNameRefusalAllowsTheLimitAndRefusesPastIt(): void
    {
        $atLimit = '/media/' . str_repeat('a', FittedFileName::MAX_LENGTH - 4) . '.mkv';
        $pastLimit = '/media/' . str_repeat('a', FittedFileName::MAX_LENGTH - 3) . '.mkv';

        self::assertSame('', LongNamePolicy::exactNameRefusal($atLimit));
        self::assertSame(
            sprintf('The name %s is ' . FittedFileName::measure(256, new NetworkShareLookup()->nameLengthUnit('/media')) . ', past the 255 a file name can hold.', basename($pastLimit)),
            LongNamePolicy::exactNameRefusal($pastLimit),
        );
    }

    public function testExactNameRefusalCountsBytesOffWindows(): void
    {
        // 126 two-byte characters and the extension are 256 bytes, though only 130 characters.
        $name = str_repeat('é', 126) . '.mkv';

        self::assertNotSame('', LongNamePolicy::exactNameRefusal('/media/' . $name, HostPlatform::Linux));
    }

    /** NTFS counts UTF-16 units, so the same name is put back exactly on a Windows host. */
    public function testExactNameRefusalCountsUtf16UnitsOnWindows(): void
    {
        self::assertSame('', LongNamePolicy::exactNameRefusal('C:/media/' . str_repeat('é', 126) . '.mkv', HostPlatform::Windows));
        self::assertSame('', LongNamePolicy::exactNameRefusal('C:/media/' . str_repeat('語', 251) . '.mkv', HostPlatform::Windows));
        self::assertStringContainsString('is 256 characters, past the 255', LongNamePolicy::exactNameRefusal('C:/media/' . str_repeat('語', 252) . '.mkv', HostPlatform::Windows));
    }

    /** A Windows host puts a name back on a network share only within 255 bytes, which the Linux server behind it holds. */
    public function testExactNameRefusalCountsBytesOnANetworkShareOnWindows(): void
    {
        $name = str_repeat('é', 126) . '.mkv';

        self::assertStringContainsString('is 256 bytes, past the 255', LongNamePolicy::exactNameRefusal('//nas/media/' . $name, HostPlatform::Windows));
        self::assertStringContainsString('is 256 bytes, past the 255', LongNamePolicy::exactNameRefusal('\\\\nas\\media\\' . $name, HostPlatform::Windows));
    }

    /**
     * A long name of a daily series is cut in its episode title, which the Daily Episode Format
     * finds, where a name no format matches loses the longest text in it, here its custom formats.
     */
    public function testADailyEpisodesNameIsCutByTheFormatOfItsSeries(): void
    {
        $config = new FixedLongNameConfig([
            'library.long_names' => 'fit_file_names',
            'library.sonarr_daily_episode_format' => '{Series Title} - {Air-Date} - {Episode Title} [{Quality Full}] {Custom Formats}',
        ]);
        $formats = trim(str_repeat('Studio Cut ', 14));
        $path = '/tv/Show/Late Show - 2024-03-15 - ' . trim(str_repeat('Guest ', 20)) . ' [WEBDL-1080p] ' . $formats . '.mkv';
        $cut = static function (?NamingFormat $format) use ($config, $path): string {
            $result = FixedLongNameConfig::policyOver($config, HostPlatform::Linux, format: $format)->fit($path);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertLessThanOrEqual(255, strlen(basename($result->getValue())));

            return $result->getValue();
        };

        self::assertStringStartsWith('/tv/Show/Late Show - 2024-03-15 - Guest', $cut(NamingFormat::DailyEpisode));
        self::assertStringEndsWith(' [WEBDL-1080p] ' . $formats . '.mkv', $cut(NamingFormat::DailyEpisode));
        self::assertStringNotContainsString($formats, $cut(null));
    }
}

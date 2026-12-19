<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Model\NamingFormat;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * Applies the `library.long_names` setting to a file name the app is about to write.
 *
 * The mode and the Windows Path Limit are read on every call, because a long-lived worker
 * must see a saved change on its next task. Only the file name changes. The folder is kept
 * exactly as given, because folder names belong to Sonarr, Radarr and the user.
 */
final class LongNamePolicy
{
    /**
     * The path a refusal names, in its mark, since task logs and file reports draw a name in its
     * mark. It is `NameMark::of(SettingsPath::FileNaming->then('Long Name Handling'))` written as a
     * constant, which `SettingsPathTest` checks.
     */
    public const string SETTINGS_REFERENCE = NameMark::OPEN . SettingsPath::FileNaming->value . SettingsPath::LATER_ARROW . "Long\u{00A0}Name\u{00A0}Handling" . NameMark::CLOSE;

    /** What a refusal names when a task's Long Name Handling option chose the mode rather than the setting. */
    public const string TASK_OPTION_REFERENCE = 'the ' . NameMark::OPEN . 'Long Name Handling' . NameMark::CLOSE . ' option of this task';

    public function __construct(
        private readonly Config            $config,
        private readonly AutomaticSettings $automatic,
        private readonly MountMapResolver  $mountMap,
        private readonly NamingFormatOfFile $namingFormats,
        private readonly FileNameShortener $shortener = new FileNameShortener(),
        private readonly WholeWordShortener $wholeWordShortener = new WholeWordShortener(),
    ) {}

    /** The mode in effect now, with Automatic resolved for this host. */
    public function mode(): LongNameMode
    {
        $stored = trim($this->config->settingString('library.long_names'));
        $resolved = $this->automatic->longNames()->value;
        if (SettingsRegistry::isAutoValue('library.long_names', $stored)) {
            return LongNameMode::from($resolved);
        }

        return LongNameMode::tryFrom($stored) ?? LongNameMode::from($resolved);
    }

    /** What a message about a name fitted under `$override` names as the source of its mode. */
    public static function reference(?LongNameMode $override): string
    {
        return $override === null ? self::SETTINGS_REFERENCE : self::TASK_OPTION_REFERENCE;
    }

    /** The client path length Fit Windows Paths fits to. */
    public function windowsPathLimit(): int
    {
        return $this->config->settingInt('library.windows_path_limit');
    }

    /**
     * The path `$path` is written under, with its file name fitted to the current mode.
     *
     * A video passes `$sidecarSuffixes`, the suffixes of its sidecars beyond its stem, so
     * room stays for each of them and for a standard `.en.forced.srt`. A sidecar passes
     * `$pairedSidecar`, which refuses rather than cuts, because a cut sidecar no longer pairs.
     * A task whose own option chose the mode passes it as `$override`, and the setting is
     * then not read.
     * An extracted track passes `$compoundExtension`, such as `track3.en.mka`, so its language
     * and track number are kept whole. A name with a conflict counter passes the counter and
     * what follows it, such as `2.mkv`, so the counter is kept too. A rename that wrote the titles
     * of the file's episodes into the name passes them as `$episodeTitles`.
     *
     * @param list<string>|null $sidecarSuffixes Null for a file that has no sidecars.
     * @return Result<string>
     */
    public function fit(
        string $path,
        ?array $sidecarSuffixes = null,
        bool $pairedSidecar = false,
        ?LongNameMode $override = null,
        ?string $compoundExtension = null,
        ?EpisodeTitles $episodeTitles = null,
    ): Result {
        $mode = $override ?? $this->mode();

        return $this->fitUnder($path, $sidecarSuffixes, $pairedSidecar, $mode, $this->windowsPathLimit(), self::reference($override), $compoundExtension, $episodeTitles);
    }

    /**
     * What `$path`'s file name becomes when its titles are cut at whole words until its client
     * path fits `$pathLimit` units, whatever the setting says, for Shorten Long Paths for Windows.
     * The folder is measured as the client sees it, through the library's path mappings, and the
     * name is counted in the unit of the folder as this host writes to it.
     *
     * @param list<string>|null $sidecarSuffixes Null for a file that has no sidecars.
     */
    public function shortenAtWholeWords(string $path, ?array $sidecarSuffixes, bool $pairedSidecar, int $pathLimit, TitleCutRules $rules): WholeWordFit
    {
        $name = basename($path);
        $folder = rtrim(substr($path, 0, strlen($path) - strlen($name)), '/\\');

        return $this->wholeWordShortener->fit(
            $this->mountMap->clientPathForMeasurement($folder),
            $name,
            $sidecarSuffixes,
            $pairedSidecar,
            $pathLimit,
            $this->namingFormat($path),
            $rules,
            $folder,
        );
    }

    /**
     * @param list<string>|null $sidecarSuffixes
     * @return Result<string>
     */
    private function fitUnder(
        string $path,
        ?array $sidecarSuffixes,
        bool $pairedSidecar,
        LongNameMode $mode,
        int $pathLimit,
        string $reference,
        ?string $compoundExtension,
        ?EpisodeTitles $episodeTitles,
    ): Result {
        $name = basename($path);
        $folder = substr($path, 0, strlen($path) - strlen($name));
        $measuredFolder = rtrim($folder, '/\\');

        $fitted = $this->shortener->fit(
            $measuredFolder,
            $name,
            $mode,
            $reference,
            $sidecarSuffixes,
            $pathLimit,
            $mode === LongNameMode::FitWindowsPaths ? $this->mountMap->clientPathForMeasurement($measuredFolder) : null,
            $this->namingFormat($path),
            $pairedSidecar,
            $compoundExtension,
            $episodeTitles,
        );
        if ($fitted->isFailure()) {
            return Result::fileSystemFailure('The name ' . LogText::name($name) . ' cannot be written. ' . $fitted->getMessage())
                ->withFailureReason(LongNameFailure::Refused)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $fittedPath = $folder . $fitted->getValue()->name;

        return Result::successWithString(
            $fittedPath,
            $fittedPath === $path ? 'The name fits.' : 'The name ' . LogText::name($name) . ' was shortened to ' . LogText::name(basename($fittedPath)) . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why a name the app restores exactly, such as a Restore or an Undo, cannot be written,
     * or '' when it fits. Those names are exempt from the mode and refused only past the
     * name limit, counted in the unit of the folder `$path` is in, so a Windows host counts a
     * name on a network share in bytes.
     */
    public static function exactNameRefusal(string $path, ?HostPlatform $host = null): string
    {
        $name = PathNormalizer::baseName($path);
        $unit = new NetworkShareLookup(platform: $host ?? HostPlatform::current())->nameLengthUnit(substr($path, 0, strlen($path) - strlen($name)));

        return FittedFileName::fits($name, $unit)
            ? ''
            : sprintf('The name %s is %s, past the %d a file name can hold.', $name, FittedFileName::measure(FittedFileName::length($name, $unit), $unit), FittedFileName::MAX_LENGTH);
    }

    /**
     * The naming format the name of the file at `$path` follows: the episode format of its series'
     * type for a file of a series in the library, and for any other file the Standard Episode
     * Format when its name holds an episode and the Standard Movie Format when it does not.
     */
    private function namingFormat(string $path): string
    {
        $format = $this->namingFormats->formatOf($path)
            ?? (preg_match('/\bS\d+E\d+/i', basename($path)) === 1 ? NamingFormat::StandardEpisode : NamingFormat::StandardMovie);

        return $this->config->settingString($format->key());
    }
}

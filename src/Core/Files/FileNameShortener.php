<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;

/** Fits a destination name without changing protected tokens or touching the filesystem. */
final class FileNameShortener
{
    private readonly NetworkShareLookup $shares;

    /**
     * @param ?HostPlatform $host the host that writes the name, the running one when null
     * @param ?NetworkShareLookup $shares tells a folder on a network share from one on a local
     *        drive, which decides the unit a name is counted in, and one for `$host` when null
     */
    public function __construct(?HostPlatform $host = null, ?NetworkShareLookup $shares = null)
    {
        $this->shares = $shares ?? new NetworkShareLookup(platform: $host ?? HostPlatform::current());
    }

    /**
     * Video suffixes reserve at least `.en.forced.srt`. The caller supplies its AppLink reference and mapped client folder.
     * A rename that wrote the titles of the file's episodes into the name passes them as
     * `$episodeTitles`, so a name whose titles hold the joiner is cut where one title ends.
     * @param list<string>|null $sidecarSuffixes Null identifies a file without paired sidecars. An empty list identifies a video.
     * @return Result<FittedMediaName>
     */
    public function fit(
        string $destinationFolder,
        string $desiredName,
        LongNameMode $mode,
        string $settingsReference,
        ?array $sidecarSuffixes = null,
        int $windowsPathLimit = WindowsLongPath::MAX_USABLE_LENGTH,
        ?string $clientFolder = null,
        string $namingFormat = '',
        bool $pairedSidecar = false,
        ?string $compoundExtension = null,
        ?EpisodeTitles $episodeTitles = null,
    ): Result {
        if ($desiredName === '' || str_contains($desiredName, '/') || str_contains($desiredName, "\0") || $windowsPathLimit < 1) {
            return Result::invalidArgumentFailure('A valid file name and a positive path limit are required.' . self::see($settingsReference), LogLevel::Error);
        }
        $clientFolder ??= $destinationFolder;
        $unit = $this->shares->nameLengthUnit($destinationFolder);
        $extension = pathinfo($desiredName, PATHINFO_EXTENSION);
        $extension = $extension === '' ? '' : '.' . $extension;
        [$reserveLength, $reserveUnits] = self::sidecarReserve($sidecarSuffixes, $extension, $unit);
        $measured = self::measure($desiredName, false, $clientFolder, $reserveLength, $reserveUnits, $unit);
        if ($this->fits($measured, $mode, $windowsPathLimit)) {
            return Result::successWithObject($measured);
        }
        if ($pairedSidecar) {
            $refusal = FittedFileName::refusal('sidecar', PathNormalizer::join($destinationFolder, $desiredName), $unit);
            return Result::fileSystemFailure(($refusal === '' ? $this->refusal($measured, $mode, $clientFolder, $windowsPathLimit, $unit) : $refusal) . self::see($settingsReference));
        }
        if ($mode === LongNameMode::Refuse) {
            return Result::fileSystemFailure($this->refusal($measured, $mode, $clientFolder, $windowsPathLimit, $unit) . self::see($settingsReference));
        }

        if (InvalidUtf8::isIn($desiredName)) {
            return Result::fileSystemFailure($this->refusal($measured, $mode, $clientFolder, $windowsPathLimit, $unit) . ' A name that is not UTF-8 text is never shortened.' . self::see($settingsReference));
        }

        $parts = ($episodeTitles === null ? null : FileNameTitle::aroundTitles($desiredName, $episodeTitles, $compoundExtension))
            ?? FileNameTitle::fromName($desiredName, $namingFormat, $compoundExtension);
        $minimumName = $desiredName;
        foreach ($this->shortenedNames($parts) as $minimumName) {
            $candidate = self::measure($minimumName, true, $clientFolder, $reserveLength, $reserveUnits, $unit);
            if ($this->fits($candidate, $mode, $windowsPathLimit)) {
                return Result::successWithObject($candidate);
            }
        }

        $second = FileNameTitle::beforeIdentity($minimumName, $parts);
        if ($second !== null) {
            foreach ($this->shortenedNames($second) as $name) {
                $candidate = self::measure($name, true, $clientFolder, $reserveLength, $reserveUnits, $unit);
                if ($this->fits($candidate, $mode, $windowsPathLimit)) {
                    return Result::successWithObject($candidate);
                }
            }
        }

        $reason = $second === null
            ? ' The protected tokens and minimum title cannot fit.'
            : ' The protected tokens and both minimum titles cannot fit.';

        return Result::fileSystemFailure($this->refusal($measured, $mode, $clientFolder, $windowsPathLimit, $unit) . $reason . self::see($settingsReference));
    }

    /**
     * The room a video keeps for the longest suffix of its sidecars and of a standard
     * `.en.forced.srt`, beyond its own `$extension`, in the unit the folder counts a name in and
     * in UTF-16 units of a Windows path, with the suffix that needs the most units. A file that
     * has no sidecars keeps none.
     *
     * @param list<string>|null $sidecarSuffixes Null identifies a file without paired sidecars.
     * @return array{int, int, string}
     */
    public static function sidecarReserve(?array $sidecarSuffixes, string $extension, NameLengthUnit $unit): array
    {
        $reserveLength = 0;
        $reserveUnits = 0;
        $widest = '';
        if ($sidecarSuffixes !== null) {
            foreach (['.en.forced.srt', ...$sidecarSuffixes] as $suffix) {
                $reserveLength = max($reserveLength, FittedFileName::length($suffix, $unit) - FittedFileName::length($extension, $unit));
                $units = MountMapResolver::utf16Length($suffix) - MountMapResolver::utf16Length($extension);
                if ($units > $reserveUnits) {
                    [$reserveUnits, $widest] = [$units, $suffix];
                }
            }
        }

        return [$reserveLength, $reserveUnits, $widest];
    }

    /**
     * Yields progressively shorter names with one ellipsis and whole UTF-8 characters.
     *
     * A name a template wrote for two or more episodes is cut as Sonarr's
     * `FileNameBuilder.GetEpisodeTitle` cuts its joined titles: the first and the last title
     * around the ellipsis, then the first title before it, then a cut of the first title. Two
     * titles skip the first form, because the first and the last title with the ellipsis are as
     * long as the joined titles, which did not fit.
     * @return \Generator<int, string>
     */
    private function shortenedNames(FileNameTitle $parts): \Generator
    {
        $titles = $parts->episodeTitles();
        $trim = ' ._-';
        $title = $parts->title;
        if ($titles !== []) {
            $trim = ' .';
            $title = $titles[0];
            if (count($titles) > 2) {
                yield $parts->before . rtrim($title, $trim) . '...' . $titles[count($titles) - 1] . $parts->after;
            }
            yield $parts->before . rtrim($title, $trim) . '...' . $parts->after;
        }
        $title = rtrim($title, $trim);
        for ($bytes = strlen($title) - 1; $bytes > 0; $bytes--) {
            $cut = rtrim(mb_strcut($title, 0, $bytes, 'UTF-8'), $trim);
            if (mb_strlen($cut, 'UTF-8') < $parts->minimum || $cut === '') {
                break;
            }
            yield $parts->before . $cut . '...' . $parts->after;
        }
    }

    /** The sentence that points a refusal at the setting or option that chose its mode. */
    private static function see(string $reference): string
    {
        return ' See ' . $reference . '.';
    }

    /** Measures the fitted component and its client path separately. */
    private static function measure(string $name, bool $shortened, string $folder, int $reserveLength, int $reserveUnits, NameLengthUnit $unit): FittedMediaName
    {
        return new FittedMediaName($name, $shortened, FittedFileName::length($name, $unit), MountMapResolver::utf16Length(PathNormalizer::join($folder, $name)), $reserveLength, $reserveUnits);
    }

    /** Both applicable budgets include the paired sidecar reserve. */
    private function fits(FittedMediaName $name, LongNameMode $mode, int $pathLimit): bool
    {
        return $name->nameLength + $name->reservedNameLength <= FittedFileName::MAX_LENGTH
            && ($mode !== LongNameMode::FitWindowsPaths || $name->clientPathUnits + $name->reservedPathUnits <= $pathLimit);
    }

    /** Refusals name the name's budget, and the path budget and folder length only where the mode checks the path. */
    private function refusal(FittedMediaName $name, LongNameMode $mode, string $folder, int $pathLimit, NameLengthUnit $unit): string
    {
        $bytes = sprintf(
            $unit === NameLengthUnit::Utf16Units
                ? 'The name needs %d characters including sidecars. Its limit is %d characters.'
                : 'The name needs %d UTF-8 bytes including sidecars. Its limit is %d bytes.',
            $name->nameLength + $name->reservedNameLength,
            FittedFileName::MAX_LENGTH,
        );
        if ($mode !== LongNameMode::FitWindowsPaths) {
            return $bytes;
        }

        return $bytes . sprintf(
            ' The client path needs %d UTF-16 units. Its limit is %d. The destination folder is %d UTF-16 units long.',
            $name->clientPathUnits + $name->reservedPathUnits,
            $pathLimit,
            MountMapResolver::utf16Length($folder),
        );
    }
}

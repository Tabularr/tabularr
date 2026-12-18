<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * A package the host's package manager installs for this app, named as every covered
 * distribution names it.
 *
 * {@see ToolPackage} is the vocabulary of the managed Windows downloads, and its case values
 * are directory names under the data root. This enum adds inotify-tools, which only a Linux
 * package manager provides, bzip2, which unpacks the speech language model on Linux, fswatch, the
 * macOS watcher Homebrew provides, and Tesseract, which every system's own packages provide. The
 * case value is the package name on Debian, Ubuntu, Fedora and EL9 alike, except Tesseract's, which
 * is Debian's, Ubuntu's, and openSUSE's `tesseract-ocr` and every other system's `tesseract`, and
 * `nameOn()` is the name a given host installs, which `HostPackageTest` pins.
 */
enum HostPackage: string
{
    case Ffmpeg       = 'ffmpeg';
    case MediaInfo    = 'mediainfo';
    case MkvToolNix   = 'mkvtoolnix';
    case InotifyTools = 'inotify-tools';
    case Bzip2        = 'bzip2';
    case Fswatch      = 'fswatch';
    case Tesseract    = 'tesseract-ocr';

    /** The package name this distribution's package manager installs. */
    public function nameOn(HostDistribution $distribution): string
    {
        return match (true) {
            $distribution === HostDistribution::Arch && $this === self::MkvToolNix => 'mkvtoolnix-cli',
            $distribution === HostDistribution::Homebrew && $this === self::MediaInfo => 'media-info',
            $this === self::Tesseract && $distribution !== HostDistribution::Debian && !$distribution->usesZypper() => 'tesseract',
            default => $this->value,
        };
    }

    /** The binary on PATH that says the package is installed. */
    public function binary(): string
    {
        return match ($this) {
            self::Ffmpeg       => 'ffmpeg',
            self::MediaInfo    => 'mediainfo',
            self::MkvToolNix   => 'mkvmerge',
            self::InotifyTools => 'inotifywait',
            self::Bzip2        => 'bzip2',
            self::Fswatch      => 'fswatch',
            self::Tesseract    => 'tesseract',
        };
    }

    /**
     * The package that carries one of the media tools a managed Windows download installs, or
     * Tesseract's program, or null for dovi_tool and the speech language model, which no package
     * manager carries and Tabularr installs on every system.
     */
    public static function forToolPackage(ToolPackage $package): ?self
    {
        return match ($package) {
            ToolPackage::Ffmpeg     => self::Ffmpeg,
            ToolPackage::MediaInfo  => self::MediaInfo,
            ToolPackage::MkvToolNix => self::MkvToolNix,
            ToolPackage::DoviTool, ToolPackage::SpeechLanguageModel => null,
            ToolPackage::Tesseract  => self::Tesseract,
        };
    }

    /**
     * The three media tools, the set Settings → Media Tools offers.
     *
     * @return list<self>
     */
    public static function mediaTools(): array
    {
        return [self::Ffmpeg, self::MediaInfo, self::MkvToolNix];
    }

    /**
     * These packages in case order, each once.
     *
     * @param list<self> $packages
     * @return list<self>
     */
    public static function ordered(array $packages): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn(self $case): bool => in_array($case, $packages, true),
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * The media tools part of a Linux package's install report: what is missing, what waits for
 * it, and the commands that install it on this distribution.
 *
 * It names only the tools that are missing. Where they come from and the commands that install
 * them are {@see HostPackageManager}'s, so the report says what Settings → Media Tools and the
 * watcher say. A host with no measured commands reads a sentence that says so. No installer
 * wraps a line, so every sentence here is wrapped to fit 80 columns.
 * `deploy/linux/verify-install.sh` T17 reads these lines.
 */
final readonly class PackageToolReport
{
    /** @var list<string> The binaries the report asks about, in the order it names them. */
    public const array BINARIES = ['ffmpeg', 'mediainfo', 'mkvmerge', 'inotifywait', 'bzip2', 'tesseract'];

    /** A line's width. With the indent and the four characters dnf 5 adds it is 80 columns. */
    private const int WIDTH = 74;


    /** Where copies kept elsewhere are set, with plain spaces, because a terminal prints the report. */
    private static function settingsHint(): string
    {
        return 'To use copies kept elsewhere, set their paths in ' . SettingsPath::Tools->plain() . NameMark::fromStars(', under *Custom Executable Paths*.');
    }

    /**
     * @param list<string> $missing The binaries from {@see self::BINARIES} that are not on PATH.
     */
    public function __construct(
        private HostPackageManager $packageManager,
        private array $missing,
    ) {}

    /**
     * The report's lines, empty when nothing is missing.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $packages = $this->missingPackages();
        if ($packages === []) {
            return [];
        }

        $lines = [
            ...$this->sentence(count($packages) === 1
                ? 'A media tool is missing. Tabularr runs without it, and this waits:'
                : 'Some media tools are missing. Tabularr runs without them, and these wait:'),
            '',
        ];
        foreach ($packages as $package) {
            $lines[] = '    ' . str_pad($package->binary(), 13) . $this->waitsFor($package);
        }
        $lines[] = '';

        $instruction = $this->packageManager->instruction($packages);
        if ($instruction->commands === []) {
            array_push($lines, ...$this->sentence($instruction->otherwise . '.'));
        } else {
            array_push($lines, ...$this->sentence($this->introduction($packages, count($instruction->commands))));
            $lines[] = '';
            foreach ($instruction->commands as $command) {
                $lines[] = '    ' . $command;
            }
        }

        // Each key question comes with the fingerprint of the key dnf shows, so a person compares
        // the two before answering y. One key stands alone, and several each stand beside the
        // name of their repository.
        $questions = $instruction->commands === [] ? '' : $this->packageManager->keyQuestions($packages);
        if ($questions !== '') {
            $lines[] = '';
            $keys = $this->packageManager->keyFingerprints($packages);
            if (count($keys) === 1) {
                array_push($lines, ...$this->sentence($questions . ' Accept the key only if it shows this fingerprint:'));
                $lines[] = '    ' . array_values($keys)[0]['fingerprint'];
            } else {
                array_push($lines, ...$this->sentence($questions . ' Accept a key only if it shows the fingerprint beside its repository here:'));
                foreach ($keys as $repository => $key) {
                    $lines[] = '    ' . str_pad($repository, 12) . $key['fingerprint'];
                }
            }
        }
        $lines[] = '';
        array_push($lines, ...$this->sentence(self::settingsHint()));

        return $lines;
    }

    /**
     * The sentence above the commands: where the tools come from when that is not the
     * distribution's own repositories, and what the commands do.
     *
     * @param list<HostPackage> $packages
     */
    private function introduction(array $packages, int $commands): string
    {
        $them = count($packages) === 1 ? 'it' : 'them';
        $sources = $this->packageManager->sources($packages);
        if ($sources === []) {
            return $commands === 1 ? "This command installs {$them}:" : "These commands install {$them}:";
        }

        $repository = match (true) {
            $this->packageManager->distribution === HostDistribution::Fedora => 'RPM Fusion',
            $this->packageManager->distribution->usesZypper()                => 'Packman',
            default                                                          => '',
        };
        if ($repository !== '') {
            $name = $this->packageManager->distribution->shortName();

            return "{$name}'s own ffmpeg cannot convert every format, so the full one comes from {$repository}."
                . " These commands add {$repository}, then install {$them}:";
        }

        $some = count($sources) < count($packages) ? 'some of them' : $them;

        return "This system's own repositories do not hold {$some}. " . implode('. ', $sources)
            . ". These commands add the repositories, then install {$them}:";
    }

    /** What the user cannot do until the package is installed. */
    private function waitsFor(HostPackage $package): string
    {
        return match ($package) {
            HostPackage::Ffmpeg       => 'converting files, and playing them in the browser',
            HostPackage::MediaInfo    => 'reading what is inside each file',
            HostPackage::MkvToolNix   => 'editing and extracting tracks in MKV files',
            HostPackage::InotifyTools,
            HostPackage::Fswatch      => 'noticing a changed file at once (scheduled scans still run)',
            HostPackage::Bzip2        => 'installing the speech language model',
            HostPackage::Tesseract    => 'reading picture subtitles as text',
        };
    }

    /** @return list<string> */
    private function sentence(string $sentence): array
    {
        return array_map(
            static fn(string $line): string => '  ' . $line,
            explode("\n", wordwrap($sentence, self::WIDTH)),
        );
    }

    /**
     * The packages whose binaries are missing, in {@see self::BINARIES} order, each once.
     *
     * @return list<HostPackage>
     */
    private function missingPackages(): array
    {
        return array_values(array_filter(
            HostPackage::cases(),
            fn(HostPackage $package): bool => in_array($package->binary(), $this->missing, true),
        ));
    }
}

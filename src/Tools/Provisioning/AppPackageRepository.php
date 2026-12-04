<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\AppVersion;

/**
 * Whether the package manager updates this install from the project's package repository.
 *
 * It reads the host's own configuration at each call, because a person may change it while the
 * server runs. A file it cannot read is no repository. Only the packages' program counts.
 */
final readonly class AppPackageRepository
{
    /** Where the packages install the program. */
    private const string PACKAGED_PROGRAM = '/opt/tabularr';

    /** The values apt reads as no in a field such as `Enabled`. */
    private const array APT_NO = ['no', 'false', 'without', 'off', 'disable', '0'];

    /** The values dnf and zypper read as no in an option such as `enabled`. */
    private const array RPM_NO = ['0', 'no', 'false', 'off'];

    /**
     * @param string $systemRoot What stands in front of each absolute path, '' on a real host.
     * @param string $machine    The processor as `uname -m` names it, '' for this computer's.
     */
    public function __construct(
        private string $systemRoot = '',
        private string $programRoot = __DIR__ . '/../../..',
        private string $machine = '',
    ) {}

    /** Whether the package manager of this kind of host updates this install from the repository. */
    public function isUsedOn(HostDistribution $distribution): bool
    {
        $program = realpath($this->systemRoot . self::PACKAGED_PROGRAM);
        if ($program === false || $program !== realpath($this->programRoot)) {
            return false;
        }

        return match (true) {
            $distribution === HostDistribution::Debian => $this->aptHasIt(),
            $distribution->usesDnf()                   => $this->rpmHasIt(
                '/etc/yum.repos.d',
                ['/usr/share/dnf5/repos.override.d', '/etc/dnf/repos.override.d'],
            ),
            $distribution->usesZypper()                => $this->rpmHasIt('/etc/zypp/repos.d', []),
            default                                    => false,
        };
    }

    /** Whether an enabled source of apt names the repository. */
    private function aptHasIt(): bool
    {
        foreach ([...$this->files('/etc/apt', 'sources.list'), ...$this->files('/etc/apt/sources.list.d', '*.list')] as $file) {
            foreach ($this->lines($file) as $line) {
                // apt reads a line only up to its comment.
                if (preg_match('/^\s*deb\s/', $line) === 1 && $this->namesIt(explode('#', $line, 2)[0])) {
                    return true;
                }
            }
        }
        foreach ($this->files('/etc/apt/sources.list.d', '*.sources') as $file) {
            foreach ($this->aptStanzas($this->lines($file)) as $stanza) {
                $types = preg_split('/\s+/', strtolower($stanza['types'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                if (in_array('deb', $types === false ? [] : $types, true)
                    && $this->namesIt($stanza['uris'] ?? '')
                    && $this->isForThisComputer($stanza['architectures'] ?? '')
                    && !in_array(strtolower($stanza['enabled'] ?? 'yes'), self::APT_NO, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The stanzas of a deb822 file, each as its fields by their lower-case names.
     *
     * @param list<string> $lines
     * @return list<array<string, string>>
     */
    private function aptStanzas(array $lines): array
    {
        $stanzas = [[]];
        $field = '';
        foreach ($lines as $line) {
            if (trim($line) === '') {
                $stanzas[] = [];
                $field = '';
                continue;
            }
            if (str_starts_with($line, '#')) {
                continue;
            }
            $last = array_key_last($stanzas);
            if (preg_match('/^([^\s:]+):(.*)$/', $line, $matches) === 1) {
                $field = strtolower($matches[1]);
                $stanzas[$last][$field] = trim($matches[2]);
            } elseif ($field !== '') {
                $stanzas[$last][$field] = trim($stanzas[$last][$field] . ' ' . trim($line));
            }
        }

        return $stanzas;
    }

    /**
     * Whether an enabled repository of dnf or zypper names this one.
     *
     * @param list<string> $overrideFolders dnf5 keeps what a person changes about a repository in
     *                                      files of their own, and the last one wins.
     */
    private function rpmHasIt(string $folder, array $overrideFolders): bool
    {
        // A file hides one of the same name in a folder before it.
        $files = [];
        foreach ($overrideFolders as $overrideFolder) {
            foreach ($this->files($overrideFolder, '*.repo') as $file) {
                $files[basename($file)] = $file;
            }
        }
        ksort($files);
        $overrides = [];
        foreach ($files as $file) {
            $overrides = [...$overrides, ...$this->rpmSections($this->lines($file))];
        }

        foreach ($this->files($folder, '*.repo') as $file) {
            foreach ($this->rpmSections($this->lines($file)) as [$id, $options]) {
                foreach ($overrides as [$pattern, $changed]) {
                    if (fnmatch($pattern, $id)) {
                        $options = [...$options, ...$changed];
                    }
                }
                if ($this->namesIt($options['baseurl'] ?? '')
                    && !in_array(strtolower($options['enabled'] ?? '1'), self::RPM_NO, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The sections of a `.repo` file, each as its name and its options.
     *
     * @param list<string> $lines
     * @return list<array{string, array<string, string>}>
     */
    private function rpmSections(array $lines): array
    {
        $names = [];
        $options = [];
        $option = '';
        foreach ($lines as $line) {
            if (trim($line) === '' || preg_match('/^\s*[#;]/', $line) === 1) {
                continue;
            }
            if (preg_match('/^\[([^]]+)]/', $line, $matches) === 1) {
                $names[] = $matches[1];
                $options[] = [];
                $option = '';
                continue;
            }
            $last = array_key_last($options);
            if ($last === null) {
                continue;
            }
            if (preg_match('/^([^\s=]+)\s*=(.*)$/', $line, $matches) === 1) {
                $option = strtolower($matches[1]);
                $options[$last][$option] = trim($matches[2]);
            } elseif ($option !== '' && preg_match('/^\s/', $line) === 1) {
                $options[$last][$option] = ($options[$last][$option] ?? '') . ' ' . trim($line);
            }
        }

        $sections = [];
        foreach ($names as $index => $name) {
            $sections[] = [$name, $options[$index]];
        }

        return $sections;
    }

    /** Whether apt reads a source with this list of architectures here. An empty one is for all. */
    private function isForThisComputer(string $architectures): bool
    {
        $machine = strtolower($this->machine === '' ? php_uname('m') : $this->machine);
        $own = in_array($machine, ['aarch64', 'arm64'], true) ? 'arm64' : 'amd64';
        $listed = preg_split('/[\s,]+/', strtolower($architectures), -1, PREG_SPLIT_NO_EMPTY);

        return $listed === false || $listed === [] || in_array($own, $listed, true);
    }

    /** Whether a list of addresses names the repository, also through a proxy that keeps its host in the path. */
    private function namesIt(string $addresses): bool
    {
        return preg_match('~/' . preg_quote(AppVersion::PACKAGE_HOST, '~') . '(?=[/:\s]|$)~i', $addresses) === 1;
    }

    /** @return list<string> The files of a folder that match, without the names apt ignores. */
    private function files(string $folder, string $pattern): array
    {
        $files = glob($this->systemRoot . $folder . '/' . $pattern);

        return array_values(array_filter(
            $files === false ? [] : $files,
            static fn(string $file): bool => preg_match('/^[A-Za-z0-9_.-]+$/D', basename($file)) === 1,
        ));
    }

    /** @return list<string> The lines of a file, or none when it cannot be read. */
    private function lines(string $file): array
    {
        $text = @is_readable($file) ? (string) @file_get_contents($file) : '';
        $lines = preg_split('/\R/', $text);

        return $lines === false ? [] : $lines;
    }
}

<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * The kind of host this app runs on, as far as installing a package goes.
 *
 * Each case is a set of hosts that one list of commands installs the tools on. EL8 and EL9
 * carry none of the tools in their base repositories, and RHEL 8 and 9 differ from their
 * rebuilds only in where `epel-release` comes from. Arch is `ID=arch` alone, because its
 * derivatives were not measured. openSUSE is Leap 15 and 16 and Tumbleweed by `ID`, whose
 * Packman trees differ. `Homebrew` is macOS, where the tools come from Homebrew and never from
 * root. `Uncovered` is every Linux host whose commands were not measured, EL10 and Manjaro
 * among them, and it gets a sentence rather than another host's commands.
 */
enum HostDistribution: string
{
    case Debian    = 'debian';
    case Fedora    = 'fedora';
    case El8       = 'el8';
    case Rhel8     = 'rhel8';
    case El9       = 'el9';
    case Rhel9     = 'rhel9';
    case Arch      = 'arch';
    case OpenSuseLeap       = 'opensuse-leap';
    case OpenSuseTumbleweed = 'opensuse-tumbleweed';
    case Container = 'container';
    case Windows   = 'windows';
    case Homebrew  = 'homebrew';
    case Uncovered = 'uncovered';

    /** The Linux distribution an os-release file describes, outside a container. */
    public static function fromOsRelease(string $contents): self
    {
        $fields = self::osReleaseFields($contents);
        $id = $fields['ID'] ?? '';
        $like = preg_split('/\s+/', $fields['ID_LIKE'] ?? '', -1, PREG_SPLIT_NO_EMPTY);
        $like = $like === false ? [] : $like;

        if (in_array($id, ['debian', 'ubuntu'], true) || array_intersect(['debian', 'ubuntu'], $like) !== []) {
            return self::Debian;
        }
        if ($id === 'fedora') {
            return self::Fedora;
        }
        if ($id === 'arch') {
            return self::Arch;
        }
        if ($id === 'opensuse-tumbleweed') {
            return self::OpenSuseTumbleweed;
        }

        $major = explode('.', $fields['VERSION_ID'] ?? '', 2)[0];
        if ($id === 'opensuse-leap') {
            return in_array($major, ['15', '16'], true) ? self::OpenSuseLeap : self::Uncovered;
        }
        if ($major !== '8' && $major !== '9') {
            return self::Uncovered;
        }
        if ($id === 'rhel') {
            return $major === '8' ? self::Rhel8 : self::Rhel9;
        }
        if (!in_array('rhel', $like, true)) {
            return self::Uncovered;
        }

        return $major === '8' ? self::El8 : self::El9;
    }

    /**
     * The `KEY=value` pairs of an os-release file, with one level of quoting removed.
     *
     * @return array<string, string>
     */
    public static function osReleaseFields(string $contents): array
    {
        $fields = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $matches) !== 1) {
                continue;
            }
            $fields[$matches[1]] = trim($matches[2], "\"'");
        }

        return $fields;
    }

    /** Whether this is EL8, EL9 or RHEL 8 or 9, whose tools all come from outside the base repositories. */
    public function isEnterpriseLinux(): bool
    {
        return $this === self::El8 || $this === self::Rhel8 || $this === self::El9 || $this === self::Rhel9;
    }

    /** Whether this is EL8 or RHEL 8, whose repositories have their own addresses. */
    public function isEnterpriseLinux8(): bool
    {
        return $this === self::El8 || $this === self::Rhel8;
    }

    /** Whether this is RHEL itself, whose own repositories do not carry `epel-release`. */
    public function isRhel(): bool
    {
        return $this === self::Rhel8 || $this === self::Rhel9;
    }

    /** Whether dnf installs this host's packages. */
    public function usesDnf(): bool
    {
        return $this === self::Fedora || $this->isEnterpriseLinux();
    }

    /** Whether zypper installs this host's packages. */
    public function usesZypper(): bool
    {
        return $this === self::OpenSuseLeap || $this === self::OpenSuseTumbleweed;
    }

    /** The short name the `.rpm` report uses for the distribution, or '' when it has none. */
    public function shortName(): string
    {
        return match ($this) {
            self::Fedora                                   => 'Fedora',
            self::El8, self::Rhel8                         => 'EL8',
            self::El9, self::Rhel9                         => 'EL9',
            self::OpenSuseLeap, self::OpenSuseTumbleweed   => 'openSUSE',
            default                                        => '',
        };
    }
}

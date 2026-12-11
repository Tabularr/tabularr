<?php

declare(strict_types=1);

namespace Site\Releases;

use Site\Content\RepositoryText;
use Site\View\SiteUrls;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The current version and its platforms, read from `content/releases.yaml`.
 *
 * The download page and the home page's download band show it. `SiteReleasesTest` holds the
 * file to `KEYS`, `Platform::KEYS` and `ReleaseFile::KEYS`.
 */
final readonly class Releases
{
    public const string FILE = 'releases.yaml';

    /** @var array<string, Fields::*> */
    public const array KEYS = [
        'version'   => Fields::TEXT,
        'label'     => Fields::TEXT,
        'checksums' => Fields::BLANK,
        'repository' => Fields::OPTIONAL,
        'presets'   => Fields::OPTIONAL,
        'feedback'  => Fields::OPTIONAL,
        'platforms' => Fields::LIST,
    ];

    /**
     * @param string         $label     The version as a visitor reads it, written as the release is named, such as `0.1.0-beta`.
     * @param string         $checksums The URL of the release's `SHA256SUMS`, or blank.
     * @param list<Platform> $platforms
     */
    public function __construct(
        public string $version,
        public string $label,
        public string $checksums,
        public array $platforms,
    ) {}

    /**
     * Reads the file from a content folder. Returns the releases, or what is wrong with them.
     *
     * @return self|list<string>
     */
    public static function load(string $contentDir): self|array
    {
        try {
            $data = Yaml::parseFile($contentDir . '/' . self::FILE);
        } catch (ParseException $e) {
            return [self::FILE . ' is not valid YAML: ' . $e->getMessage()];
        }

        return self::from($data);
    }

    /**
     * Whether the package repositories are live, which is when the file gives their address.
     */
    public static function repositoryIsLive(string $contentDir): bool
    {
        try {
            $data = is_file($contentDir . '/' . self::FILE) ? Yaml::parseFile($contentDir . '/' . self::FILE) : null;
        } catch (ParseException) {
            return false;
        }

        return is_array($data) && Fields::text($data, 'repository') !== '';
    }

    /**
     * Whether the preset website is up, which is when the file gives its address.
     */
    public static function presetsAreLive(string $contentDir): bool
    {
        return self::isGiven($contentDir, 'presets');
    }

    /**
     * Whether the feedback form is up, which is when the file gives its address.
     */
    public static function feedbackIsLive(string $contentDir): bool
    {
        return self::isGiven($contentDir, 'feedback');
    }

    private static function isGiven(string $contentDir, string $key): bool
    {
        try {
            $data = is_file($contentDir . '/' . self::FILE) ? Yaml::parseFile($contentDir . '/' . self::FILE) : null;
        } catch (ParseException) {
            return false;
        }

        return is_array($data) && Fields::text($data, $key) !== '';
    }

    /**
     * @return self|list<string>
     */
    public static function from(mixed $data): self|array
    {
        $problems = Fields::check($data, self::KEYS, self::FILE);
        if ($problems !== [] || !is_array($data) || !is_array($data['platforms'])) {
            return $problems;
        }
        $repository = Fields::text($data, 'repository');
        if ($repository !== '' && !Platform::isDownloadUrl($repository)) {
            $problems[] = self::FILE . ' has a "repository" that is not an https URL';
        }
        foreach (['presets' => SiteUrls::PRESETS, 'feedback' => SiteUrls::FEEDBACK] as $key => $address) {
            if (!in_array(Fields::text($data, $key), ['', $address], true)) {
                $problems[] = self::FILE . ' has a "' . $key . '" that is not ' . $address;
            }
        }

        $platforms = [];
        foreach ($data['platforms'] as $i => $entry) {
            $where = sprintf('%s platform %d', self::FILE, (int) $i + 1);
            if (is_array($entry) && is_string($entry['steps'] ?? null)) {
                foreach (RepositoryText::problems($entry['steps']) as $problem) {
                    $problems[] = $where . ' has steps where ' . $problem;
                }
                $entry['steps'] = RepositoryText::apply($entry['steps'], $repository !== '');
            }
            $platform = Platform::from($entry, $where);
            if (is_array($platform)) {
                $problems = [...$problems, ...$platform];
            } elseif (isset($platforms[$platform->id])) {
                $problems[] = sprintf('%s names the platform "%s" twice', self::FILE, $platform->id);
            } else {
                $platforms[$platform->id] = $platform;
            }
        }

        if ($platforms === [] && $problems === []) {
            $problems[] = self::FILE . ' lists no platform';
        }
        if (Fields::text($data, 'checksums') !== '' && !Platform::isDownloadUrl(Fields::text($data, 'checksums'))) {
            $problems[] = self::FILE . ' has a "checksums" that is not an https URL';
        }

        if ($problems !== []) {
            return $problems;
        }

        return new self(
            Fields::text($data, 'version'),
            Fields::text($data, 'label'),
            Fields::text($data, 'checksums'),
            array_values($platforms),
        );
    }
}

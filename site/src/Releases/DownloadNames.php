<?php

declare(strict_types=1);

namespace Site\Releases;

/**
 * Fills `{file:deb}` in a page's commands with the exact name of the published file.
 *
 * The key is a platform of `releases.yaml`. Before a release, and in the app's help, which must
 * not name one release's file, it becomes a placeholder the reader replaces. It is filled before
 * the page is parsed, so it works inside a code block.
 */
final readonly class DownloadNames
{
    private const string PATTERN = '/\{file:([a-z][a-z0-9-]*)\}/';

    /** What each platform's file ends in, which the placeholder keeps. */
    private const array ENDINGS = [
        'windows'  => 'exe',
        'macos'    => 'dmg',
        'deb'      => 'deb',
        'rpm'      => 'rpm',
        'opensuse' => 'rpm',
        'arch'     => 'pkg.tar.zst',
    ];

    /**
     * @param array<string, string> $names The published file's name by platform.
     */
    private function __construct(private array $names) {}

    public static function unpublished(): self
    {
        return new self([]);
    }

    /**
     * The names `releases.yaml` publishes, or none when the file has a problem, which
     * `SiteReleasesTest` names.
     */
    public static function load(string $contentDir): self
    {
        $releases = is_file($contentDir . '/' . Releases::FILE) ? Releases::load($contentDir) : [];

        return $releases instanceof Releases ? self::of($releases) : self::unpublished();
    }

    public static function of(Releases $releases): self
    {
        $names = [];
        foreach ($releases->platforms as $platform) {
            if ($platform->files !== []) {
                $names[$platform->id] = $platform->files[0]->name;
            }
        }

        return new self($names);
    }

    /**
     * The text with every name filled in, and a problem for each key no platform has.
     *
     * @return array{text: string, problems: list<string>}
     */
    public function fill(string $text): array
    {
        $problems = [];
        $filled = preg_replace_callback(self::PATTERN, function (array $match) use (&$problems): string {
            $ending = self::ENDINGS[$match[1]] ?? null;
            if ($ending === null) {
                $problems[] = 'names the file of "' . $match[1] . '", which no platform has';

                return $match[0];
            }

            return $this->names[$match[1]] ?? '[[the-file-you-saved.' . $ending . ']]';
        }, $text);

        return ['text' => $filled ?? $text, 'problems' => $problems];
    }
}

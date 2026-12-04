<?php

declare(strict_types=1);

namespace Site\Content;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Holds the screenshots, the pages that show them and the scenarios that take them to each other.
 *
 * A page names a shot as `shot:name` in its Markdown. A template names it as
 * `shots/dark/name.jpg`, or through `Shots::frameHtml('name', …)` or `imageHtml()`. A scenario in
 * `shots/` takes it with `shot("name", …)`, and a shot of another service, such as a Discord
 * message, is an entry of `shots/service-shots.json` instead. The files live in
 * `public/shots/dark/` and `public/shots/light/`.
 */
final readonly class ShotChecker
{
    private const string NAME = '[a-z0-9]+(?:-[a-z0-9]+)*';

    private const array THEMES = ['dark', 'light'];

    /** The list of shots taken from another service, which no scenario takes. */
    public const string SERVICE_SHOTS = 'shots/service-shots.json';

    /** The fields each entry of the list holds, each a string that is not empty. */
    private const array SERVICE_FIELDS = ['name', 'service', 'shows', 'taken', 'text'];

    /**
     * @param string $siteRoot The folder holding `content/`, `templates/`, `shots/` and `public/`.
     */
    public function __construct(
        private string $siteRoot,
    ) {}

    /**
     * Every fault but a missing file: a file no page shows, a file with no twin in the other
     * theme, a shot nothing takes, a shot taken twice, a malformed service entry, and a stray
     * file.
     *
     * @return list<string> One line per problem.
     */
    public function check(): array
    {
        $pages     = $this->pageShots();
        $scenarios = $this->scenarioShots();
        $services  = $this->serviceShots();
        $files     = $this->shotFiles();
        $problems  = [...$files['strays'], ...$this->serviceProblems()];

        foreach (self::THEMES as $theme) {
            $other = $theme === 'dark' ? 'light' : 'dark';
            foreach ($files[$theme] as $name) {
                if (!isset($pages[$name])) {
                    $problems[] = sprintf('public/shots/%s/%s.jpg is a shot no page shows', $theme, $name);
                }
                if (!in_array($name, $files[$other], true)) {
                    $problems[] = sprintf('public/shots/%s/%s.jpg has no twin in public/shots/%s/', $theme, $name, $other);
                }
            }
        }

        foreach ($pages as $name => $shownBy) {
            if (!isset($scenarios[$name]) && !isset($services[$name])) {
                $problems[] = sprintf('%s shows the shot %s, and no scenario in shots/ takes it nor %s lists it', $shownBy[0], $name, self::SERVICE_SHOTS);
            }
        }

        foreach ($scenarios as $name => $takenBy) {
            if (count($takenBy) > 1) {
                $problems[] = sprintf('the shot %s is taken by more than one scenario: %s', $name, implode(', ', $takenBy));
            }
            if (isset($services[$name])) {
                $problems[] = sprintf('the shot %s is taken by %s and listed in %s', $name, $takenBy[0], self::SERVICE_SHOTS);
            }
        }

        foreach (array_keys($services) as $name) {
            if (!isset($pages[$name])) {
                $problems[] = sprintf('%s lists the shot %s, which no page shows', self::SERVICE_SHOTS, $name);
            }
        }

        return $problems;
    }

    /**
     * Every shot a page shows that has no file in one theme or both, of the named shots only
     * when `$names` is given.
     *
     * @param list<string>|null $names
     * @return list<string> One line per missing file.
     */
    public function missing(?array $names = null): array
    {
        $files    = $this->shotFiles();
        $problems = [];
        foreach ($this->pageShots() as $name => $shownBy) {
            if ($names !== null && !in_array($name, $names, true)) {
                continue;
            }
            foreach (self::THEMES as $theme) {
                if (!in_array($name, $files[$theme], true)) {
                    $problems[] = sprintf('%s shows the shot %s, which has no file in public/shots/%s/', $shownBy[0], $name, $theme);
                }
            }
        }

        return $problems;
    }

    /**
     * @return array<string, list<string>> The files that show each shot, by shot name.
     */
    public function pageShots(): array
    {
        $shots = [];
        foreach ($this->files('content', 'md') as $file) {
            $this->collect($shots, $file, '~\]\(shot:(' . self::NAME . ')[\s)]~');
        }
        foreach ($this->files('templates', 'php') as $file) {
            $this->collect($shots, $file, '~shots/(?:dark|light)/(' . self::NAME . ')\.jpg~');
            $this->collect($shots, $file, '~\b(?:frame|image)Html\(\s*["\'](' . self::NAME . ')["\']~');
        }
        ksort($shots);

        return $shots;
    }

    /**
     * @return array<string, list<string>> The scenario files that take each shot, by shot name.
     */
    public function scenarioShots(): array
    {
        $shots = [];
        foreach ($this->files('shots', 'mjs') as $file) {
            if (str_ends_with($file, '.spec.mjs')) {
                $this->collect($shots, $file, '~\bshot\(\s*["\'](' . self::NAME . ')["\']~');
            }
        }
        ksort($shots);

        return $shots;
    }

    /**
     * The entries of the service shot list that hold every field, by shot name.
     *
     * @return array<string, array<string, string>>
     */
    public function serviceShots(): array
    {
        $shots = [];
        foreach ($this->serviceEntries() ?? [] as $entry) {
            if (is_array($entry) && $this->serviceEntryProblem($entry) === null) {
                /** @var array<string, string> $entry */
                $shots[$entry['name']] = $entry;
            }
        }
        ksort($shots);

        return $shots;
    }

    /**
     * The service shot list as written, an empty list when the file is absent.
     *
     * @return list<mixed>|null Null when the file holds no JSON list.
     */
    private function serviceEntries(): ?array
    {
        $file = $this->siteRoot . '/' . self::SERVICE_SHOTS;
        if (!is_file($file)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : null;
    }

    /** @return list<string> One line per malformed or repeated entry of the service shot list. */
    private function serviceProblems(): array
    {
        $entries = $this->serviceEntries();
        if ($entries === null) {
            return [self::SERVICE_SHOTS . ' is not a JSON list'];
        }
        $problems = [];
        $seen = [];
        foreach ($entries as $index => $entry) {
            $problem = $this->serviceEntryProblem($entry);
            if ($problem !== null) {
                $problems[] = sprintf('entry %d of %s %s', $index + 1, self::SERVICE_SHOTS, $problem);
                continue;
            }
            /** @var array{name: string} $entry */
            if (isset($seen[$entry['name']])) {
                $problems[] = sprintf('%s lists the shot %s more than once', self::SERVICE_SHOTS, $entry['name']);
            }
            $seen[$entry['name']] = true;
        }

        return $problems;
    }

    /** Why one entry of the service shot list is malformed, or null when it holds every field. */
    private function serviceEntryProblem(mixed $entry): ?string
    {
        if (!is_array($entry)) {
            return 'is not an object';
        }
        foreach (self::SERVICE_FIELDS as $field) {
            $value = $entry[$field] ?? null;
            if (!is_string($value) || trim($value) === '') {
                return 'has no ' . $field;
            }
        }
        $name = is_string($entry['name']) ? $entry['name'] : '';
        if (preg_match('~^' . self::NAME . '$~', $name) !== 1) {
            return 'names "' . $name . '", which is not a shot name';
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $shots
     */
    private function collect(array &$shots, string $file, string $pattern): void
    {
        $relative = substr($file, strlen($this->siteRoot) + 1);
        preg_match_all($pattern, (string) file_get_contents($file), $matches);
        foreach (array_unique($matches[1]) as $name) {
            $shots[$name][] = $relative;
        }
    }

    /**
     * @return array{dark: list<string>, light: list<string>, strays: list<string>}
     */
    private function shotFiles(): array
    {
        $found = ['dark' => [], 'light' => [], 'strays' => []];
        $root  = $this->siteRoot . '/public/shots';
        foreach ($this->files('public/shots', null) as $file) {
            $relative = substr($file, strlen($root) + 1);
            if (preg_match('~^(dark|light)/(' . self::NAME . ')\.jpg$~', $relative, $m) === 1) {
                $found[$m[1]][] = $m[2];
            } else {
                $found['strays'][] = 'public/shots/' . $relative . ' is not a shot, which is dark/ or light/ and name.jpg';
            }
        }
        sort($found['dark']);
        sort($found['light']);

        return $found;
    }

    /**
     * @return list<string> Every file under the folder with the extension, or every file for null.
     */
    private function files(string $folder, ?string $extension): array
    {
        $dir = $this->siteRoot . '/' . $folder;
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $entry) {
            if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
                continue;
            }
            if ($extension === null || $entry->getExtension() === $extension) {
                $files[] = str_replace('\\', '/', $entry->getPathname());
            }
        }
        sort($files);

        return $files;
    }
}

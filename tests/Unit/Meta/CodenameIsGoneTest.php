<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use Tests\Support\Docs\DocsTree;

/**
 * The tracked tree names neither the codename Media Browser nor the term media library.
 *
 * Every spelling of either is matched case-insensitively, including one wrapped across a line
 * break. A line may keep an exact string that {@see ALLOWLIST} lists for its file with a
 * reason, such as a Jellyfin header or a captured log line. {@see WHOLE_FILES} and the records
 * under `docs/` are history and are not read.
 */
final class CodenameIsGoneTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** Every spelling: media browser, media-browser, media_browser, MediaBrowser and the four library forms. */
    private const string SPELLING = '/media[ _-]?(?:browser|library)/i';

    /** The tree tracks about 9,000 files, so a shorter list means the scan is not reading it. */
    private const int TRACKED_FLOOR = 4000;

    /** Per file, the exact strings a line may keep and why, removed case-insensitively before matching. */
    private const string ALLOWLIST = 'tests/Fixtures/codename-allowlist.json';

    /** Files that are not read, each with its reason. */
    private const array WHOLE_FILES = [
        'tests/Unit/Meta/CodenameIsGoneTest.php' => 'This file spells the codename in order to ban it.',
        self::ALLOWLIST => 'The allowlist spells every string it keeps.',
    ];

    public function testTheTreeNamesNeitherTheCodenameNorTheMediaLibraryTerm(): void
    {
        $tracked = $this->trackedFiles();
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked), 'git ls-files returned only ' . count($tracked) . ' paths.');

        $allowlist = $this->allowlist();
        $docs = new DocsTree(self::REPO_ROOT);
        $offenders = [];
        foreach ($tracked as $file) {
            if (isset(self::WHOLE_FILES[$file]) || $docs->isRecord($file)) {
                continue;
            }
            $contents = $this->textOf($file);
            if ($contents === null) {
                continue;
            }
            foreach ($this->hitsIn($contents, array_keys($allowlist[$file] ?? [])) as $hit) {
                $offenders[] = $file . ':' . $hit;
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These lines name the codename or the media library term. Write Tabularr for the product,\n"
            . "Media Table for the page and library for the user's collection. A Jellyfin header, a\n"
            . "captured output or another recorded string goes in " . self::ALLOWLIST . " with its reason.\n  "
            . implode("\n  ", $offenders),
        );
    }

    public function testEveryAllowlistEntryStillMatchesItsFile(): void
    {
        $stale = [];
        foreach ($this->allowlist() as $file => $entries) {
            $contents = $this->textOf($file);
            foreach ($entries as $literal => $reason) {
                if ($reason === '') {
                    $stale[] = $file . ': ' . $literal . ' has no reason';
                } elseif ($contents === null || stripos($contents, $literal) === false) {
                    $stale[] = $file . ': ' . $literal;
                } elseif (preg_match(self::SPELLING, $literal) !== 1) {
                    $stale[] = $file . ': ' . $literal . ' carries no banned spelling';
                }
            }
        }

        foreach (array_keys(self::WHOLE_FILES) as $file) {
            if (!is_file(self::REPO_ROOT . '/' . $file)) {
                $stale[] = $file . ' does not exist';
            }
        }

        self::assertSame([], $stale, "These allowlist entries no longer match, so remove them:\n" . implode("\n", $stale));
    }

    /**
     * Every banned spelling in `$contents`, as `line: spelling: text`.
     *
     * @param list<string> $kept exact strings removed from each line before matching
     * @return list<string>
     */
    private function hitsIn(string $contents, array $kept): array
    {
        usort($kept, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $lines = explode("\n", $contents);
        $hits = [];

        foreach ($lines as $index => $line) {
            $probe = $kept === [] ? $line : str_ireplace($kept, '', $line);
            if (preg_match_all(self::SPELLING, $probe, $matches) > 0) {
                foreach ($matches[0] as $spelling) {
                    $hits[] = ($index + 1) . ': ' . $spelling . ': ' . trim($line);
                }
            }

            $next = $lines[$index + 1] ?? '';
            if (preg_match('/\bmedia\s*$/i', $probe) === 1 && preg_match('/^[\s#*\/;>-]*(browser|library)\b/i', $next, $wrapped) === 1) {
                $hits[] = ($index + 1) . ': media ' . $wrapped[1] . ', wrapped: ' . trim($line);
            }
        }

        return $hits;
    }

    /** @return array<string, array<string, string>> */
    private function allowlist(): array
    {
        $json = file_get_contents(self::REPO_ROOT . '/' . self::ALLOWLIST);
        self::assertNotFalse($json, self::ALLOWLIST . ' is missing.');
        $decoded = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, array<string, string>> $decoded */
        return $decoded;
    }

    /** The file's text, or null when it is missing or binary. */
    private function textOf(string $file): ?string
    {
        $contents = @file_get_contents(self::REPO_ROOT . '/' . $file);
        if ($contents === false || str_contains($contents, "\0")) {
            return null;
        }

        return $contents;
    }

    /** @return list<string> */
    private function trackedFiles(): array
    {
        $command = 'git -C ' . escapeshellarg(realpath(self::REPO_ROOT) ?: self::REPO_ROOT) . ' ls-files 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);

        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files unavailable here (deployed copy without .git?): ' . implode(' ', $output));
        }

        return $output;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;

/**
 * The tracked tree holds no file that a landing brought by mistake: a backup copy, an editor's
 * or a system's own file, or the output of a scratch run.
 *
 * No build, test, or doc reads such a file, so it only grows the tree and the package, and a copy of
 * a test that sits outside the tests folder is never run. Each name below is one a tool leaves
 * beside the file it works on, and a file the tree keeps on purpose under such a name is listed with
 * the reason it is kept.
 */
final class TrackedFilesHoldNoStrayCopiesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The tree tracks about 17,000 files, so a shorter list means the scan is not reading it. */
    private const int TRACKED_FLOOR = 4000;

    /** The names a backup, an editor, a merge, a system, or a scratch run leaves, each with what leaves it. */
    private const array STRAY_NAMES = [
        '~^(.*/)?[^/]*\.(bak|backup|old|orig|rej|swp|swo|tmp|temp)$~i' => 'a backup copy, an editor, a merge tool, or a scratch run',
        '/~$/' => 'an editor\'s backup copy',
        '~^(.*/)?\.#[^/]*$~' => 'an editor\'s lock file',
        '~^(.*/)?#[^/]*#$~' => 'an editor\'s autosave',
        '~^(.*/)?(\.DS_Store|Thumbs\.db|desktop\.ini|\._[^/]*)$~i' => 'the system\'s own folder file',
        // A copy is numbered with one or two digits, so a title's year of four digits is no copy.
        '~^(.*/)?[^/]* \(\d{1,2}\)(\.[^/]*)?$~' => 'a second copy a download or a file manager made',
        '~^(.*/)?[^/]*( - | )[Cc]opy(\.[^/]*)?$~' => 'a copy a file manager made',
        '~^(.*/)?(nul|con|aux|prn)(\.[^/]*)?$~i' => 'a redirect to a name Windows keeps for a device',
        '~^(.*/)?(__pycache__/.*|[^/]*\.py[co])$~' => 'Python\'s compiled cache',
        '~^(\.idea|\.vscode|\.vs)/~' => 'an editor\'s settings for one machine',
    ];

    /** The files the tree keeps under such a name on purpose, each with the reason. */
    private const array KEPT = [
        'desktop/crates/tauri-plugin-single-instance/Cargo.toml.orig' => 'Part of the crate as crates.io publishes it, kept so the vendored copy stays the published one with its patch.',
    ];

    public function testNoTrackedFileIsAStrayCopy(): void
    {
        $tracked = $this->trackedFiles();
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked), 'git ls-files returned only ' . count($tracked) . ' paths.');

        $stray = [];
        foreach ($tracked as $file) {
            if (isset(self::KEPT[$file])) {
                continue;
            }
            foreach (self::STRAY_NAMES as $pattern => $what) {
                if (preg_match($pattern, $file) === 1) {
                    $stray[] = $file . ' (' . $what . ')';
                    break;
                }
            }
        }

        self::assertSame([], $stray, 'Delete each file, or add it to KEPT with the reason the tree keeps it.');
    }

    /** A kept file that is gone, or that no longer has a stray's name, leaves the list. */
    public function testEveryKeptFileIsTrackedAndHasAStraysName(): void
    {
        $tracked = array_flip($this->trackedFiles());

        foreach (array_keys(self::KEPT) as $file) {
            self::assertArrayHasKey($file, $tracked, $file . ' is no longer tracked, so it leaves KEPT.');
            $matches = array_filter(array_keys(self::STRAY_NAMES), static fn(string $pattern): bool => preg_match($pattern, $file) === 1);
            self::assertNotSame([], $matches, $file . ' has no stray\'s name, so it leaves KEPT.');
        }
    }

    /**
     * Every tracked path as it is. `-z` ends each path with a NUL and quotes none, where the plain
     * listing quotes a path that holds a character outside ASCII, as `"caf\303\251.bak"`, and the
     * closing quote keeps a pattern's end from matching its name.
     *
     * @return list<string>
     */
    private function trackedFiles(): array
    {
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg(realpath(self::REPO_ROOT) ?: self::REPO_ROOT) . ' ls-files -z 2>&1', $output, $status);

        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files is not available here: ' . implode(' ', $output));
        }

        return array_values(array_filter(explode("\0", implode("\n", $output)), static fn(string $file): bool => $file !== ''));
    }
}

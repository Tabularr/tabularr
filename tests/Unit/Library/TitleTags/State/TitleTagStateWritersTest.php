<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use PHPUnit\Framework\TestCase;

/**
 * Only the three authorities write a tag's state, the link records, and the history, so every
 * change of a tag goes through the one rule they hold. See docs/TITLE_TAG_SYNC.md "A tag's state".
 *
 * `TitleTagChanges` writes the state, the removals, and the history; `TitleTagReads` and
 * `TitleTagSends` write what each link confirmed and owes, and the items each connection answered.
 * The schema and its steps create and fill the tables. A new writer fails here until its change
 * goes through one of the three.
 *
 * The source rows and the queue are gone, so no SQL names the queue's table or a link's old source kind.
 */
final class TitleTagStateWritersTest extends TestCase
{
    private const array TABLES = ['media_title_tags', 'title_tag_removals', 'tag_mapping_titles', 'tag_connection_items', 'title_tag_changes'];

    /** The authorities, and the schema that makes and fills the tables. */
    private const array WRITERS = [
        'Library/TitleTags/State/TitleTagChanges.php',
        'Library/TitleTags/State/TitleTagReads.php',
        'Library/TitleTags/State/TitleTagSends.php',
        'Core/Database/Schema/CurrentSchema.php',
        'Core/Database/Schema/RuntimeSchema.php',
    ];

    public function testOnlyTheAuthoritiesWriteTheStateTheLinkRecordsAndTheHistory(): void
    {
        $pattern = '/\b(?:INSERT(?:\s+OR\s+\w+)?\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+(?:"?runtime"?\.)?"?(?:'
            . implode('|', self::TABLES) . ')\b/i';
        $writers = [];
        foreach (self::sources() as $relative => $contents) {
            if (in_array($relative, self::WRITERS, true) || str_starts_with($relative, 'Core/Database/Migration/')) {
                continue;
            }
            if (preg_match($pattern, $contents) === 1) {
                $writers[] = $relative;
            }
        }

        self::assertSame([], $writers, 'These files write a tag state, a link record, or the history outside the three authorities.');
    }

    public function testNoSqlNamesTheQueueOfSendsOrALinkOwner(): void
    {
        $found = [];
        foreach (self::sources() as $relative => $contents) {
            if (str_starts_with($relative, 'Core/Database/Migration/')) {
                continue;
            }
            if (str_contains($contents, 'tag_owed_pushes') || preg_match("/source_kind\\s*=\\s*'integration'/", $contents) === 1) {
                $found[] = $relative;
            }
        }

        self::assertSame([], $found, 'These files still name tag_owed_pushes or a link owner, which the tag states replaced.');
    }

    /** @return array<string, string> each PHP file under src/, by its path from there */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 5) . '/src/';
        $out = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            $out[$relative] = (string) file_get_contents($file->getPathname());
        }
        ksort($out);

        return $out;
    }
}

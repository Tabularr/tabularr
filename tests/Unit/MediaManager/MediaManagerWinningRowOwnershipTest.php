<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Keeps the media manager's correlated winning-row SQL in its builder. */
final class MediaManagerWinningRowOwnershipTest extends TestCase
{
    public function testOnlyTheBuilderSpellsTheWinningRowSubquery(): void
    {
        $root = dirname(__DIR__, 3) . '/src/';
        $count = 0;
        $offenders = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $count++;
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            if ($relative === 'MediaManager/MediaManagerWinningRow.php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source);
            if (self::hasWinningRowSubquery($source)) {
                $offenders[] = $relative;
            }
        }
        self::assertGreaterThan(1000, $count);
        self::assertSame([], $offenders, implode("\n", $offenders));
    }

    public function testDetectorFindsEveryGrainAndIgnoresComments(): void
    {
        foreach (['titles' => 'media_title_id', 'volumes' => 'media_volume_id', 'entries' => 'media_entry_id'] as $table => $column) {
            $sql = '(SELECT pick.id FROM mediamanager_' . $table . ' pick WHERE pick.' . $column . " = outer_row.id\n AND pick.connection_id = :conn ORDER BY pick.connection_id LIMIT 1)";
            self::assertTrue(self::hasWinningRowSubquery('<?php $sql = "' . $sql . '";'));
            self::assertFalse(self::hasWinningRowSubquery("<?php /** " . $sql . ' */ return 1;'));
            self::assertFalse(self::hasWinningRowSubquery("<?php // " . str_replace("\n", ' ', $sql) . "\nreturn 1;"));
        }
        self::assertFalse(self::hasWinningRowSubquery("<?php return 'SELECT s.id FROM mediamanager_titles s WHERE s.media_title_id = mt.id';"));
        self::assertTrue(self::hasWinningRowSubquery("<?php return '(SELECT s.id FROM mediamanager_titles s WHERE s.media_title_id = mt.id' . \$filter . ' ORDER BY s.connection_id LIMIT 1)';"));
        self::assertTrue(self::hasWinningRowSubquery("<?php return '(select pick.id from mediamanager_titles AS pick where pick.media_title_id = mt.id order by pick.connection_id ASC limit 1)';"));
    }

    /** PHP comments cannot supply a query fragment. */
    private static function hasWinningRowSubquery(string $source): bool
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return preg_match('/SELECT\s+(\w+)\s*\.\s*id\s+FROM\s+mediamanager_(?:titles|volumes|entries)\s+(?:AS\s+)?\1\s+WHERE\b.*?ORDER\s+BY\s+\1\s*\.\s*connection_id(?:\s+ASC)?\s+LIMIT\s+1\b/is', $code) === 1;
    }
}

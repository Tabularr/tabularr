<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionInUseSql;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every read in `src/` of a title's credits skips the credits of a metadata provider connection or a
 * media server connection that is off, through {@see ConnectionInUseSql::creditCounts()}, its form
 * for a read over many titles {@see ConnectionInUseSql::creditCountsAcrossTitles()}, or
 * {@see ConnectionInUseSql::IN_USE_IDS}, so a connection that is turned off gives a title no people,
 * as it gives the merge nothing.
 *
 * The scan reads each PHP statement's string literals with the tokenizer and finds the ones that
 * read `media_title_people` in a `FROM` or a `JOIN`. A statement that deletes, inserts, or updates
 * credits writes them and is left out, and so are the migration steps, which describe the database
 * of their day. A file whose reads keep every source's credits on purpose names its reason below,
 * with how many such statements it holds.
 */
final class TitleCreditReadsSkipConnectionsOffTest extends TestCase
{
    /**
     * Reads of every credit, on purpose, by file: how many statements, and why.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const array READS_EVERY_CREDIT = [
        'src/Connections/Registry/ConnectionInUseSql.php' => [4, "It builds the rule, whose reads of a title's other credits ask whether a media server in use credits the title and which provider connection in use is the title's main provider."],
        'src/Library/Identity/PeopleRepository.php' => [14, "It keeps each source's credits and reads them to write, replace, expire, or delete them, or to compare them with a new answer before it writes, so it reads every connection's."],
        'src/Library/Identity/PeopleCreditRouter.php' => [2, 'It routes music credits between a title and its tracks, and no metadata provider connection writes a music credit.'],
        'src/Nfo/Storage/NfoArtistJoin.php' => [1, 'It reads performer credits, which no metadata provider connection writes.'],
        'src/Web/Repositories/AlbumArtistTextRepository.php' => [2, 'It reads performer credits, which no metadata provider connection writes.'],
        'src/Nfo/Source/NfoTitlePeopleAndNames.php' => [1, 'It reads only the credits an NFO file gave, which no connection writes.'],
        'src/MediaServer/Repositories/MediaServerDataPurge.php' => [2, "It deletes a media server's cast, which a connection that is off still holds until the purge."],
        'src/MetadataProvider/MetadataProviderDataPurge.php' => [1, 'It counts the credits one connection wrote, for the purge that deletes them.'],
        'src/MetadataProvider/Support/MetadataProviderDetailFields.php' => [1, "It reads one provider row's own credits, and every reader passes it the winning row, whose connection is on."],
        'src/Web/Repositories/PersonPhotoRepository.php' => [2, "It reads where a person's photo can come from, and applies the rule to the connection that would fetch it rather than to the credit."],
    ];

    /**
     * The names that apply the rule. The list of the connections in use is no such name, because a read
     * that asks only whether a provider is on still counts the cast of a media server that is off.
     */
    private const array RULE_NAMES = ['creditCounts', 'creditCountsAcrossTitles', 'CREDIT_COUNTS'];

    /** A read of the credits table, in a `FROM` or a `JOIN`. */
    private const string READ = '/\b(?:FROM|JOIN)\s+"?media_title_people"?\b/i';

    /** A statement that writes credits, which reads them only to write. */
    private const string WRITE = '/^\s*(?:DELETE|INSERT|UPDATE|REPLACE)\b/i';

    /** The fewest PHP files the scan must read, so a wrong root cannot pass by reading nothing. */
    private const int FEWEST_FILES = 1500;

    public function testEveryReadOfATitlesCreditsSkipsConnectionsThatAreOff(): void
    {
        $root = dirname(__DIR__, 4);
        $files = 0;
        $unruled = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = 'src/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src'))), '/');
            if (str_starts_with($relative, 'src/Core/Database/Migration/')) {
                continue;
            }
            $files++;
            foreach (self::statements((string) file_get_contents($file->getPathname())) as $statement) {
                if (preg_match(self::READ, $statement['sql']) !== 1 || preg_match(self::WRITE, $statement['first']) === 1 || $statement['rule_calls'] > 0) {
                    continue;
                }
                $unruled[$relative][] = 'line ' . $statement['line'];
            }
        }

        self::assertGreaterThanOrEqual(self::FEWEST_FILES, $files, 'The scan read too few files to be reading src/.');
        $offenders = [];
        foreach ($unruled as $relative => $lines) {
            if (count($lines) === (self::READS_EVERY_CREDIT[$relative][0] ?? 0)) {
                continue;
            }
            $offenders[] = $relative . ' (' . implode(', ', $lines) . ')';
        }
        self::assertSame([], $offenders, "These reads of a title's credits take the credits of a metadata provider connection that is off. "
            . 'Apply ConnectionInUseSql::creditCounts(), because a read that asks only for the connections in use leaves out the rest of the rule, or add the file to READS_EVERY_CREDIT with a reason when it keeps every credit on purpose.');
        foreach (self::READS_EVERY_CREDIT as $relative => [$count]) {
            self::assertSame($count, count($unruled[$relative] ?? []), $relative . ' no longer holds the reads it is excused for, so its entry changes.');
        }
    }

    /** The scan finds a read, passes one that names the rule, and leaves a write out. */
    public function testTheScanFindsAReadAndPassesTheRule(): void
    {
        $source = <<<'PHP'
            <?php
            $a = $r->fetchAll('SELECT p.name FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = :id');
            $b = $r->fetchAll('SELECT p.name FROM media_title_people mtp WHERE ' . ConnectionInUseSql::creditCounts('mtp'));
            $c = $r->execute('DELETE FROM media_title_people WHERE id IN (SELECT c.id FROM media_title_people c WHERE c.media_title_id = :id)');
            const X = 'SELECT 1 FROM media_title_people t WHERE ' . ConnectionInUseSql::CREDIT_COUNTS;
            const Y = 'SELECT 1 FROM media_title_people t WHERE +t.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS;
            PHP;
        $found = array_map(static fn(array $statement): array => [preg_match(self::READ, $statement['sql']), preg_match(self::WRITE, $statement['first']), $statement['rule_calls']], self::statements($source));

        self::assertSame([[1, 0, 0], [1, 0, 1], [1, 1, 0], [1, 0, 1], [1, 0, 0]], $found);
    }

    /**
     * The statements of a PHP source, each with the text of its string literals, its first literal,
     * the line it starts on, and how many times it names the rule.
     *
     * @return list<array{sql: string, first: string, line: int, rule_calls: int}>
     */
    private static function statements(string $source): array
    {
        $statements = [];
        $sql = '';
        $first = null;
        $line = 0;
        $calls = 0;
        $tokens = token_get_all($source);
        foreach ($tokens as $index => $token) {
            if ($token === ';') {
                $statements[] = ['sql' => $sql, 'first' => $first ?? '', 'line' => $line, 'rule_calls' => $calls];
                $sql = '';
                $first = null;
                $line = 0;
                $calls = 0;
                continue;
            }
            if (!is_array($token)) {
                continue;
            }
            $line = $line === 0 ? $token[2] : $line;
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING || $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $text = $token[0] === T_CONSTANT_ENCAPSED_STRING ? substr($token[1], 1, -1) : $token[1];
                $first ??= $text;
                $sql .= "\x00" . $text;
            } elseif ($token[0] === T_STRING && in_array($token[1], self::RULE_NAMES, true) && self::namedOnTheRule($tokens, $index)) {
                $calls++;
            }
        }

        return $statements;
    }

    /**
     * Whether the name at `$index` follows `ConnectionInUseSql::`.
     *
     * @param list<mixed> $tokens
     */
    private static function namedOnTheRule(array $tokens, int $index): bool
    {
        $colon = $tokens[$index - 1] ?? null;
        $class = $tokens[$index - 2] ?? null;

        return is_array($colon) && $colon[0] === T_DOUBLE_COLON && is_array($class)
            && in_array($class[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)
            && is_string($class[1]) && str_ends_with($class[1], 'ConnectionInUseSql');
    }
}

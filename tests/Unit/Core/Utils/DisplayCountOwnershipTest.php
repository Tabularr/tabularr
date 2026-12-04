<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Keeps count noun selection in CountFormatter. */
final class DisplayCountOwnershipTest extends TestCase
{
    /** Noun-only labels keep markup and domain vocabulary separate from the count. */
    private const array NOUN_ONLY = [
        'Library/TitleTags/Sync/TagSyncPlan.php:tag|tags' => 'The count precedes a clause whose subject carries no second count.',
        'Connections/Registry/ConnectionTypeCatalog.php:|s' => 'The connection vocabulary supplies a noun without its count.',
        'Web/Views/partials/settings/tags/group-editor.php:tag|tags' => 'The count has separate bold markup.',
        'Web/Views/partials/settings/tags/_tag-editor-titles.php:title|titles' => 'The count has separate bold markup.',
        'Web/Views/partials/task-monitor-progress.php:file|files' => 'The progress counts have separate strong markup.',
    ];

    public function testCountTextBelongsToTheFormatter(): void
    {
        self::assertSame(['file|files'], self::countChoices("<?php return \$n === 1 ? 'file' : 'files';"));
        self::assertSame(['file|files'], self::countChoices("<?php return \$n === 1 ? '1 file' : \$n . ' files';"));
        self::assertSame(['|s'], self::countChoices("<?php return \$n === 1 ? '' : 's';"));
        self::assertSame(['entry|entries'], self::countChoices("<?php return (\$n === 1)\n ? 'entry' : 'entries';"));
        self::assertSame([], self::countChoices("<?php // \$n === 1 ? 'file' : 'files';\nreturn 0;"));
        self::assertSame([], self::countChoices("<?php return \$n === 1 ? 'is' : 'are';"));
        self::assertSame([], self::countChoices("<?php return \$n === 1 ? 'it finishes' : 'they finish';"));
        self::assertSame([], self::countChoices("<?php return \$n === 1 ? 1 : 0;"));
        $root = dirname(__DIR__, 4) . '/src/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $findings = [];
        $scanned = 0;
        $allowed = [];
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source);
            foreach (self::countChoices($source) as $choice) {
                $key = $path . ':' . $choice;
                if (array_key_exists($key, self::NOUN_ONLY)) {
                    $allowed[$key] = ($allowed[$key] ?? 0) + 1;
                    continue;
                }
                $findings[] = $key;
            }
        }
        self::assertGreaterThan(1000, $scanned);
        self::assertSame([], $findings, implode("\n", $findings));
        $expected = array_fill_keys(array_keys(self::NOUN_ONLY), 1);
        ksort($expected);
        ksort($allowed);
        self::assertSame($expected, $allowed);
    }


    /** @return list<string> */
    private static function countChoices(string $source): array
    {
        if (!str_contains($source, '===') || !str_contains($source, '?')) {
            return [];
        }
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
        self::assertNotNull($nodes);
        $ternaries = (new NodeFinder())->findInstanceOf($nodes, Node\Expr\Ternary::class);
        $choices = [];
        foreach ($ternaries as $ternary) {
            $condition = $ternary->cond;
            if (!$condition instanceof Node\Expr\BinaryOp\Identical
                || !$condition->right instanceof Node\Scalar\Int_ || $condition->right->value !== 1
                || $ternary->if === null) {
                continue;
            }
            $one = self::phrase($ternary->if);
            $many = self::phrase($ternary->else);
            if ($many === $one . 's' || $many === $one . 'es'
                || (str_ends_with($one, 'y') && $many === substr($one, 0, -1) . 'ies')
                || ($one === 'y' && $many === 'ies')) {
                $choices[] = $one . '|' . $many;
            }
        }
        return $choices;
    }

    /** Normalizes the count prefix while retaining the caller's noun text. */
    private static function phrase(Node\Expr $node): string
    {
        if ($node instanceof Node\Scalar\String_) {
            return preg_replace('/^1 /', '', $node->value) ?? $node->value;
        }
        if ($node instanceof Node\Expr\BinaryOp\Concat && $node->right instanceof Node\Scalar\String_) {
            return ltrim($node->right->value);
        }
        return "\0";
    }

}

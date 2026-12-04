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

/**
 * A size a person reads is written by ByteFormatter, in PHP, or by app/byte-formatter, in the
 * browser, and nowhere else.
 *
 * Each hand-rolled copy picked its own rounding and its own cut-off, so one file read "1.5 MB"
 * in the upload dialog, "1.50 MB" in the table and "1 MB" in a task message. The test fails
 * on a source file that divides by a power of 1024 and also writes a unit literal such as
 * ' MB', which is what every one of those copies looked like. A finding is fixed by calling
 * the formatter, not by adding the file here.
 *
 * Exempt: the forced-unit formats in EXPLICIT_UNIT_FORMATS, whose caller picks the unit (a
 * media table column set to GB), and memory diagnostics, which report memory_get_usage() in
 * MB rather than a file's size.
 */
final class DisplaySizeOwnershipTest extends TestCase
{
    /** Existing explicit-unit formats have separate caller-selected precision contracts. */
    private const array EXPLICIT_UNIT_FORMATS = [
        'Web/Presenters/MediaRowPresenter.php' => 'formatByDisplay',
    ];

    public function testDisplaySizesBelongToTheFormatter(): void
    {
        $root = dirname(__DIR__, 4) . '/src/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $findings = [];
        $count = 0;
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $count++;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            if ($path === 'Core/Utils/ByteFormatter.php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source);
            if (isset(self::EXPLICIT_UNIT_FORMATS[$path])) {
                $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
                self::assertNotNull($nodes);
                $methods = (new NodeFinder())->findInstanceOf($nodes, Node\Stmt\ClassMethod::class);
                foreach ($methods as $method) {
                    if ($method->name->toString() === self::EXPLICIT_UNIT_FORMATS[$path]) {
                        $source = substr_replace($source, '', $method->getStartFilePos(), $method->getEndFilePos() - $method->getStartFilePos() + 1);
                        break;
                    }
                }
            }
            // Memory diagnostics retain their fixed MB units.
            $source = preg_replace('/memory_get_(?:peak_)?usage\([^)]*\)\s*\/\s*1048576/', '0', $source) ?? $source;
            if ($path === 'Library/Scanner/ScanProgressReporter.php') {
                $source = str_replace("sprintf('%.1f MB', \$bytes / 1048576)", "''", $source);
            }
            if (self::hasDisplaySize($source)) {
                $findings[] = $path;
            }
        }
        self::assertGreaterThan(1000, $count);
        self::assertSame([], $findings, implode("\n", $findings));
    }

    public function testDetectorFindsInlineAndTableFormatsButIgnoresCommentsAndIniValues(): void
    {
        self::assertTrue(self::hasDisplaySize("<?php return round(\$bytes / 1024) . ' KB';"));
        self::assertTrue(self::hasDisplaySize("<?php \$units = ['B', 'KB']; return \$bytes / 1024 . \$units[1];"));
        self::assertTrue(self::hasDisplaySize("<?= round(\$bytes / 1024) ?> KB"));
        self::assertFalse(self::hasDisplaySize("<?php // return \$bytes / 1024 . ' KB';\nreturn 0;"));
        self::assertFalse(self::hasDisplaySize("<?php return round(\$bytes / 1048576) . 'M';"));
    }

    /** Comments cannot supply either half of a display conversion. */
    private static function hasDisplaySize(string $source): bool
    {
        $code = '';
        $units = false;
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                $code .= $token;
                continue;
            }
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= $token[1];
            if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)
                && preg_match('/\b(?:B|KB|MB|GB|TB|PB)\b/', $token[1]) === 1) {
                $units = true;
            }
        }

        return $units && preg_match('/(?:\/|\blog\s*\(|\bpow\s*\()[^;\n]*(?:1024|1048576|1073741824|1099511627776|1_048_576|1_073_741_824)/', $code) === 1;
    }
}

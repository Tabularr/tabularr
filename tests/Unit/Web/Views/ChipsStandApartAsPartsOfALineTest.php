<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A chip and the text or the other chip beside it in the same cell or line are the parts of one
 * line, which stand `--space-6` apart, as docs/STYLE_GUIDELINES.md "Parts of a line" says. A plain
 * space or a margin of the chip's own sets them only a few pixels apart, so the text almost
 * touches the chip, which is what the guard looks for in the views, the scripts, and the styles.
 */
final class ChipsStandApartAsPartsOfALineTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** A chip drawn in a view, then a space, then text, a tag, or another echo. */
    private const string VIEW_AFTER = '~Badge::html\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)\s*\?>(?:<\?php\s+(?:endif|else|elseif|if)[^?]*\?>)?(?: |&nbsp;)+(?!</|\s*$)~m';

    /** A chip drawn in a view and joined to what follows it by a space in PHP. */
    private const string VIEW_JOINED = "~Badge::html\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)\s*\.\s*' '~";

    /** Text or an echo, a space, and then a chip. */
    private const string VIEW_BEFORE = '~(?:[\w.,:)]|\?>) <\?= Badge::html\(~';

    /** A chip a script draws, joined to text by a space. */
    private const string SCRIPT = '~" " \+ badgeHtml\(|badgeHtml\([^;]*?\) \+ " "~';

    /** A chip given a margin of its own to keep it off the text before it, where `auto` pushes it to the end of its row instead. */
    private const string STYLE = '~\.badge\s*\{[^}]*margin-(?:left|inline-start)\s*:\s*+(?!auto)~';

    public function testNoChipInAViewStandsBesideTextWithOnlyASpace(): void
    {
        self::assertSame([], $this->found('src/Web/Views', 'php', [self::VIEW_AFTER, self::VIEW_JOINED, self::VIEW_BEFORE]), 'Lay the chip and the text out as a line of parts, through LineParts::htmlOf() or Badge::parts().');
    }

    public function testNoScriptJoinsAChipToTextWithASpace(): void
    {
        self::assertSame([], $this->found('web/assets/js/app', 'js', [self::SCRIPT]), 'Lay the chip and the text out as a line of parts, through partsHtmlOf().');
    }

    public function testNoChipKeepsItselfOffTheTextWithAMargin(): void
    {
        self::assertSame([], $this->found('web/assets/css/app', 'css', [self::STYLE]), 'Put the chip and the text in a line of parts, whose gap sets them apart.');
    }

    /** The patterns find each kind of pair this guard was written for. */
    public function testThePatternsFindEachKindOfPair(): void
    {
        self::assertMatchesRegularExpression(self::VIEW_AFTER, "<td><?= Badge::html(\$row->stateLabel(), \$row->stateTone(), small: true) ?><?php if (\$x): ?> <span class=\"eo-note\">Needs Review</span><?php endif; ?></td>");
        self::assertMatchesRegularExpression(self::VIEW_AFTER, "<?php foreach (\$badges as \$badge): ?><?= Badge::html(\$badge['text'], \$badge['tone'], small: true) ?> <?php endforeach; ?>");
        self::assertDoesNotMatchRegularExpression(self::VIEW_AFTER, "<?= Badge::html('Sure') ?></td>");
        self::assertMatchesRegularExpression(self::VIEW_JOINED, "Badge::html('Cannot be read', BadgeTone::Warning, small: true) . ' ' . ViewEscape::escape(\$reason)");
        self::assertMatchesRegularExpression(self::VIEW_BEFORE, "<summary>Library Paths <?= Badge::html(CountFormatter::format(3), small: true) ?></summary>");
        self::assertMatchesRegularExpression(self::SCRIPT, 'escapeHtml(tag.group) + (tag.groupNew ? " " + badgeHtml("New", {small: true}) : "")');
        self::assertMatchesRegularExpression(self::STYLE, ".ttag-cell-tag > .badge {\n    margin-left: var(--space-3);\n}");
    }

    /**
     * @param list<string> $patterns
     * @return list<string> Each place as its file and line.
     */
    private function found(string $folder, string $extension, array $patterns): array
    {
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== $extension) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [, $offset]) {
                    $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT) + 1)) . ':' . (substr_count($source, "\n", 0, $offset) + 1);
                }
            }
        }
        sort($found);

        return $found;
    }
}

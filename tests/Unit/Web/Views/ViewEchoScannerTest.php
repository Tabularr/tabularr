<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\ViewEchoScanner;

/**
 * What the view-echo checker still REPORTS.
 *
 * {@see ViewEchoesAreEscapedOrDocumentedTest} says the views are clean. That is only worth
 * anything if the checker can still be made to complain, and it grew a lot of new ways to
 * say "proved" while the residue was driven to zero: transparent string coercions, a
 * buffer of the file's own output, `match` arms, a handful of members whose class does the
 * escaping, and a fixed point that starts optimistic so a self-referencing accumulator can
 * settle.
 *
 * Every one of those is a way to be wrong. So each case below plants one echo in a
 * throwaway view and asserts the verdict. Half of them asserting that a plausible-looking
 * thing is NOT proved.
 */
final class ViewEchoScannerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('view-echo-scanner');
        $this->dir = $dir;
    }

    protected function tearDown(): void
    {
        if ($this->dir === '') {
            return;
        }

        $this->dir = '';
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function cases(): iterable
    {
        // Proved
        yield 'a literal' => [
            '<?= \'hello\' ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'htmlspecialchars of anything' => [
            '<?= htmlspecialchars($_GET["q"], ENT_QUOTES, "UTF-8") ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'view text helper' => [
            '<?= ViewEscape::escape($_GET["q"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'view JSON attribute helper' => [
            '<div data-value="<?= \\App\\Web\\Presenters\\ViewEscape::jsonAttribute(["q" => $_GET["q"]]) ?>"></div>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'JSON attribute in single quotes' => [
            "<div data-value='<?= ViewEscape::jsonAttribute(\$value) ?>'></div>",
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'JSON attribute without quotes' => [
            '<div data-value=<?= ViewEscape::jsonAttribute($value) ?>></div>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'JSON attribute in text' => [
            '<p><?= ViewEscape::jsonAttribute($value) ?></p>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'JSON attribute without markup' => [
            '<?= ViewEscape::jsonAttribute($value) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'JSON attribute in a script' => [
            '<script>const value = <?= ViewEscape::jsonAttribute($value) ?>;</script>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'JSON attribute in an explicit echo' => [
            '<div data-value="<?php echo ViewEscape::jsonAttribute($value); ?>"></div>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'JSON attribute in a multiline attribute' => [
            "<div\n data-value=\"prefix <?= ViewEscape::jsonAttribute(\$value) ?>\"></div>",
            ViewEchoScanner::ESCAPED,
        ];

        yield 'JSON attribute context after dynamic markup is unknown' => [
            '<?php /** @var string $openingHtml The opening markup. */ ?><?= $openingHtml ?><?= ViewEscape::jsonAttribute($value) ?>',
            ViewEchoScanner::DOCUMENTED_RAW,
        ];

        yield 'JSON attribute context inside concatenated markup is unknown' => [
            '<?php echo \'<div data-value="\' . ViewEscape::jsonAttribute($value) . \'"></div>\'; ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'view JSON script helper' => [
            '<?= ViewEscape::jsonScript($_GET["q"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'unknown escape helper method' => [
            '<?= ViewEscape::unknown($_GET["q"]) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'json_encode with all four hex flags' => [
            '<?= json_encode($_GET["q"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a cast at the echo' => [
            '<?= (int) $row->id ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a match whose arms are all literals' => [
            '<?= match ($_GET["k"]) { "a" => "one", default => "two" } ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'the buffer this file just filled' => [
            '<?php ob_start(); ?>x<?php $out = \App\Core\Utils\Cast::toString(ob_get_clean()); ?><?= $out ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a member whose class escapes what it interpolates' => [
            '<?= $dateFormatter->eventHtml($row["at"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a static call that escapes its argument' => [
            '<?= \App\Web\Presenters\SettingsUnitChip::html($_GET["unit"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'an app reference escapes its labels and URL' => [
            '<?= AppLink::html(SettingsDestination::Status, query: ["q" => $_GET["q"]], label: $_GET["label"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a raw app URL still requires escaping' => [
            '<?= AppLink::url(SettingsDestination::Status, query: ["q" => $_GET["q"]]) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'joined words of an escaped value' => [
            '<?= NoBreakText::html(ViewEscape::escape($_GET["q"])) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'joined words of a raw value are as raw as the value' => [
            '<?= NoBreakText::html($_GET["q"]) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a line of parts whose every element is escaped' => [
            '<?= LineParts::htmlOf([Badge::html("Sure"), $ok ? "" : ViewEscape::escape($_GET["q"])]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a line of parts is as raw as its rawest element' => [
            '<?= LineParts::htmlOf([Badge::html("Sure"), $_GET["q"]]) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a line of parts from a variable is not proved' => [
            '<?= LineParts::htmlOf($parts) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'an accumulator built out of itself and escaped parts' => [
            '<?php $o = "<ul>"; $o .= "<li>" . htmlspecialchars($_GET["q"], ENT_QUOTES, "UTF-8") . "</li>";'
            . ' $o .= "</ul>"; ?><?= $o ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a block helper that escapes every parameter' => [
            '<?php $row = static function (string $label): string {'
            . ' return "<b>" . htmlspecialchars($label, ENT_QUOTES, "UTF-8") . "</b>"; }; ?>'
            . '<?= $row($_GET["q"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        yield 'a block helper that leaves PHP and returns its buffer' => [
            '<?php $card = static function (string $label): string { ob_start(); ?>'
            . '<div><?= htmlspecialchars($label, ENT_QUOTES, "UTF-8") ?></div>'
            . '<?php $html = ob_get_clean(); return is_string($html) ? $html : ""; }; ?>'
            . '<?= $card($_GET["q"]) ?>',
            ViewEchoScanner::ESCAPED,
        ];

        // Documented, not proved
        yield 'a documented pre-built-HTML parameter' => [
            '<?php /** @param string $bodyHtml pre-rendered by the controller */ ?><?= $bodyHtml ?>',
            ViewEchoScanner::DOCUMENTED_RAW,
        ];

        yield 'a helper printing a documented parameter raw' => [
            '<?php /** @param string $valueHtml already escaped by its caller */'
            . ' $cell = static function (string $label, string $valueHtml): string {'
            . ' return "<td>" . htmlspecialchars($label, ENT_QUOTES, "UTF-8") . $valueHtml . "</td>"; }; ?>'
            . '<?= $cell("Size", "<b>1 GB</b>") ?>',
            ViewEchoScanner::DOCUMENTED_RAW,
        ];

        // Reported
        yield 'a request value written straight out' => [
            '<?= $_GET["q"] ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'json_encode missing one of the four flags' => [
            '<?= json_encode($_GET["q"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a string coercion does not launder anything' => [
            '<?= \App\Core\Utils\Cast::toString($_GET["q"]) ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'an Html name with no docblock behind it' => [
            '<?php $bodyHtml = $_GET["q"]; ?><?= $bodyHtml ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a match with one unsafe arm' => [
            '<?= match ($_GET["k"]) { "a" => "one", default => $_GET["q"] } ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a helper that concatenates an UNdocumented parameter' => [
            '<?php $cell = static function (string $value): string { return "<td>" . $value . "</td>"; }; ?>'
            . '<?= $cell("safe") ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a helper whose OTHER parameter is raw, next to a documented one' => [
            '<?php /** @param string $valueHtml already escaped by its caller */'
            . ' $cell = static function (string $label, string $valueHtml): string {'
            . ' return "<td title=\"" . $label . "\">" . $valueHtml . "</td>"; }; ?>'
            . '<?= $cell("Size", "<b>1 GB</b>") ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'an accumulator that takes in one unsafe part' => [
            '<?php $o = "<ul>"; $o .= "<li>" . $_GET["q"] . "</li>"; ?><?= $o ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'a heredoc interpolating an unproved value' => [
            '<?php $x = $_GET["q"]; $t = <<<HTML' . "\n" . '<b>{$x}</b>' . "\n" . 'HTML; ?><?= $t ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];

        yield 'an Html-suffixed member nobody vouched for' => [
            '<?= $whatever->summaryHtml ?>',
            ViewEchoScanner::UNEXPLAINED,
        ];
    }

    #[DataProvider('cases')]
    public function testTheVerdictForOnePlantedEcho(string $view, string $expected): void
    {
        file_put_contents($this->dir . '/view.php', "<?php declare(strict_types=1); ?>\n" . $view . "\n");

        $rows = ViewEchoScanner::scan($this->dir);
        self::assertNotSame([], $rows, 'the planted view should produce at least one echo');

        // The WORST verdict in the file, not "one of them matched": a case that plants an
        // unsafe echo beside a safe one has to be reported on the strength of the unsafe
        // one, and a case that plants a safe one must have nothing worse anywhere.
        $rank  = [ViewEchoScanner::ESCAPED => 0, ViewEchoScanner::DOCUMENTED_RAW => 1, ViewEchoScanner::UNEXPLAINED => 2];
        $worst = ViewEchoScanner::ESCAPED;
        foreach ($rows as $row) {
            if ($rank[$row['verdict']] > $rank[$worst]) {
                $worst = $row['verdict'];
            }
        }

        self::assertSame(
            $expected,
            $worst,
            implode(', ', array_map(
                static fn(array $row): string => $row['expression'] . ' => ' . $row['verdict'],
                $rows,
            )),
        );
    }

    /**
     * A partial does not define the helpers it uses, so names resolve across the whole
     * tree. And an inherited name takes the WORST of its definitions. That rule is what
     * caught `pages/settings/backups.php` handing a partial the raw CSRF token under a
     * name that says it was escaped, so it is worth a test of its own.
     */
    public function testAnInheritedHelperTakesItsWorstDefinition(): void
    {
        file_put_contents(
            $this->dir . '/page-good.php',
            "<?php declare(strict_types=1);\n"
            . '$token = htmlspecialchars($_SESSION["t"], ENT_QUOTES, "UTF-8");' . "\n",
        );
        file_put_contents(
            $this->dir . '/page-bad.php',
            "<?php declare(strict_types=1);\n" . '$token = $_SESSION["t"];' . "\n",
        );
        file_put_contents(
            $this->dir . '/partial.php',
            "<?php declare(strict_types=1); ?>\n" . '<input value="<?= $token ?>">' . "\n",
        );

        $verdicts = [];
        foreach (ViewEchoScanner::scan($this->dir) as $row) {
            if ($row['file'] === 'partial.php') {
                $verdicts[] = $row['verdict'];
            }
        }

        self::assertSame(
            [ViewEchoScanner::UNEXPLAINED],
            $verdicts,
            'one file assigning the raw value should condemn the name everywhere',
        );
    }
}

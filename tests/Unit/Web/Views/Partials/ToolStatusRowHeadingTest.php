<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Each row of Tool Status on Settings → Media Tools puts its status chip on the tool's name line.
 *
 * The status chip, with the Update to chip after it when a newer build waits, follows the name
 * in one heading, and the chip that says what runs carries the "Runs from" tooltip. A tool that
 * cannot run names what is missing in a line of text, and the download size and the Project page
 * link share one line.
 */
final class ToolStatusRowHeadingTest extends TestCase
{
    public function testTheStatusChipFollowsTheNameAndKeepsItsTooltip(): void
    {
        $heading = $this->heading($this->render([$this->row('FFmpeg', ['runsManagedCopy' => true, 'version' => '7.1', 'state' => 'update-available', 'availableVersion' => '7.2', 'actionable' => true])]));

        self::assertSame(['strong', 'span', 'span'], array_map(static fn(\DOMElement $child): string => $child->tagName, $this->children($heading)));
        [$name, $status, $update] = $this->children($heading);
        self::assertSame('FFmpeg', $name->textContent);
        // The number is the tool's version, so it stands in the right-hand column rather than in the chip,
        // where it would read as Tabularr's own.
        self::assertSame('Ready, installed by Tabularr', trim($status->textContent));
        self::assertSame('Runs from C:/Tools/ffmpeg.exe', $status->getAttribute('data-tooltip'));
        self::assertSame('Update to 7.2', trim($update->textContent));
        self::assertSame('', $update->getAttribute('title'));
    }

    /**
     * The right-hand column gives the version of the copy that runs where Tabularr knows it: beside
     * "up to date" when nothing waits, and above the button when an update or an install is offered.
     * A row whose version is not known says "Up to date." alone, and a row with no copy names none.
     */
    public function testTheVersionStandsInTheRightHandColumn(): void
    {
        self::assertSame(['Version 2.0.4, up to date.', 'Project page'], $this->actions($this->row('Speech Language Model', ['runsManagedCopy' => true, 'version' => '2.0.4', 'state' => 'up-to-date'])));
        self::assertSame(['Up to date.', 'Project page'], $this->actions($this->row('FFmpeg', ['state' => 'up-to-date'])));
        self::assertSame(['Version 7.1', 'Update', '90 MB Project page'], $this->actions($this->row('FFmpeg', ['runsManagedCopy' => true, 'version' => '7.1', 'state' => 'update-available', 'availableVersion' => '7.2', 'actionable' => true, 'actionLabel' => 'Update', 'size' => '90 MB'])));
        self::assertSame(['Install', '90 MB Project page'], $this->actions($this->row('FFmpeg', ['runnable' => false, 'state' => 'not-installed', 'actionable' => true, 'size' => '90 MB', 'resolvedPath' => ''])));

        self::assertSame(['Version 4.1.0, up to date.', 'Project page'], $this->actions(self::ocrRow(['version' => '4.1.0']), ocr: true));
        self::assertSame(['Up to date.', 'Project page'], $this->actions(self::ocrRow(['package' => 'ocr-english', 'label' => 'English']), ocr: true));
        self::assertSame(['Install', '9 MB Project page'], $this->actions(self::ocrRow(['actionable' => true]), ocr: true));
    }

    /** A newer build of a tool is news rather than a fault, so its chip takes the info tone and the info icon. */
    public function testTheUpdateChipIsInTheInfoTone(): void
    {
        $heading = $this->heading($this->render([$this->row('FFmpeg', ['runsManagedCopy' => true, 'version' => '7.1', 'state' => 'update-available', 'availableVersion' => '7.2', 'actionable' => true])]));

        $update = $this->children($heading)[2];
        self::assertStringContainsString('badge--info', $update->getAttribute('class'));
        self::assertStringNotContainsString('badge--warning', $update->getAttribute('class'));
        $icon = $update->getElementsByTagName('i')->item(0);
        self::assertNotNull($icon);
        self::assertStringContainsString('fa-circle-info', $icon->getAttribute('class'));
    }

    /**
     * A badge holds a short word, so a tool that cannot run says Not available in its chip and names
     * the missing programs in a line of text under its name, which wraps at whole words.
     */
    public function testANotAvailableToolNamesWhatIsMissingAsText(): void
    {
        $html = $this->render([$this->row('MKVToolNix', ['runnable' => false, 'missing' => 'mkvmerge, mkvextract', 'resolvedPath' => '', 'actionable' => true])]);
        $heading = $this->heading($html);

        [, $status] = $this->children($heading);
        self::assertSame('Not available', trim($status->textContent));
        self::assertStringNotContainsString('badge--wrap', $html, 'No chip of the row wraps.');
        self::assertFalse($status->hasAttribute('title'), 'A tool that does not run has no path to name.');
        $found = $this->xpath($html)->query('//div[@data-tool-package]//span[contains(@class, "settings-row-desc")]');
        $line = $found === false ? null : $found->item(0);
        self::assertInstanceOf(\DOMElement::class, $line);
        self::assertSame('Tabularr cannot find these programs: mkvmerge, mkvextract.', trim($line->textContent));
    }

    public function testTheDownloadSizeAndTheProjectPageShareOneLine(): void
    {
        $html = $this->render([$this->row('MediaInfo', ['actionable' => true, 'size' => '6.1 MB'])]);
        $found = $this->xpath($html)->query('//span[contains(@class, "managed-tool-links")]');
        $links = $found === false ? null : $found->item(0);

        self::assertInstanceOf(\DOMElement::class, $links);
        self::assertSame(['6.1 MB', 'Project page'], array_map(static fn(\DOMElement $child): string => trim($child->textContent), $this->children($links)));
    }

    /** An install that stopped loses nothing, and its row says so with the button's own words. */
    public function testARowSaysWhereTheNextInstallGoesOn(): void
    {
        self::assertSame(
            ['120 MB of 206 MB is downloaded already, and Install goes on from there.'],
            $this->rowLines(['runnable' => false, 'resolvedPath' => '', 'actionable' => true, 'downloaded' => '120 MB', 'size' => '206 MB']),
        );
        self::assertSame(
            ['30 MB of 90 MB is downloaded already, and Update goes on from there.'],
            $this->rowLines(['state' => 'update-available', 'actionable' => true, 'actionLabel' => 'Update', 'downloaded' => '30 MB', 'size' => '90 MB']),
        );
        self::assertSame(
            ['All 90 MB is downloaded already, and Install goes on from there.'],
            $this->rowLines(['actionable' => true, 'downloaded' => '90 MB', 'size' => '90 MB']),
            'An install that could not unpack has nothing left to download.',
        );
        self::assertSame([], $this->rowLines(['state' => 'up-to-date', 'downloaded' => '30 MB', 'size' => '90 MB']), 'A tool that is up to date goes on with nothing.');
    }

    /**
     * A program that is there but empty is not missing, so its row says it is an empty file, and
     * a program that is missing beside it is still named as not found.
     */
    public function testAnEmptyProgramIsNamedAsAnEmptyFileRatherThanAsNotFound(): void
    {
        self::assertSame([
            'This program is an empty file, so it cannot run: mkvmerge.',
            'Tabularr cannot find these programs: mkvextract.',
        ], $this->rowLines(['runnable' => false, 'missing' => 'mkvextract', 'empty' => ['mkvmerge'], 'resolvedPath' => '', 'actionable' => true]));
    }

    /** Two empty programs are named in one sentence that speaks of both. */
    public function testTwoEmptyProgramsAreNamedTogether(): void
    {
        self::assertSame(
            ['These programs are empty files, so they cannot run: mkvmerge, mkvextract.'],
            $this->rowLines(['runnable' => false, 'missing' => '', 'empty' => ['mkvmerge', 'mkvextract'], 'resolvedPath' => '', 'actionable' => true]),
        );
    }

    /**
     * The lines under the package name of one MKVToolNix row.
     *
     * @param array<string, mixed> $overrides
     * @return list<string>
     */
    private function rowLines(array $overrides): array
    {
        $html = $this->render([$this->row('MKVToolNix', $overrides)]);

        $found = $this->xpath($html)->query('//div[@data-tool-package]/div[contains(@class, "settings-row-key")]/span[contains(@class, "settings-row-desc")]');
        self::assertNotFalse($found);
        $lines = [];
        foreach ($found as $line) {
            self::assertInstanceOf(\DOMElement::class, $line);
            $lines[] = trim($line->textContent);
        }

        return $lines;
    }

    /**
     * A Tesseract row of Tool Status with the given fields.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function ocrRow(array $row): array
    {
        return $row + ['package' => 'ocr-other', 'label' => 'Other Subtitle Languages', 'badge' => [\App\Web\Presenters\BadgeTone::Success, null, 'Ready, installed by Tabularr', []], 'desc' => '', 'instruction' => null, 'actionable' => false, 'size' => '9 MB', 'homepageUrl' => 'https://example.org/', 'version' => ''];
    }

    /**
     * The texts of the right-hand column of one row, each of its parts trimmed, in order.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function actions(array $row, bool $ocr = false): array
    {
        $html = $ocr ? $this->render([], [$row]) : $this->render([$row]);
        $found = $this->xpath($html)->query('//div[@data-tool-package]/div[contains(@class, "managed-tool-actions")]/*');
        self::assertNotFalse($found);
        $parts = [];
        foreach ($found as $part) {
            self::assertInstanceOf(\DOMElement::class, $part);
            $parts[] = trim((string) preg_replace('/\s+/', ' ', $part->textContent));
        }

        return $parts;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $ocrRows
     */
    private function render(array $rows, array $ocrRows = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/settings-managed-tools.php', [
            'supported' => true,
            'rows' => $rows,
            'ocrRows' => $ocrRows,
            'anythingMissing' => false,
            'instruction' => null,
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function row(string $label, array $overrides): array
    {
        return $overrides + [
            'label' => $label, 'package' => strtolower($label), 'state' => 'installed', 'version' => '', 'availableVersion' => '',
            'resolvedPath' => 'C:/Tools/ffmpeg.exe', 'missing' => '', 'runnable' => true, 'actionable' => false, 'providedBySystem' => false,
            'runsManagedCopy' => false, 'size' => '', 'homepageUrl' => 'https://example.org/', 'actionLabel' => 'Install',
        ];
    }

    private function heading(string $html): \DOMElement
    {
        $found = $this->xpath($html)->query('//div[@data-tool-package]//span[contains(@class, "settings-row-heading")]');
        $heading = $found === false ? null : $found->item(0);
        self::assertInstanceOf(\DOMElement::class, $heading, 'The row has a heading line for its name and chips.');

        return $heading;
    }

    /** @return list<\DOMElement> */
    private function children(\DOMElement $parent): array
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $children[] = $child;
            }
        }

        return $children;
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);

        return new \DOMXPath($document);
    }
}

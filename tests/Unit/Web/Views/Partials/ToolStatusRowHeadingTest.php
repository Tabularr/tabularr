<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Each row of Tool Status on Settings → Media Tools puts its status chip on the tool's name line.
 *
 * The status chip, with the Update to chip after it when a newer build waits, follows the name
 * in one heading, and the chip that says what runs carries the "Runs from" tooltip. A Not
 * available chip wraps its reason rather than cutting it, and the download size and the Project
 * page link share one line.
 */
final class ToolStatusRowHeadingTest extends TestCase
{
    public function testTheStatusChipFollowsTheNameAndKeepsItsTooltip(): void
    {
        $heading = $this->heading($this->render([$this->row('FFmpeg', ['runsManagedCopy' => true, 'runningVersion' => '7.1', 'state' => 'update-available', 'availableVersion' => '7.2', 'actionable' => true])]));

        self::assertSame(['strong', 'span', 'span'], array_map(static fn(\DOMElement $child): string => $child->tagName, $this->children($heading)));
        [$name, $status, $update] = $this->children($heading);
        self::assertSame('FFmpeg', $name->textContent);
        self::assertSame('Ready, installed by Tabularr 7.1', trim($status->textContent));
        self::assertSame('Runs from C:/Tools/ffmpeg.exe', $status->getAttribute('data-tooltip'));
        self::assertSame('Update to 7.2', trim($update->textContent));
        self::assertSame('', $update->getAttribute('title'));
    }

    /** A newer build of a tool is news rather than a fault, so its chip takes the info tone and the info icon. */
    public function testTheUpdateChipIsInTheInfoTone(): void
    {
        $heading = $this->heading($this->render([$this->row('FFmpeg', ['runsManagedCopy' => true, 'runningVersion' => '7.1', 'state' => 'update-available', 'availableVersion' => '7.2', 'actionable' => true])]));

        $update = $this->children($heading)[2];
        self::assertStringContainsString('badge--info', $update->getAttribute('class'));
        self::assertStringNotContainsString('badge--warning', $update->getAttribute('class'));
        $icon = $update->getElementsByTagName('i')->item(0);
        self::assertNotNull($icon);
        self::assertStringContainsString('fa-circle-info', $icon->getAttribute('class'));
    }

    public function testATooLongReasonWrapsInsideItsChip(): void
    {
        $heading = $this->heading($this->render([$this->row('MKVToolNix', ['runnable' => false, 'missing' => 'mkvmerge and mkvextract are not on this computer', 'resolvedPath' => '', 'actionable' => true])]));

        [, $status] = $this->children($heading);
        self::assertSame('Not available (mkvmerge and mkvextract are not on this computer)', trim($status->textContent));
        self::assertStringContainsString('badge--wrap', $status->getAttribute('class'));
        self::assertFalse($status->hasAttribute('title'), 'A tool that does not run has no path to name.');
    }

    public function testTheDownloadSizeAndTheProjectPageShareOneLine(): void
    {
        $html = $this->render([$this->row('MediaInfo', ['actionable' => true, 'size' => '6.1 MB'])]);
        $found = $this->xpath($html)->query('//span[contains(@class, "managed-tool-links")]');
        $links = $found === false ? null : $found->item(0);

        self::assertInstanceOf(\DOMElement::class, $links);
        self::assertSame(['6.1 MB', 'Project page'], array_map(static fn(\DOMElement $child): string => trim($child->textContent), $this->children($links)));
    }

    /** @param list<array<string, mixed>> $rows */
    private function render(array $rows): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/settings-managed-tools.php', [
            'supported' => true,
            'rows' => $rows,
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
            'label' => $label, 'package' => strtolower($label), 'state' => 'installed', 'runningVersion' => '', 'availableVersion' => '',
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

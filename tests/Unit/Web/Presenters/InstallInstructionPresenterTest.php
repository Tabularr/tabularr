<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tools\Provisioning\InstallInstruction;
use App\Web\Presenters\InstallInstructionPresenter;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * An install instruction drawn as its lead sentence and a block of its commands, one command a
 * line with a Copy button that copies them all, and its notes in the popover of a help icon, so
 * what stands on the page is only what to run.
 */
final class InstallInstructionPresenterTest extends TestCase
{
    public function testCommandsStandOneALineInABlockAfterTheLead(): void
    {
        $xpath = self::xpath(InstallInstructionPresenter::html(new InstallInstruction(
            'Install it with',
            ['sudo dnf install epel-release', 'sudo dnf install inotify-tools'],
            'unused',
        )));

        self::assertSame(['sudo dnf install epel-release', 'sudo dnf install inotify-tools'], self::texts($xpath, '//span[@class="command-block"]//code[@class="command-block__line"]'));
        self::assertSame(['Install it with these commands:'], self::texts($xpath, '//span[@class="command-lead"]/span[@class="command-lead__text"]'));
    }

    public function testOneCommandIsCalledThisCommand(): void
    {
        $xpath = self::xpath(InstallInstructionPresenter::html(new InstallInstruction('Run', ['sudo apt install mkvtoolnix'], '')));

        self::assertSame(['Run this command:'], self::texts($xpath, '//span[@class="command-lead"]/span[@class="command-lead__text"]'));
        self::assertSame('Copy the command', self::element($xpath, '//span[@class="command-block"]/button')->getAttribute('aria-label'));
    }

    /** The Copy button copies every command, each on a line of its own, so a pasted block runs them in order. */
    public function testTheCopyButtonCopiesEveryCommandOneALine(): void
    {
        $xpath = self::xpath(InstallInstructionPresenter::html(new InstallInstruction('Run', ['cd "$(mktemp -d)"', "echo 'x' | sha256sum --check"], '')));

        $button = self::element($xpath, '//span[@class="command-block"]/button');
        self::assertSame('clipboard.copy', $button->getAttribute('data-action'));
        self::assertSame("cd \"\$(mktemp -d)\"\necho 'x' | sha256sum --check", $button->getAttribute('data-copy-text'));
        self::assertSame('Copy', trim($button->textContent));
        self::assertSame('Copy the commands', $button->getAttribute('aria-label'));
    }

    /** The notes that explain the commands open from a help icon beside the lead and stand nowhere else. */
    public function testTheNotesMoveToTheHelpIconsPopover(): void
    {
        $html = InstallInstructionPresenter::html(new InstallInstruction('Run', ['sudo apt update'], '', ['A key note.', 'A second note.']));
        $xpath = self::xpath($html);

        self::assertSame('About this command', self::element($xpath, '//span[@class="command-lead"]/button[@data-help]')->getAttribute('data-help-title'));
        self::assertSame(['A key note.', 'A second note.'], self::texts($xpath, '//span[@data-help-body]/span'));
        self::assertSame(1, substr_count($html, 'A key note.'));
    }

    public function testInstructionsWithoutNotesHaveNoHelpIcon(): void
    {
        self::assertStringNotContainsString('data-help', InstallInstructionPresenter::html(new InstallInstruction('Run', ['sudo apt update'], '')));
    }

    public function testAHostWithNoCommandsReadsTheOtherSentence(): void
    {
        self::assertSame(
            'Pull the new image tag and recreate the container.',
            InstallInstructionPresenter::html(new InstallInstruction('Install it with', [], 'Pull the new image tag and recreate the container')),
        );
    }

    public function testEveryValueIsEscaped(): void
    {
        $html = InstallInstructionPresenter::html(new InstallInstruction(
            'Install <it>',
            ['sudo apt install ./tabularr_<version>_amd64.deb'],
            '',
            ['"quoted" & <b>'],
        ));

        self::assertStringContainsString('Install &lt;it&gt; this command:', $html);
        self::assertStringContainsString('<code class="command-block__line">sudo apt install ./tabularr_&lt;version&gt;_amd64.deb</code>', $html);
        self::assertStringContainsString('&quot;quoted&quot; &amp; &lt;b&gt;', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    private static function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    /** @return list<string> */
    private static function texts(DOMXPath $xpath, string $query): array
    {
        $texts = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            self::assertInstanceOf(\DOMNode::class, $node);
            $texts[] = trim((string) preg_replace('/\s+/', ' ', (string) $node->nodeValue));
        }

        return $texts;
    }

    private static function element(DOMXPath $xpath, string $query): DOMElement
    {
        $node = ($xpath->query($query) ?: null)?->item(0);
        self::assertInstanceOf(DOMElement::class, $node, $query);

        return $node;
    }
}

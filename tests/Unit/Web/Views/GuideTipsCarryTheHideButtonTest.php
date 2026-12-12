<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every guide callout that teaches how to use a dialog or a page carries the X that hides it for
 * good, because such a tip helps at first and is in the way once a person knows it.
 *
 * A guide callout is the tone of an instruction, so each one is a tip unless it says something
 * about what is on screen now, such as the order the pinned tasks are in. Those are listed
 * here with the reason, and a new guide callout either takes `tip:` or joins the list.
 */
final class GuideTipsCarryTheHideButtonTest extends TestCase
{
    /** The guide callouts that report the state on screen, keyed by a hook on their line. */
    private const array STATE_NOTES = [
        'settings-bundle-import-after' => 'It names what to enter after this import, from the parts checked.',
        'task-picker-pinned-order'     => 'It names the order the pinned tasks are in now.',
        'et-like-guide'                => 'It is the last line of a menu, which closes on its own.',
        'data-server-shows-right'      => 'It says what has the server show the files the dialog lists as the right episode.',
    ];

    public function testEveryGuideCalloutInAViewIsATipOrAListedNote(): void
    {
        $this->assertEachIsATipOrANote($this->lines('src/Web/Views', 'php', 'CalloutTone::Guide'), 'tip: HelpTip::');
    }

    public function testEveryGuideCalloutAScriptBuildsIsATipOrAListedNote(): void
    {
        $this->assertEachIsATipOrANote($this->lines('web/assets/js/app', 'js', 'tone: "guide"'), 'tip:');
    }

    public function testEveryListedNoteStillExists(): void
    {
        $lines = array_merge($this->lines('src/Web/Views', 'php', 'CalloutTone::Guide'), $this->lines('web/assets/js/app', 'js', 'tone: "guide"'));
        foreach (array_keys(self::STATE_NOTES) as $hook) {
            $found = array_filter($lines, static fn(string $line): bool => str_contains($line, $hook));
            self::assertNotSame([], $found, 'No guide callout carries ' . $hook . ' now, so remove it from the list.');
        }
    }

    /** @param list<string> $lines */
    private function assertEachIsATipOrANote(array $lines, string $tipMark): void
    {
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            if (str_contains($line, $tipMark)) {
                continue;
            }
            $notes = array_filter(array_keys(self::STATE_NOTES), static fn(string $hook): bool => str_contains($line, $hook));
            self::assertNotSame([], $notes, 'This guide callout neither hides with an X nor is a listed note: ' . trim($line));
        }
    }

    /** @return list<string> each line under the folder that names the guide tone */
    private function lines(string $folder, string $extension, string $needle): array
    {
        $lines = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/' . $folder));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== $extension || $file->getFilename() === 'callout.js') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $line) {
                if (str_contains($line, $needle)) {
                    $lines[] = $file->getFilename() . ': ' . $line;
                }
            }
        }

        return $lines;
    }
}

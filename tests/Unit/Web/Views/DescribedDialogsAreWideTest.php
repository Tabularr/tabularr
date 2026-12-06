<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A dialog whose rows set a label and its description beside each field, a
 * `.modal-form-grid--described`, is at least `modal-size--lg`, because modals.css gives the
 * descriptions of a large dialog a column of about 60 characters, where a medium dialog's column
 * wraps them at about 30 into paragraphs of four to six lines and makes the dialog scroll.
 * A balanced grid shares its row between the two sides and is not held.
 */
final class DescribedDialogsAreWideTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    /** The sizes that give a described form its wide description column, or more room. */
    private const array WIDE_ENOUGH = ['lg', 'standard', 'builder', 'wide', 'elastic', 'xl'];

    /**
     * Dialogs that wait for a change of their own, each with why.
     *
     * @var array<string, string>
     */
    private const array EXCEPTIONS = [
        'partials/settings/triggers/wizard-modal.php' => 'The trigger wizard is being changed by REVIEW-FIRST-RUN-AND-DESKTOP, so its width waits for that change to land.',
    ];

    public function testEveryDialogWithADescribedFormIsLargeEnoughForItsDescriptions(): void
    {
        $narrow = [];
        $used = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::VIEWS) + 1));
            $source = (string) file_get_contents($file->getPathname());
            foreach (self::narrowDescribedDialogs($source) as $line) {
                if (isset(self::EXCEPTIONS[$relative])) {
                    $used[$relative] = true;
                    continue;
                }
                $narrow[] = $relative . ':' . $line;
            }
        }

        self::assertSame([], $narrow, 'A dialog with a described form takes modal-size--lg, so its descriptions get a column of about 60 characters.');
        self::assertSame([], array_keys(array_diff_key(self::EXCEPTIONS, $used)), 'These exceptions name a dialog that is wide enough now, so remove them.');
    }

    public function testTheCheckFindsAMediumDialogAndPassesALargeOneAndABalancedForm(): void
    {
        $medium = "<div class=\"modal-content modal-size--md\">\n<form class=\"modal-form-grid modal-form-grid--described\">";
        $large = "<div class=\"modal-content modal-size--lg\">\n<form class=\"modal-form-grid modal-form-grid--described\">";
        $balanced = "<div class=\"modal-content modal-size--md\">\n<form class=\"modal-form-grid modal-form-grid--described modal-form-grid--balanced\">";

        self::assertSame([1], self::narrowDescribedDialogs($medium));
        self::assertSame([], self::narrowDescribedDialogs($large));
        self::assertSame([], self::narrowDescribedDialogs($balanced));
        self::assertSame([], self::narrowDescribedDialogs('<form class="modal-form-grid modal-form-grid--described">'), 'A form outside a dialog of its file is left to the dialog that holds it.');
    }

    /**
     * The line of each dialog in the source that holds a described form and is narrower than
     * large. A form belongs to the nearest dialog opened before it in its file.
     *
     * @return list<int>
     */
    private static function narrowDescribedDialogs(string $source): array
    {
        preg_match_all('/class="modal-content\b[^"]*?(?:modal-size--([a-z]+))?[^"]*"/', $source, $dialogs, PREG_OFFSET_CAPTURE);
        preg_match_all('/class="[^"]*\bmodal-form-grid--described\b[^"]*"/', $source, $forms, PREG_OFFSET_CAPTURE);
        $narrow = [];
        foreach ($forms[0] as [$form, $offset]) {
            if (str_contains($form, 'modal-form-grid--balanced')) {
                continue;
            }
            $holder = null;
            foreach ($dialogs[0] as $index => [$dialog, $dialogOffset]) {
                if ($dialogOffset < $offset) {
                    $holder = $index;
                }
            }
            if ($holder === null) {
                continue;
            }
            preg_match('/modal-size--([a-z]+)/', $dialogs[0][$holder][0], $size);
            if (!in_array($size[1] ?? 'xl', self::WIDE_ENOUGH, true)) {
                $narrow[] = substr_count(substr($source, 0, $dialogs[0][$holder][1]), "\n") + 1;
            }
        }

        return array_values(array_unique($narrow));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every confirmation goes through `app/confirm`, so a change to how confirms look reaches
 * them all.
 *
 * A dialog view or script whose red or amber button submits it is a confirm drawn by hand.
 * It fails the build unless EXCEPTIONS lists it with the reason it is not a yes-or-no
 * question. `app/confirm` itself draws its buttons from a variant, never from this markup.
 */
final class ConfirmsGoThroughTheConfirmScriptTest extends TestCase
{
    private const string VIEWS_ROOT = 'src/Web/Views';

    private const string SCRIPTS_ROOT = 'web/assets/js/app';

    /** Each dialog with a red or amber submit that is not a confirm, and why. */
    private const array EXCEPTIONS = [
        'src/Web/Views/partials/ctx-dialog-path-copy.php' => 'Copy to Folder asks for a destination and picks Files, Folders or Titles, and its red Folders button names a copy that takes the files the filters hide, which a yes-or-no confirm cannot hold.',
        'src/Web/Views/partials/ctx-dialog-path-move.php' => 'Move to Folder asks for a destination and picks Files, Folders or Titles, and its red Folders button names a move that takes the files the filters hide, which a yes-or-no confirm cannot hold.',
        'src/Web/Views/partials/ctx-dialog-trash.php' => 'Delete picks Files, Folders or Titles with the Move and Copy mode switch, which a yes-or-no confirm cannot hold.',
        'src/Web/Views/partials/settings/tags/tag-merge.php' => 'Merge Into picks the tag to keep in a form, which a yes-or-no confirm cannot hold.',
    ];

    /** A button tag, with any PHP inside it, which may itself hold a `>`. */
    private const string BUTTON = '/<button\b(?:<\?.*?\?>|[^>])*>/s';

    /** A red or amber button class. The quiet red is a secondary action, never a commit. */
    private const string COMMIT_COLOR = '/\bbtn--(?:danger|primary-warning)\b(?!-)/';

    public function testNoDialogDrawsAConfirmOfItsOwn(): void
    {
        $found = [];
        foreach ($this->sources() as $path => $source) {
            if ($this->drawsAConfirm($source)) {
                $found[] = $path;
            }
        }

        self::assertSame(array_keys(self::EXCEPTIONS), $found, 'A confirm goes through app/confirm, or EXCEPTIONS says why it is not one.');
    }

    public function testTheCheckFindsAHandBuiltConfirm(): void
    {
        self::assertTrue($this->drawsAConfirm('<div class="modal-content"><form><button type="submit" class="btn btn--danger">Delete</button></form></div>'));
        self::assertTrue($this->drawsAConfirm('<div class="modal-content"><button type="submit" class="btn <?= $on ? \'btn--danger\' : \'btn--primary-warning\' ?>">Delete</button></div>'));
        self::assertTrue($this->drawsAConfirm('`<div class="modal-content"><button type="submit" class="btn btn--primary-warning">Move</button></div>`'));
    }

    public function testTheCheckPassesAnEditorsOwnRedActions(): void
    {
        self::assertFalse($this->drawsAConfirm('<div class="modal-content"><button type="button" class="btn btn--danger" data-action="ttag.delete-tag">Delete Tag</button><button type="submit" class="btn btn--primary">Save</button></div>'));
        self::assertFalse($this->drawsAConfirm('<div class="modal-content"><button type="submit" class="btn btn--danger-quiet">Delete</button></div>'));
        self::assertFalse($this->drawsAConfirm('<form><button type="submit" class="btn btn--danger">Delete</button></form>'));
    }

    private function drawsAConfirm(string $source): bool
    {
        if (!str_contains($source, 'modal-content')) {
            return false;
        }
        preg_match_all(self::BUTTON, $source, $matches);
        foreach ($matches[0] as $button) {
            if (str_contains($button, 'type="submit"') && preg_match(self::COMMIT_COLOR, $button) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> every dialog view and script but `app/confirm`, by path */
    private function sources(): array
    {
        $root = dirname(__DIR__, 4);
        $sources = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . self::VIEWS_ROOT, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $sources[self::VIEWS_ROOT . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/' . self::VIEWS_ROOT) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }
        foreach (glob($root . '/' . self::SCRIPTS_ROOT . '/*.js') ?: [] as $file) {
            if (basename($file) !== 'confirm.js') {
                $sources[self::SCRIPTS_ROOT . '/' . basename($file)] = (string) file_get_contents($file);
            }
        }
        ksort($sources);

        return $sources;
    }
}

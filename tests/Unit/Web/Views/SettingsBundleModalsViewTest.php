<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Backup\SettingsBundle\SettingsBundleService;
use PHPUnit\Framework\TestCase;

/**
 * The Export Settings and Import Settings dialogs on Settings → Backups: the left-out list
 * each encrypted part narrows, the encrypted parts, the import's count pill, and the import
 * scope that stays hidden until a file is parsed.
 */
final class SettingsBundleModalsViewTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../src/Web/Views/partials/settings-bundle-modals.php';

    private const string FORMS_CSS = __DIR__ . '/../../../../web/assets/css/app/forms.css';

    /**
     * Left Out of This File renders every {@see SettingsBundleService::LEFT_OUT} group and
     * item, and marks each group with the encrypted part that carries it, which
     * settings-bundle.js reads to hide the group while that part is checked.
     */
    public function testTheLeftOutListMarksEachGroupWithThePartThatCarriesIt(): void
    {
        $html = $this->render();

        self::assertStringContainsString('Left Out of This File', $html);
        $carriers = [];
        foreach (SettingsBundleService::LEFT_OUT as $group) {
            $carriers[] = $group['carried_by'];
            foreach ($group['items'] as $item) {
                self::assertStringContainsString(htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'), $html);
            }
        }
        self::assertSame([SettingsBundleService::GROUP_SECRETS, SettingsBundleService::GROUP_MACHINE, null], $carriers);

        preg_match_all('/<div class="bundle-left-out__group"\s*(?:data-carried-by="([a-z]+)")?\s*>/', $html, $matches);
        self::assertSame(['secrets', 'machine', ''], $matches[1]);
    }

    /** Every left-out item draws an icon of its own rather than the fallback. */
    public function testEveryLeftOutItemHasItsOwnIcon(): void
    {
        $html = $this->render();

        self::assertSame(10, preg_match_all('/<span class="icon-tile icon-tile--xs" aria-hidden="true"><i class="fa-solid ([a-z-]+)"/', $html, $matches));
        self::assertCount(10, array_unique($matches[1]));
    }

    /**
     * The export offers the sealed groups unchecked, apart from the shareable ones. The import
     * offers them as marked parts, which its script shows only for an opened encrypted file,
     * behind a password field it shows only for an encrypted file.
     */
    public function testTheSealedGroupsStartUncheckedAndTheImportHasAHiddenPassword(): void
    {
        $html = $this->render();

        foreach (SettingsBundleService::SEALED_GROUPS as $group) {
            self::assertMatchesRegularExpression('/name="sealed\[\]"\s+value="' . $group . '">/', $html);
            self::assertMatchesRegularExpression('/<label class="choice-card choice-card--with-desc" data-bundle-sealed-part><input type="checkbox" name="groups\[\]" value="' . $group . '" checked>/', $html);
            self::assertSame(1, preg_match_all('/name="groups\[\]" value="' . $group . '"/', $html), 'only the import offers it as a group');
        }
        self::assertMatchesRegularExpression('/id="settings-bundle-import-password-field" hidden/', $html);
        self::assertStringContainsString('name="bundle_password"', $html);
    }

    /**
     * The count is the one line in a group option that is about the FILE rather than about
     * the group. It carries the shared badge recipe so it reads as a figure at a glance, and
     * it ships EMPTY: settings-bundle.js fills it once a bundle has been parsed, and
     * `.bundle-group-count:empty` keeps a stub of a pill off the screen until then.
     */
    public function testTheImportCountIsAPillAndStartsEmpty(): void
    {
        $html = $this->render();

        self::assertMatchesRegularExpression(
            '/<small class="[^"]*\bbadge\b[^"]*\bbundle-group-count\b[^"]*"\s+data-bundle-group-count><\/small>/',
            $html,
        );
    }

    /**
     * The scope picker is hidden by the `hidden` attribute, and `.field` is a flex
     * container. Equal specificity, and the class rule wins on source order. So without an
     * explicit rule the picker never hid, and every group sat there saying "Not in this
     * file" about a file the user had not chosen yet.
     */
    public function testTheImportScopeStartsHiddenAndFormsCssCanActuallyHideIt(): void
    {
        self::assertStringContainsString(
            '<div class="field" id="settings-bundle-import-scope" hidden>',
            $this->render(),
        );

        $css = (string) file_get_contents(self::FORMS_CSS);
        self::assertMatchesRegularExpression(
            '/\.field\[hidden\]\s*\{\s*display:\s*none;\s*\}/',
            $css,
            'forms.css no longer makes the hidden attribute win over .field { display: flex }.',
        );
    }

    /** The Saved Presets card says that a preset of the file replaces the preset here of its name, and which ones Import Complete names. */
    public function testTheSavedPresetsCardSaysAPresetOfTheSameNameIsReplaced(): void
    {
        self::assertStringContainsString(
            'Column, filter, style, rename, and track title presets. A preset from the file replaces the preset here that has the same name, and Import Complete names each one whose settings the file changed. Tag workspaces stay behind.',
            $this->render(),
        );
    }

    private function render(): string
    {
        $csrfEsc = 'csrf-token';

        ob_start();
        try {
            include self::PARTIAL;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}

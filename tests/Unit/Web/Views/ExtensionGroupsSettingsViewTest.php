<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\Extensions\ExtensionGroupDefaults;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Extension Groups settings table decides, per row, whether a group is built-in. That
 * one boolean drives the badge AND whether a Delete button is offered, so getting it wrong
 * hands the user a Delete action for a group that cannot be deleted. It either fails or
 * comes straight back on the next reset.
 *
 * The view used to answer it from a hand-written list of the four names, with a comment
 * asking whoever edited ExtensionGroupDefaults to remember this file. It now reads the
 * defaults directly (they are a plain class constant, so the "avoids extra PHP-DI"
 * justification for copying them never applied). These tests drive the rendered HTML so
 * the classification is checked where it is actually used, not by re-asserting the list.
 */
final class ExtensionGroupsSettingsViewTest extends TestCase
{
    public function testEveryBuiltInGroupIsBadgedAsBuiltInAndCannotBeDeleted(): void
    {
        $builtIn = array_keys(ExtensionGroupDefaults::BUILT_IN_GROUPS);
        self::assertGreaterThanOrEqual(4, count($builtIn), 'The defaults came back empty.');

        $html = $this->render(array_fill_keys($builtIn, ['mkv']));

        foreach ($builtIn as $group) {
            $row = $this->rowFor($html, $group);

            self::assertStringContainsString(
                '>Built-in<',
                $row,
                sprintf('The %s group is not shown as built-in.', $group),
            );
            self::assertStringNotContainsString(
                'hx-delete',
                $row,
                sprintf('The %s group offers a destructive button; a built-in group has nothing to delete.', $group),
            );
            self::assertStringContainsString(
                '>Edit',
                $row,
                sprintf('The %s group is missing its Edit button.', $group),
            );
        }
    }

    /**
     * The positive control for the assertion above. A custom group DOES get an hx-delete
     * button, so "no hx-delete" is a real observation about built-ins rather than a string
     * that never appears in this template.
     */
    public function testAUserDefinedGroupDoesOfferDeletion(): void
    {
        $row = $this->rowFor($this->render(['my-archives' => ['7z']]), 'my-archives');

        self::assertStringContainsString('hx-delete', $row);
        self::assertStringContainsString('>Custom<', $row);
    }

    /**
     * A built-in group with a database override is neither of the two simple cases: it is
     * badged "overridden" and its destructive button resets it to the default instead of
     * deleting it. Covered because it is the branch that decides whether a user can undo
     * their own override.
     */
    public function testAnOverriddenBuiltInGroupIsBadgedOverriddenAndOffersAReset(): void
    {
        $builtIn = array_key_first(ExtensionGroupDefaults::BUILT_IN_GROUPS);
        self::assertIsString($builtIn);

        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/extension-groups-settings.php', [
            'mergedGroups'  => [$builtIn => ['mkv']],
            'overrideNames' => [$builtIn],
            'csrfToken'     => 'test-token',
            'error'         => '',
        ]);

        $row = $this->rowFor($html, $builtIn);

        self::assertStringContainsString('>Overridden<', $row);
        self::assertSame(1, preg_match('#<span class="badge badge--info">Overridden</span>#', $row), 'An override is the person\'s own choice, so its badge takes the info tone and never the warning tone.');
        self::assertStringContainsString('hx-delete', $row, 'An overridden group must offer a reset.');
    }

    /** Delete and Reset ask one question, which counts the files that leave the library with the rules. */
    public function testDeleteAndResetCountTheFilesTheyTakeOutOfTheLibrary(): void
    {
        $builtIn = array_key_first(ExtensionGroupDefaults::BUILT_IN_GROUPS);
        self::assertIsString($builtIn);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/extension-groups-settings.php', [
            'mergedGroups'  => [$builtIn => ['mkv'], 'my-archives' => ['7z']],
            'overrideNames' => [$builtIn],
            'error'         => '',
        ]);

        foreach ([$builtIn, 'my-archives'] as $group) {
            $row = $this->rowFor($html, $group);
            self::assertStringContainsString('data-confirm-preview="/ui/settings/scanning/extension-group-removal-preview"', $row);
            self::assertStringContainsString('data-confirm-preview-fields="{&quot;name&quot;:&quot;' . $group . '&quot;}"', $row);
            self::assertStringContainsString('data-confirm-preview-failed="How many indexed files this takes out of the library could not be counted."', $row);
        }
    }

    /**
     * The converse, which is what makes the test above mean something: a group that is not
     * in the defaults must NOT be badged built-in. Without this, a view that called
     * everything built-in would pass.
     */
    public function testAUserDefinedGroupIsNotBadgedAsBuiltIn(): void
    {
        $custom = 'my-archives';
        self::assertArrayNotHasKey($custom, ExtensionGroupDefaults::BUILT_IN_GROUPS);

        $row = $this->rowFor($this->render([$custom => ['7z', 'rar']]), $custom);

        self::assertStringNotContainsString('built-in', strtolower($row), 'A custom group was badged built-in.');
    }

    /**
     * Renders the partial and returns the markup.
     *
     * @param array<string, list<string>> $mergedGroups
     */
    private function render(array $mergedGroups): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/extension-groups-settings.php', [
            'mergedGroups'  => $mergedGroups,
            'overrideNames' => [],
            'csrfToken'     => 'test-token',
            'error'         => '',
        ]);
    }

    /**
     * The markup for one group's row. Sliced from the group's own name to the start of the
     * next row so an assertion cannot accidentally read a neighboring row's badge.
     */
    private function rowFor(string $html, string $group): string
    {
        $rows = explode('<tr', $html);
        foreach ($rows as $row) {
            if (str_contains($row, '>' . $group . '<') || str_contains($row, '"' . $group . '"')) {
                return $row;
            }
        }

        self::fail(sprintf('No row was rendered for the %s group.', $group));
    }
}

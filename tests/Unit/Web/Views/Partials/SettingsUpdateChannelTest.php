<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Update Channel picker, which is a field of the General page form in its This Install
 * section, and the update card on Status, which says the followed channel and points there.
 *
 * `updates.channel` had a registry row, a reader ({@see \App\Updates\UpdateSettings::channel()})
 * and no control once: the card stated "Following the beta channel" and offered no way to follow
 * anything else. What is asserted here is that the picker posts the setting with the General
 * page's Save, shows the stored pin, and is absent where there is no feed to follow.
 */
final class SettingsUpdateChannelTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
    }

    /**
     * The picker is a field of the General page form named by the setting, so it waits for the
     * page's Save, and the Status card no longer saves anything of its own.
     */
    public function testThePickerIsAFieldOfTheGeneralFormAndTheCardHasNone(): void
    {
        $general = $this->xpath($this->renderGeneral());
        $row = $this->element($general, '//form[@id="settings-general-form"]//section[@id="install"]//*[@data-setting-key="updates.channel"]');
        self::assertSame('', $row->getAttribute('hx-post'));
        self::assertSame('updates.channel', $this->comboConfig($this->renderGeneral())['name'] ?? null);

        $card = $this->xpath($this->render());
        self::assertSame(0, $this->countNodes($card, '//*[@id="updates-channel"] | //*[@hx-post="/settings/save"]'));
        self::assertSame(1, $this->countNodes($card, '//a[contains(@href, "/settings/general") and contains(@href, "updates.channel")]'));
    }

    /**
     * An unpinned install shows Automatic rather than its build channel, which would save a pin
     * nobody chose, and the options are the channel vocabulary.
     */
    public function testThePickerShowsAutomaticAndOffersTheChannelVocabulary(): void
    {
        $config = $this->comboConfig($this->renderGeneral());

        self::assertSame('', $config['value'] ?? null, 'an unpinned install must show Automatic, not its build channel');
        $options = $config['options'] ?? [];
        self::assertIsArray($options);
        $optionValues = array_column($options, 'value');

        self::assertSame('', $optionValues[0] ?? null, 'Automatic stays first');
        self::assertContains(AppVersion::channelKey(), $optionValues);
        self::assertContains(AppVersion::STABLE_CHANNEL, $optionValues);
    }

    /** Why Setup did not install the last update stays on the card, escaped, and is absent otherwise. */
    public function testTheCardShowsWhyTheLastUpdateWasNotInstalled(): void
    {
        $html = $this->render(['refusal' => 'Setup did not install the update. The data folder <C:> is a link.']);

        self::assertStringContainsString('Setup did not install the update. The data folder &lt;C:&gt; is a link.', $html);
        self::assertStringNotContainsString('settings-row-desc--warn', $this->render());
    }

    /** The refusal adds a row and takes nothing from the card, whichever way the host installs a release. */
    public function testARefusalShowsBesideTheButtonAndBesideTheCommands(): void
    {
        $reason = 'Setup did not install the update.';
        $release = ['state' => 'available', 'latestVersion' => '99.0.0', 'refusal' => $reason];

        $windows = $this->render(['canApply' => true] + $release);
        self::assertStringContainsString('data-update-action="apply"', $windows);
        self::assertStringContainsString($reason, $windows);

        $debian = new HostPackageManager(HostDistribution::Debian, 'Debian')->appUpdate('https://example.test/tabularr.deb', str_repeat('0', 64));
        $linux = $this->render(['manualUpdate' => $debian] + $release);
        self::assertStringContainsString('https://example.test/tabularr.deb', $linux);
        self::assertStringContainsString($reason, $linux);
    }

    /** A stored pin is what the control shows. Otherwise the next save changes it. */
    public function testAStoredPinIsTheSelectedOption(): void
    {
        self::assertSame('nightly', $this->comboConfig($this->renderGeneral(['updates.channel' => 'nightly']))['value'] ?? null);
    }

    /** An install with no feed configured has no channel to follow, so it gets no picker. */
    public function testAnUnconfiguredInstallGetsNoPicker(): void
    {
        $xpath = $this->xpath($this->render(['configured' => false]));

        self::assertSame(0, $this->countNodes($xpath, '//*[@id="updates-channel"]'));
        self::assertSame(0, $this->countNodes($this->xpath($this->renderGeneral([], false)), '//*[@id="updates-channel"]'));
        self::assertSame(1, $this->countNodes(
            $xpath,
            '//dd[contains(@class, "settings-fact-value")]/span[contains(@class, "settings-fact-caption")'
            . ' and contains(normalize-space(), "does not check for updates")]',
        ));
        self::assertSame(0, $this->countNodes(
            $xpath,
            '//dt[contains(normalize-space(), "does not check for updates")]',
        ));
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return $this->renderer->render('partials/settings/status/update-card.php', array_merge([
            'state'          => 'up_to_date',
            'currentVersion' => '0.1.0-beta',
            'latestVersion'  => '0.1.0-beta',
            'channel'        => AppVersion::channelKey(),
            'checkedAt'      => '',
            'notesUrl'       => '',
            'error'          => '',
            'canApply'       => false,
            'byHandOff'      => false,
            'configured'     => true,
            'channelPin'     => '',
            'csrfToken'      => 'csrf-token',
        ], $overrides));
    }

    /** @param array<string, string> $values */
    private function renderGeneral(array $values = [], bool $configured = true): string
    {
        $_SESSION['_csrf_token'] = 'csrf-token';

        return $this->renderer->render('pages/settings/general.php', [
            'values'            => $values,
            'defaults'          => SettingsRegistry::SETTING_DEFAULTS,
            'themes'            => ['dark' => 'Dark'],
            'automaticTimezone' => 'UTC',
            'updatesConfigured' => $configured,
            'channelChoices'    => [
                ['value' => '', 'label' => 'Automatic', 'description' => 'Follows the ' . ucfirst(AppVersion::channelKey()) . ' channel, which this build of Tabularr came from.'],
                ['value' => AppVersion::channelKey(), 'label' => ucfirst(AppVersion::channelKey())],
                ['value' => AppVersion::STABLE_CHANNEL, 'label' => ucfirst(AppVersion::STABLE_CHANNEL)],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function comboConfig(string $html): array
    {
        $mount = $this->element($this->xpath($html), '//*[@id="updates-channel"]');
        $decoded = json_decode($mount->getAttribute('data-combo'), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function countNodes(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->count();
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}

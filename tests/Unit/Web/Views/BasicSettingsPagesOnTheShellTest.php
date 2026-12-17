<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Core\Utils\SettingsPath;
use App\Web\Config\SettingsPage;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthRequirement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The seven basic settings pages on the shell (docs/SETTINGS_UI.md): each renders
 * its sections in the approved order, its rail names every one of them in that order, and
 * the pieces the sheet defines with their first consumer are on the page that consumes
 * them. The reference page has its own test, MediaTableSettingsViewTest.
 */
final class BasicSettingsPagesOnTheShellTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, bool}> slug, section ids in order, whether the rail carries the Show Advanced switch */
    public static function pageProvider(): iterable
    {
        yield 'tasks' => ['tasks', ['run-options', 'file-use-checks', 'working-directory', 'health-alerts', 'scheduler', 'workers', 'history'], true];
        yield 'scanning' => ['scanning', ['indexing', 'enrichment', 'extension-groups', 'new-paths', 'nfo-writing', 'new-subtitles', 'watcher', 'media-servers', 'safety', 'performance'], true];
        yield 'file-naming' => ['file-naming', ['long-names', 'version-tag', 'naming-formats', 'custom-formats'], true];
        yield 'general' => ['general', ['safety', 'appearance', 'date-time', 'install', 'memory', 'web-server'], true];
        yield 'tools' => ['tools', ['external-tools', 'executables'], true];
        yield 'security' => ['security', ['authentication', 'security-access-policy', 'security-sessions', 'network', 'api-tokens'], true];
        yield 'desktop' => ['desktop', ['default-apps', 'your-apps', 'window', 'title-bar'], false];
    }

    /** @param list<string> $sections */
    #[DataProvider('pageProvider')]
    public function testTheRailNamesEverySectionInPageOrder(string $slug, array $sections, bool $advancedSwitch): void
    {
        $html = $this->render($slug);

        $railStart = strpos($html, '<nav class="settings-rail"');
        self::assertNotFalse($railStart, $slug . ' must render a section rail.');
        $rail = substr($html, $railStart);

        $sectionOffset = -1;
        $railOffset = -1;
        foreach ($sections as $id) {
            $section = strpos($html, ' id="' . $id . '"');
            self::assertNotFalse($section, $slug . ': ' . $id . ' must be a section.');
            self::assertMatchesRegularExpression('/<section class="settings-section[^"]*" id="' . $id . '"/', $html, $slug . ': ' . $id . ' must be a section.');
            self::assertGreaterThan($sectionOffset, $section, $slug . ': ' . $id . ' is out of order on the page.');
            $sectionOffset = $section;

            $link = strpos($rail, 'href="#' . $id . '"');
            self::assertNotFalse($link, $slug . ': ' . $id . ' must be in the rail.');
            self::assertGreaterThan($railOffset, $link, $slug . ': ' . $id . ' is out of order in the rail.');
            $railOffset = $link;

            // A section Show Advanced hides is not in the rail while it is hidden.
            preg_match('/<section class="settings-section[^"]*" id="' . $id . '"([^>]*)>/', $html, $open);
            preg_match('/<a [^>]*href="#' . $id . '"([^>]*)>/', $rail, $anchor);
            $advanced = str_contains($open[1] ?? '', 'data-advanced');
            self::assertSame($advanced, str_contains($anchor[1] ?? '', 'data-advanced'), $slug . ': the rail link of ' . $id . ' is advanced exactly when its section is.');
            if ($advanced) {
                self::assertStringContainsString('<span class="badge badge--sm">Advanced</span>', $this->section($html, $id), $slug . '#' . $id . ' wears the Advanced tag.');
            }
        }

        self::assertSame(
            count($sections),
            substr_count($rail, 'class="section-nav-item section-nav-item--sm section-nav-item--strip-narrow settings-rail-link"'),
            $slug . ': the rail names the sections and nothing else.',
        );
        self::assertStringNotContainsString('id="show-advanced-toggle"', $rail, $slug . ': the Show Advanced switch sits in the header, never in the rail.');
        $header = substr($html, (int) strpos($html, '<div class="settings-action-bar-actions">'));
        $header = substr($header, 0, (int) strpos($header, '</header>'));
        self::assertSame($advancedSwitch, str_contains($header, 'id="show-advanced-toggle"'), $slug . ': the Show Advanced switch leads the header actions exactly when the page has advanced rows.');
        if ($advancedSwitch) {
            self::assertMatchesRegularExpression('/^<div class="settings-action-bar-actions">\s*<label class="switch[^"]*switch--caption-first/', $header, $slug . ': the switch comes first in the header actions.');
            self::assertStringContainsString('>Show Advanced</span>', $header, $slug . ': the switch is a name, so its label is in title case.');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function slugProvider(): iterable
    {
        foreach (self::pageProvider() as $name => $case) {
            yield $name => [$case[0]];
        }
    }

    /** A switch says its own state, so no row draws an Enabled or Disabled caption beside one. */
    #[DataProvider('slugProvider')]
    public function testNoRowCaptionsItsSwitch(string $slug): void
    {
        $html = $this->render($slug);

        self::assertStringNotContainsString('switch-label">Enabled', $html);
        self::assertStringNotContainsString('switch-label">Disabled', $html);
    }

    public function testTasksPageSendsATriggerToTheTriggersPage(): void
    {
        $html = $this->render('tasks');

        self::assertStringContainsString('href="/settings/triggers"', $html);
        self::assertStringContainsString('Settings' . SettingsPath::FIRST_ARROW, $html);
        self::assertStringContainsString('and select <span class="option-name">Add Trigger</span>.', $html);
        self::assertStringNotContainsString('integration', $html);
    }

    public function testAnAdvancedSectionWearsTheTagAndEveryRowInItIsAdvanced(): void
    {
        foreach (['tasks' => 'workers', 'general' => 'memory', 'tools' => 'executables', 'file-naming' => 'custom-formats', 'scanning' => 'safety'] as $slug => $id) {
            $section = $this->section($this->render($slug), $id);
            self::assertStringContainsString('<span class="badge badge--sm">Advanced</span>', $section, $slug . '#' . $id);
            self::assertSame(
                substr_count($section, 'class="settings-row"'),
                substr_count($section, 'class="settings-row" data-advanced'),
                $slug . '#' . $id . ': every row of a section tagged Advanced is advanced, so the section hides whole.',
            );
        }
    }

    public function testGeneralShowsTheDataDirectoryAsAReadOnlyField(): void
    {
        $section = $this->section($this->render('general', ['dataDir' => 'D:\\Tabularr\\data']), 'install');

        self::assertMatchesRegularExpression(
            '/<div class="control-affix control-affix--readonly settings-readonly" data-tooltip="Read only">\s*<input type="text" dir="auto" class="control control--mono settings-input-path" value="D:\\\\Tabularr\\\\data"\s+readonly/',
            $section,
        );
        self::assertStringContainsString('<span class="control-affix__lock" aria-label="Read only"><i class="fa-solid fa-lock"', $section);
        self::assertDoesNotMatchRegularExpression('/<input[^>]*readonly[^>]*\sname=/', $section, 'The read-only field has no name, so it never posts.');
    }

    public function testScanningRendersTheMediaInfoWorkersAsACheckboxBesideTheNumber(): void
    {
        $section = $this->section($this->render('scanning'), 'performance');

        self::assertStringContainsString('<label class="auto-field__mode settings-check">', $section);
        self::assertStringContainsString('name="mediainfo_workers"', $section);
        self::assertStringContainsString('data-automatic-number', $section);
    }

    public function testDesktopLoadsTheDefaultAppsCardUnderAHeaderThePageOwns(): void
    {
        $section = $this->section($this->render('desktop'), 'default-apps');

        self::assertStringContainsString('<h2>Default Apps <span class="badge badge--sm">Every computer</span></h2>', $section);
        self::assertStringContainsString('id="opening-rules-status"', $section);
        self::assertMatchesRegularExpression('#<button[^>]*id="opening-rules-add"[^>]*data-action="opening-rule.add" disabled>#', $section);
        self::assertStringContainsString('<div id="opening-rules-settings" class="card card--flush" data-settings-form-exclude', $section);
        self::assertStringContainsString('hx-get="/partials/settings/opening-rules" hx-trigger="load, retry"', $section);
        self::assertStringContainsString('hx-target="this" hx-swap="outerHTML"', $section);
    }

    /**
     * Your Apps is a frame the desktop app fills: a flush card whose list rows take the list row
     * height, where a browser tab sees the line saying apps are named in the desktop app, and Add
     * App disabled.
     */
    public function testDesktopRendersYourAppsAsAFrameTheDesktopAppFills(): void
    {
        $section = $this->section($this->render('desktop'), 'your-apps');

        self::assertStringContainsString('<h2>Your Apps ', $section);
        self::assertStringContainsString('<div class="card card--flush desktop-settings-card" data-your-apps data-settings-form-exclude>', $section);
        self::assertStringContainsString('<div class="default-apps-apps" role="list" aria-label="Your apps" data-your-apps-list></div>', $section);
        self::assertStringContainsString('Each computer names its own apps in Tabularr Desktop.', $section);
        self::assertMatchesRegularExpression('#<button[^>]*id="your-apps-add"[^>]*data-action="your-apps.add" disabled>#', $section);
    }

    /**
     * A browser tab sees every section, every control disabled at its default, and a callout
     * that says where the settings are changed. Nothing on the page is hidden.
     */
    public function testDesktopShowsEverySectionDisabledAtItsDefaultsUnderACallout(): void
    {
        $html = $this->render('desktop');

        $page = substr($html, 0, (int) strpos($html, '<div id="opening-rule-modal"'));
        self::assertStringNotContainsString(' hidden', $page, 'Nothing on the Desktop page is hidden.');
        self::assertStringContainsString('<div class="settings-page" data-desktop-settings>', $html);
        self::assertStringContainsString('<div class="settings-page-main" data-desktop-settings-main>', $html);
        self::assertStringContainsString('<nav class="settings-rail"', $html);
        foreach (['window', 'default-apps', 'your-apps', 'title-bar'] as $id) {
            self::assertStringContainsString('<section class="settings-section" id="' . $id . '">', $html);
        }

        $start = (int) strpos($html, 'desktop-settings-browser-note');
        $note = substr($html, $start, (int) strpos($html, '</div>', $start) - $start);
        $note = (string) preg_replace('/\s+/', ' ', str_replace('&nbsp;', ' ', strip_tags($note)));
        self::assertStringContainsString('Open Tabularr Desktop on a computer to change them there.', $note);
        self::assertStringContainsString('In a browser, this page shows their default values.', $note);
        self::assertStringContainsString('<div class="callout callout--sm desktop-settings-note" id="desktop-settings-machine-note"></div>', $html);
        foreach (['your-apps', 'window', 'title-bar'] as $id) {
            self::assertGreaterThan($start, strpos($html, '<section class="settings-section" id="' . $id . '">'), $id . ' is under the note.');
            self::assertMatchesRegularExpression(
                '#<h2>[^<]+<span class="settings-in-browser"><span class="badge badge--sm">Desktop app only</span></span><span class="settings-in-desktop"><span class="badge badge--sm">This computer</span></span></h2>#',
                $this->section($html, $id),
            );
            self::assertStringContainsString('desktop-settings-wait', $this->section($html, $id), $id . ' loads in the shell until its values arrive.');
        }
        self::assertLessThan($start, strpos($html, '<section class="settings-section" id="default-apps">'));
        self::assertSame(1, substr_count($html, '<div class="settings-rail-group">Every Computer</div>'));
        self::assertSame(1, substr_count($html, '<span class="settings-in-desktop">This Computer</span>'));

        $window = $this->section($html, 'window');
        self::assertStringContainsString('<div class="callout callout--sm" id="desktop-window-note"></div>', $window);
        foreach (['desktop-keep-in-tray', 'desktop-still-running-notice', 'desktop-start-at-logon'] as $id) {
            self::assertMatchesRegularExpression('#<input[^>]*id="' . $id . '"[^>]*>#', $window);
            preg_match('#<input[^>]*id="' . $id . '"[^>]*>#', $window, $input);
            self::assertStringContainsString(' checked', $input[0] ?? '', $id . ' renders its default, on.');
            self::assertStringContainsString(' disabled', $input[0] ?? '', $id . ' is disabled until the shell answers.');
        }
        self::assertStringContainsString('id="desktop-title-bar-app" name="desktop-title-bar" value="app" checked disabled>', $html);
        self::assertStringContainsString('<p class="settings-header-sub">Changes in the <span class="option-name">Default Apps</span> and <span class="option-name">Your Apps</span> sections apply at once. Changes in the <span class="option-name">Window</span> and <span class="option-name">Title Bar</span> sections wait for the <span class="option-name">Save</span> button.</p>', $html);
        self::assertStringContainsString('<button id="desktop-settings-save" type="button" class="btn btn--primary" disabled>', $html);
        self::assertStringNotContainsString('js-settings-form', $html, 'Nothing on the Desktop page posts.');
    }

    public function testSecurityShowsATokenStatusAsABadgeAndItsActionsInTheSectionHeader(): void
    {
        $token = new \App\Auth\ApiToken(
            id: 7,
            label: 'Sonarr',
            token: 'tbr_live_secretsecretsecret',
            scopes: ['tasks:run'],
            revokedAt: null,
            lastUsedAt: null,
            createdAt: '2026-09-01 10:00:00',
            updatedAt: '2026-09-01 10:00:00',
        );
        $section = $this->section($this->render('security', ['tokens' => [$token]]), 'api-tokens');

        self::assertStringContainsString('<span class="badge badge--accent"><span class="state-dot" aria-hidden="true"></span>Active</span>', $section);
        self::assertStringContainsString('<div class="settings-section-actions"><button type="button" id="api-token-create-open"', $section);
        self::assertStringNotContainsString('id="webhook-setup-open"', $section, 'Triggers are added on the Triggers page.');
        self::assertStringNotContainsString('tbr_live_secretsecretsecret', $section, 'The page carries the mask, never the token.');
    }

    /**
     * The Subtitles page's line says what it holds, so its one section has no line that says it
     * again, and each list spans the card under its text, so a string of a cue's length fits.
     */
    public function testSubtitlesSaysWhatItHoldsOnceAndGivesEachListTheCardsWidth(): void
    {
        $html = $this->render('subtitles');
        $section = $this->section($html, 'subtitle-cleaning');

        self::assertStringContainsString('What the tasks that clean subtitles always keep and always remove.', $html);
        self::assertStringNotContainsString('<p>', substr($section, 0, (int) strpos($section, '<div class="card">')), 'The section adds no line of its own.');
        self::assertSame(2, substr_count($section, '<div class="settings-row settings-row--block">'));
        self::assertSame(2, substr_count($section, '<textarea '));
    }

    public function testScanningLoadsTheExtensionGroupsCardUnderAHeaderThePageOwns(): void
    {
        $section = $this->section($this->render('scanning'), 'extension-groups');

        self::assertStringContainsString('<h2>Extension Groups</h2>', $section);
        self::assertStringContainsString('<div id="extension-groups-settings" class="card card--flush" data-settings-form-exclude', $section);
        self::assertStringContainsString('hx-target="this" hx-swap="outerHTML"', $section);

        $card = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/extension-groups-settings.php', [
            'mergedGroups' => ['video' => ['mkv', 'mp4']],
            'overrideNames' => [],
            'csrfToken' => 'test-token',
        ]);
        self::assertStringStartsWith('<div id="extension-groups-settings" class="card card--flush" data-settings-form-exclude>', trim($card));
        self::assertStringNotContainsString('<h2', $card, 'The answer is the card alone, so the header has one owner.');
    }

    /** The markup of one section, from its opening tag to its closing tag. */
    private function section(string $html, string $id): string
    {
        $start = strpos($html, ' id="' . $id . '"');
        self::assertNotFalse($start, $id . ' must be on the page.');
        $start = (int) strrpos(substr($html, 0, $start), '<section');
        $end = strpos($html, '</section>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /** @param array<string, mixed> $extra */
    private function render(string $slug, array $extra = []): string
    {
        $_SESSION['_csrf_token'] = 'test-token';
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('developmentMode', false);

        $payload = match ($slug) {
            'security' => [
                'webhookReaders'        => \Tests\Support\Connections\WebhookReadersFactory::create(),
                'authMethod'            => AuthMethod::Forms,
                'authRequirement'       => AuthRequirement::Enabled,
                'trustedProxies'        => '',
                'certificateValidation' => 'enabled',
                'sessionIdleMinutes'    => 0,
                'sessionMaxAgeDays'     => 0,
                'rememberMeDays'        => 30,
                'username'              => 'admin',
                'hasCredential'         => true,
                'tokens'                => [],
                'scopeGroups'           => [],
                'tasks'                 => [],
                'presets'               => [],
                'apiBasePath'           => '/api/v1',
                'showAdvancedSettings'  => false,
            ],
            'desktop' => [],
            default => [
                'values'               => [],
                'defaults'             => SettingsRegistry::definitions(),
                'showAdvancedSettings' => false,
                'themes'               => ['dark' => 'Dark', 'light' => 'Light'],
                'automaticTimezone'    => 'Europe/Berlin',
                'dataDir'              => 'C:/data',
                'automatic'            => [],
                'encoderConnectionNames' => [],
                'external_tools'       => array_fill_keys(
                    SettingsPage::externalToolKeys(),
                    ['label' => 'Tool', 'desc' => 'Purpose', 'path' => '', 'resolved' => 'tool', 'status' => ''],
                ),
                'tempDirDefault'       => 'C:/data/temp',
                'versionTag'           => ['previewHtml' => '', 'warningHtml' => '', 'hasServarrConnection' => false],
                'sonarrConnectionName' => '',
                'radarrConnectionName' => '',
            ],
        };

        return $renderer->render('pages/settings/' . $slug . '.php', $extra + $payload);
    }
}

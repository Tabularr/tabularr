<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MetadataSource;
use App\Config\ServiceIconCatalog;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Web\PlexProvider\PlexProviderNeeds;
use App\Web\PlexProvider\PlexProviderStatusLine;
use App\Web\Presenters\StatusTone;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Metadata page: a wide page with five sections in one page form and no rail, whose priority
 * list names only the sources that have a connection, and whose field orders say why a field has
 * one of its own.
 */
final class SettingsMetadataViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }

    /**
     * The Custom Metadata Provider for Plex rows follow the steps a person takes, each with its fact beside
     * its label, and Left Out opens the connection that needs a key on the Connections page.
     */
    public function testThePlexProviderRowsFollowTheStepsWithEachFactBesideItsLabel(): void
    {
        $rows = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-rows.php', ['plexProviderOn' => true, 'plexProviderHost' => 'http://192.168.1.10:7676']));
        $labels = [];
        foreach ($rows->query('//*[contains(concat(" ", @class, " "), " settings-row ")]/div[@class="settings-row-key"]//strong') ?: [] as $label) {
            $labels[] = $label instanceof \DOMElement ? trim($label->textContent) : '';
        }
        self::assertSame(['Tabularr Metadata Provider', 'Address for Plex', 'Address', 'Plex Libraries', 'Recent Requests'], $labels);
        foreach (['plex-provider-base', 'plex-provider-address'] as $id) {
            self::assertSame(1, $this->nodeCount($rows, '//div[contains(@class, "settings-row-value")]//*[@id="' . $id . '"]'), $id . ' stands in the value column, beside its label.');
        }
        self::assertSame(1, $this->nodeCount($rows, '//input[@id="plex-provider-base" and @name="plex_provider.host" and @value="http://192.168.1.10:7676" and @data-saved-host="http://192.168.1.10:7676"]'), 'The saved address is the field and what the address starts with.');
        self::assertSame(1, $this->nodeCount($rows, '//div[@data-setting-key="plex_provider.enabled" and @hx-post="/settings/connections/plex-provider/switch" and @hx-params="enabled" and @data-settings-form-exclude]'), 'The Tabularr Metadata Provider switch acts at once and stays out of the page form.');
        self::assertStringContainsString('This switch acts at once, without the Save button.', $this->text($rows, '//div[@class="settings-row-key"][strong="Tabularr Metadata Provider"]/*[@class="settings-row-desc"]'));
        self::assertSame(1, $this->nodeCount($rows, '//div[@id="plex-provider-requests-list" and contains(concat(" ", @class, " "), " settings-row-value--stack ")]'), 'The filters, the list, and the pager stand one under another.');
        self::assertSame(1, $this->nodeCount($rows, '//div[@id="plex-provider-requests" and @hidden and contains(concat(" ", @class, " "), " plex-provider-requests ")]'), 'Recent Requests starts closed, and Show Recent Requests opens it.');
        self::assertSame(
            'Add to Plex adds the address to a Plex connection at once and switches the libraries you check to the agent Tabularr Metadata Provider (TV Shows) or Tabularr Metadata Provider (Movies), which keeps Plex Series, or Plex Movie for a library of movies, as its primary provider. The connection needs Allow Changing Library Agents.',
            $this->text($rows, '//div[@class="settings-row-key"][strong="Plex Libraries"]/*[@class="settings-row-desc"]'),
        );
        self::assertStringContainsString('what Tabularr shows of shows, seasons, episodes, and movies', $this->text($rows, '//div[@class="settings-row-key"][strong="Tabularr Metadata Provider"]/*[@class="settings-row-desc"]'));
        $missing = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-rows.php', ['plexProviderOn' => true, 'plexProviderMissing' => [PlexProviderNeeds::PERMISSION]]));
        self::assertStringEndsWith(
            'The connection needs Allow Changing Library Agents. No Plex connection here has it turned on yet.',
            $this->text($missing, '//div[@class="settings-row-key"][strong="Plex Libraries"]/*[@class="settings-row-desc"]'),
        );

        $off = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-rows.php', ['plexProviderOn' => false]));
        self::assertStringContainsString('Turn it on to get the address.', $this->text($off, '//*[@class="settings-row-desc"]'));

        $status = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-status.php', [
            'lines' => [new PlexProviderStatusLine(StatusTone::Neutral, 'Plex has not asked yet.', steps: true)],
            'leftOut' => [
                ['text' => "TVDB's text, because the TVDB connection has no API key of your own.", 'connection' => 'thetvdb_main', 'type' => 'thetvdb'],
                ['text' => '3 series fetched from TVDB before its connection had your API key.', 'connection' => '', 'type' => ''],
            ],
        ]));
        self::assertSame('Plex has not asked yet.', trim($this->text($status, '//div[@class="settings-row-key"][strong="Last Asked"]/*[contains(@class, "inline-status")]')));
        self::assertSame(1, $this->nodeCount($status, '//div[contains(@class, "settings-row-value")]/button[@data-action="plex-provider.steps"]'));
        self::assertSame(2, $this->nodeCount($status, '//div[@class="settings-row-key"][strong="Left Out"]/*[contains(@class, "inline-status--warning")]'));
        $hrefs = [];
        foreach ($status->query('//div[contains(@class, "settings-row-value")]/a') ?: [] as $link) {
            $hrefs[] = $link instanceof \DOMElement ? $link->getAttribute('href') . ' ' . $link->getAttribute('data-tooltip') : '';
        }
        self::assertSame(['/settings/connections?edit_connection=thetvdb_main Opens the TVDB connection'], $hrefs);
        self::assertSame('Add a Key', trim($this->text($status, '//div[contains(@class, "settings-row-value")]/a')));

        $asked = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-status.php', [
            'lines' => [new PlexProviderStatusLine(StatusTone::Success, 'Plex asked.')],
            'leftOut' => [],
        ]));
        self::assertSame(0, $this->nodeCount($asked, '//button[not(@data-action="plex-provider.requests")] | //a'), 'Plex asked, and every key is there.');
        self::assertSame('Show Recent Requests', trim($this->text($asked, '//button[@data-action="plex-provider.requests" and @aria-controls="plex-provider-requests" and @aria-expanded="false"]')), 'Last Asked opens and closes the list of what Plex asked.');

        $oldAddress = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-status.php', [
            'lines' => [new PlexProviderStatusLine(StatusTone::Warning, 'Attic still asks the old address.', steps: true)],
            'leftOut' => [],
        ]));
        self::assertSame(['Add It Manually', 'Show Recent Requests'], $this->texts($oldAddress, '//div[contains(@class, "settings-row-value")]/button'), 'The closed list can be opened while Add It Manually stands beside it.');
    }

    /**
     * Replace Address stands alone at the end of its column, where the buttons of the rows under
     * it stand, rather than in a row of actions that starts at the left.
     */
    public function testReplaceAddressIsAlignedWithTheButtonsUnderIt(): void
    {
        $rows = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-rows.php', ['plexProviderOn' => true]));

        self::assertSame(1, $this->nodeCount($rows, '//div[contains(concat(" ", @class, " "), " settings-row-value--stack ")]/button[contains(concat(" ", @class, " "), " btn ") and @data-action="plex-provider.replace"]'), 'A lone button in a stacked column stands at its end.');
        self::assertSame(0, $this->nodeCount($rows, '//*[contains(concat(" ", @class, " "), " settings-row-actions ")]'));
    }

    /**
     * The button that lists the steps to add the address in Plex by hand is named for that, both
     * beside Last Asked and in the Add to Plex dialog, and the line that points to it says its name.
     */
    public function testTheStepsToAddTheAddressByHandAreNamedAddItManually(): void
    {
        $status = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-status.php', [
            'lines' => [new PlexProviderStatusLine(StatusTone::Neutral, 'Plex has not asked yet.', steps: true)],
            'leftOut' => [],
        ]));
        self::assertSame(['Add It Manually', 'Show Recent Requests'], $this->texts($status, '//div[contains(@class, "settings-row-value")]/button'));

        $dialog = $this->xpath($this->renderer->render('partials/settings/metadata/plex-provider-dialog.php', ['servers' => [['value' => 'plex_main', 'label' => 'Attic']]]));
        self::assertSame(['Close', 'Add It Manually', 'Add to Plex'], $this->texts($dialog, '//div[contains(@class, "modal-footer__actions")]/button'));
        self::assertSame(0, substr_count($this->renderer->render('partials/settings/metadata/plex-provider-dialog.php', ['servers' => [['value' => 'plex_main', 'label' => 'Attic']]]), 'Show Steps'));
    }

    /**
     * The Add to Plex dialog and the Tabularr Metadata Provider rows set in semibold only what a
     * person must find at a glance: the two agent names a person types into Plex in the dialog, and
     * the permission the connection needs in the rows. Every other name reads as plain text,
     * because a paragraph with a dozen semibold names did not read.
     */
    public function testTheProviderTextsSetOnlyWhatAPersonLooksForInSemibold(): void
    {
        $dialog = $this->renderer->render('partials/settings/metadata/plex-provider-dialog.php', ['servers' => [['value' => 'plex_main', 'label' => 'Attic']]]);
        self::assertSame(
            ['Tabularr Metadata Provider (TV Shows)', 'Tabularr Metadata Provider (Movies)'],
            $this->texts($this->xpath($dialog), '//*[contains(concat(" ", @class, " "), " option-name ") or self::strong or self::b]'),
        );

        $rows = $this->renderer->render('partials/settings/metadata/plex-provider-rows.php', ['plexProviderOn' => true]);
        self::assertSame(
            ['Allow Changing Library Agents'],
            $this->texts($this->xpath($rows), '//*[contains(concat(" ", @class, " "), " settings-row-desc ")]//*[contains(concat(" ", @class, " "), " option-name ") or self::strong or self::b]'),
        );
    }

    public function testThePageIsAWideShellPageWithFiveSectionsInOnePageFormAndNoRail(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $this->payload()));

        $sections = [];
        foreach ($xpath->query('//section[contains(@class, "settings-section")]') ?: [] as $section) {
            $sections[] = $section instanceof \DOMElement ? $section->getAttribute('id') : '';
        }
        self::assertSame(['metadata-priority', 'field-order', 'metadata-providers', 'title-matching', 'plex-provider'], $sections);
        self::assertSame(1, $this->nodeCount($xpath, '//h1[normalize-space()="Metadata"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//header//a[@href="/settings/connections"]'), 'The page links to the services.');
        self::assertSame(0, $this->nodeCount($xpath, '//nav[@data-settings-rail]'));
        self::assertSame(0, $this->nodeCount($xpath, '//section[contains(@class, "settings-section")][count(div[contains(@class, "card")]) > 1]'), 'every section holds one card');
        self::assertSame(1, $this->nodeCount($xpath, '//div[@class="settings-page settings-page--wide" and @data-hide-advanced]'));
        self::assertSame(1, $this->nodeCount($xpath, '//header[@class="settings-action-bar"]//*[@id="show-advanced-toggle"]'));
        self::assertSame(3, $this->nodeCount($xpath, '//section[@data-advanced]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="plex-provider" and @data-advanced]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="plex-provider-address" or @id="plex-provider-status"]'), 'Off, it names no address and asks nothing.');
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="plex-provider-modal"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="metadata-priority" and @data-advanced]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="field-order" and @data-advanced]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="metadata-priority"]//h2[normalize-space(text())="Metadata Priority" and span[normalize-space()="Advanced"]]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="field-order"]//h2[normalize-space(text())="Field Order" and span[normalize-space()="Advanced"]]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="field-order"]//*[@id="metadata-field-priority"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="metadata-providers"]//h2[normalize-space()="Metadata Providers"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//form[@id="settings-metadata-form" and @hx-post="/settings/metadata/save" and @data-settings-form-post="changed"]//header//button[@id="settings-save-btn" and @type="submit"]'), 'The page saves with the Save button in its header.');
        self::assertSame(1, $this->nodeCount($xpath, '//form[@id="settings-metadata-form"]//header//button[@id="settings-reset-btn"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@hx-post="/settings/save"] | //form[@id="settings-metadata-form"]//form'), 'No row saves itself and no form nests in the page form.');
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="title-matching"]//*[@data-setting-key="metadata.match_titles"]//input[@name="metadata.match_titles"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="title-matching"]//input[@name="episode_guard.another_episode" and @value="1"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="title-matching"]//input[@name="episode_guard.not_matched" and @value="0"]'), 'A stored value shows.');
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="metadata-priority"]//input[@name="precedence" and @data-settings-post-changed]'));
    }

    /** With no connection at all the list still names MediaInfo. */
    /**
     * While matching is off, the top bar's count for Metadata Matches holds three other views, which
     * can be far larger than Title: No Match, so Match Titles by Name says in a sentence of its own
     * what the count holds then and where each part waits.
     */
    public function testMatchTitlesByNameSaysWhatTheTopBarCountsWhileItIsOff(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $this->payload()));

        $lines = [];
        foreach ($xpath->query('//*[@data-setting-key="metadata.match_titles"]//*[@class="settings-row-desc"]') ?: [] as $line) {
            $lines[] = trim((string) preg_replace('/\s+/', ' ', (string) $line->nodeValue));
        }
        self::assertCount(2, $lines, 'The shared description, then the sentence about the top bar.');
        self::assertSame(
            'While Match Titles by Name is off, no title waits under Title: No Match, so the number beside Metadata Matches in the top bar often counts the series that wait under Episode Matching or the files under Media Server Matching, which can be far more. The overview of the Metadata Matches page says which area the number counts.',
            $lines[1],
        );
        self::assertSame(1, $this->nodeCount($xpath, '//*[@data-setting-key="metadata.match_titles"]//*[@class="settings-row-desc"][2]//a[@href="/metadata-matches"]'), 'The page is a link.');
        self::assertSame(1, $this->nodeCount($xpath, '//*[@data-setting-key="metadata.match_titles"]//*[@class="settings-row-desc"][2]//a[@href="/metadata-matches/titles?view=notfound"]'), 'Title: No Match, which no search fills while the setting is off, is a link.');
    }

    public function testWithNoConnectionThePriorityListNamesMediaInfo(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', ['metadata_precedence' => MetadataSource::cases(), 'metadata_source_counts' => []]));
        $sources = [];
        foreach ($xpath->query('//ol[@id="metadata-priority-list"]/li') ?: [] as $li) {
            $sources[] = $li instanceof \DOMElement ? $li->getAttribute('data-metadata-source') : '';
        }
        self::assertSame(['mediainfo'], $sources);
    }

    /**
     * Provider Language and Certification Country are searchable pickers named by their settings,
     * which are fields of the page form.
     */
    public function testTheProviderLocaleSettingsArePickers(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $this->payload()));

        $language = $this->combo($xpath, 'metadata-provider-language');
        self::assertSame('metadata.provider_language', $language['name'] ?? null);
        self::assertTrue($language['searchable'] ?? null);
        self::assertSame('en-US', $language['value'] ?? null);
        self::assertSame([['value' => 'en-US', 'label' => 'English (United States)', 'group' => 'Common']], $language['options'] ?? null);

        $country = $this->combo($xpath, 'metadata-certification-country');
        self::assertSame('metadata.certification_country', $country['name'] ?? null);
        self::assertSame('GB', $country['value'] ?? null);
        self::assertSame(1, $this->nodeCount($xpath, '//div[@data-setting-key="metadata.certification_country"][not(@hx-trigger)]//*[@id="metadata-certification-country"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//section[@id="metadata-providers"]//input[@type="text"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//div[@data-setting-key="metadata.use_original_title"][not(@hx-trigger)]//input[@type="checkbox"]'));
    }

    /** The required provider choices fill the control column, so Both ends at the column's edge. */
    public function testTheRequiredProviderChoicesFillTheirColumn(): void
    {
        $payload = $this->payload();
        $payload['required_provider_options'] = ['tmdb' => 'TMDB', 'tvdb' => 'TVDB', 'both' => 'Both'];
        $payload['required_providers'] = ['metadata.required_movie_providers' => 'both'];
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $payload));

        self::assertSame(2, $this->nodeCount($xpath, '//section[@id="title-matching"]//div[contains(@class, "segmented-control--fill")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//section[@id="metadata-providers"]//div[contains(@class, "segmented-control--fill")]'), 'Matching is not a choice of which provider Tabularr prefers.');
        self::assertStringContainsString("They do not choose which source Tabularr prefers for a title's details", $this->text($xpath, '//section[@id="title-matching"]/header'));
        self::assertSame(1, $this->nodeCount($xpath, '//input[@id="required-movie-both"][@checked]'));
    }

    /**
     * The settings that choose the provider whose ID every movie and every series should have are
     * named Movie Matching and Series Matching, the word Metadata Matches uses for this work, and
     * each description says which titles Metadata Matches then asks about.
     */
    public function testTheRequiredProviderSettingsAreNamedForMatching(): void
    {
        $payload = $this->payload();
        $payload['required_provider_options'] = ['tmdb' => 'TMDB', 'tvdb' => 'TVDB', 'both' => 'Both'];
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $payload));

        foreach (['movie' => 'Movie Matching', 'series' => 'Series Matching'] as $kind => $label) {
            $row = '//div[@data-setting-key="metadata.required_' . $kind . '_providers"]';
            self::assertSame($label, trim($this->text($xpath, $row . '//div[@class="settings-row-key"]/strong')));
            self::assertSame(1, $this->nodeCount($xpath, $row . '//*[@aria-label="' . $label . '"]'), $label . ' names its choices.');
            self::assertStringContainsString(
                'asks you about a ' . $kind . ' that has no ID on the provider chosen here',
                (string) preg_replace('/\s+/', ' ', $this->text($xpath, $row . '//span[@class="settings-row-desc"]')),
            );
        }
    }

    /**
     * A field row says why it has an order of its own and Default while that order is the shipped
     * one. An open row whose order differs from the main one only in sources with no connection
     * names them.
     */
    public function testAFieldRowSaysWhyAndWhatItWaitsOn(): void
    {
        $payload = $this->payload();
        $payload['metadata_precedence'] = MetadataSource::fromValues(['servarr', 'plex', 'jellyfin', 'emby', 'mediainfo', 'themoviedb', 'thetvdb']);
        $payload['metadata_field_precedence'] = [
            'original_language' => MetadataSourcePrecedence::fieldDefaults($problem)['original_language'],
            'tvdb_id'           => [MetadataSource::from('plex'), MetadataSource::from('servarr'), MetadataSource::from('jellyfin'), MetadataSource::from('emby'), MetadataSource::from('mediainfo'), MetadataSource::from('themoviedb'), MetadataSource::from('thetvdb')],
        ];
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $payload));

        $summary = fn(string $field): string => trim($this->text($xpath, '//details[@data-metadata-field="' . $field . '"]//*[@data-metadata-field-order]'));
        $waits = fn(string $field): string => trim($this->text($xpath, '//details[@data-metadata-field="' . $field . '"]/p[@data-metadata-field-waits]'));
        self::assertSame('Default', $summary('original_language'), 'The shipped order of Original Language.');
        self::assertSame('Same as Metadata Priority until TMDB or TVDB is connected.', $waits('original_language'), 'The open row says what the order waits on.');
        self::assertSame('', $summary('tvdb_id'), 'A changed order says nothing on the right, and the open row shows it.');
        self::assertSame('', $waits('tvdb_id'));
        self::assertSame('Default', $summary('summary_id'), 'A field that ships following Metadata Priority and still does.');
        self::assertSame(0, $this->nodeCount($xpath, '//summary[contains(@class, "metadata-priority-field-summary")]//*[contains(., "Sonarr, Radarr, Lidarr")]'), 'No row lists its sources while closed.');
        self::assertStringContainsString('Sonarr reports English', $this->text($xpath, '//details[@data-metadata-field="original_language"]/summary'));
        self::assertSame(1, $this->nodeCount($xpath, '//details[@data-metadata-field="original_language"]/summary/i[contains(@class, "metadata-priority-field-chevron")]'));
        self::assertSame(1, $this->nodeCount($xpath, '//details[@data-metadata-field="original_language"]//button[@data-metadata-field-reset][normalize-space()="Use Metadata Priority"]'));
    }

    /** Every field two sources give has a row, and the ones a field leaves out follow a line of their own. */
    public function testEveryFieldHasARowAndListsWhatItDoesNotUse(): void
    {
        $payload = $this->payload();
        $payload['metadata_precedence'] = MetadataSource::cases();
        $payload['metadata_field_precedence'] = ['collection' => MetadataSource::fromValues(['servarr', 'themoviedb'])];
        $payload['metadata_field_unused'] = ['collection' => MetadataSource::fromValues(['plex', 'jellyfin', 'emby'])];
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $payload));

        $items = [];
        foreach ($xpath->query('//details[@data-metadata-field="collection"]//ol/li') ?: [] as $li) {
            self::assertInstanceOf(\DOMElement::class, $li);
            $items[] = $li->hasAttribute('data-metadata-unused') ? 'unused' : $li->getAttribute('data-metadata-source');
        }
        self::assertSame(['servarr', 'unused', 'plex'], $items, 'TMDB has no connection here.');
        self::assertSame('', trim($this->text($xpath, '//details[@data-metadata-field="collection"]//*[@data-metadata-field-order]')), 'Collection ships using TMDB and NFO files.');
        self::assertStringContainsString('a list someone made', $this->text($xpath, '//details[@data-metadata-field="collection"]/summary'));
        self::assertSame(1, $this->nodeCount($xpath, '//details[contains(@class, "metadata-priority-field--more")]//details[@data-metadata-field="summary_id"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//details[@data-metadata-field="rating_metacritic"]'), 'Only a media manager gives Metacritic, so there is nothing to order.');
    }

    /** Plex's collections are often lists, so Collection says when Plex is first in Metadata Priority and they are used. */
    public function testCollectionSaysWhenThePlexListsAreUsed(): void
    {
        $note = function (array $main, array $used, array $unused): string {
            $payload = ['metadata_precedence' => MetadataSource::fromValues($main), 'metadata_field_precedence' => ['collection' => MetadataSource::fromValues($used)], 'metadata_field_unused' => ['collection' => MetadataSource::fromValues($unused)]] + $this->payload();

            return trim($this->text($this->xpath($this->renderer->render('pages/settings/metadata.php', $payload)), '//details[@data-metadata-field="collection"]//*[@data-metadata-field-note="plex"][not(@hidden)]'));
        };
        $said = 'Plex is first in Metadata Priority and its collections are used here. They are often lists someone made.';

        self::assertSame($said, $note(['plex', 'servarr'], ['plex', 'servarr'], []));
        self::assertSame($said, $note(['plex', 'servarr'], ['servarr', 'plex'], []), 'They fill what Radarr leaves empty.');
        self::assertSame('', $note(['plex', 'servarr'], ['servarr'], ['plex']));
        self::assertSame('', $note(['servarr', 'plex'], ['servarr', 'plex'], []));

        $follows = $this->xpath($this->renderer->render('pages/settings/metadata.php', ['metadata_precedence' => MetadataSource::fromValues(['plex', 'servarr']), 'metadata_field_precedence' => [], 'metadata_field_unused' => []] + $this->payload()));
        self::assertSame($said, trim($this->text($follows, '//details[@data-metadata-field="collection"]//*[@data-metadata-field-note="plex"][not(@hidden)]')), 'Collection follows Metadata Priority.');
        self::assertSame(1, $this->nodeCount($follows, '//*[@data-metadata-field-note]'), 'No other field, and no other source.');
    }

    /** NFO files are in Field Order once a library path reads them, and until then a field is as it is without them. */
    public function testNfoFilesAreInFieldOrderOnceALibraryPathReadsThem(): void
    {
        $payload = $this->payload();
        $payload['metadata_precedence'] = MetadataSource::cases();
        $payload['metadata_field_precedence'] = ['tvmaze_id' => MetadataSource::fromValues(['servarr', 'plex', 'nfo', 'jellyfin', 'emby', 'themoviedb', 'thetvdb', 'mediainfo'])];
        $render = fn(int $paths): \DOMXPath => $this->xpath($this->renderer->render('pages/settings/metadata.php', ['metadata_source_counts' => ['nfo' => $paths, 'servarr' => 2, 'plex' => 1]] + $payload));
        $row = '//details[@data-metadata-field="tvmaze_id"]';
        $more = '//details[contains(@class, "metadata-priority-field--more")]';

        $off = $render(0);
        self::assertSame(1, $this->nodeCount($off, $more . $row));
        self::assertSame(0, $this->nodeCount($off, '//*[@id="metadata-field-priority"]//li[@data-metadata-source="nfo"]'));
        self::assertSame('', trim($this->text($off, $row . '//*[@data-metadata-field-order]')), 'TVmaze ID ships following Metadata Priority, and this one has an order of its own.');
        self::assertStringNotContainsString('NFO', $this->text($off, $row . '/summary'));
        self::assertSame(0, $this->nodeCount($off, '//details[@data-metadata-field="rating_metacritic"]'));

        $on = $render(1);
        self::assertSame(0, $this->nodeCount($on, $more . $row));
        self::assertStringContainsString('NFO files come after the media servers', $this->text($on, $row . '/summary'));
        self::assertSame(1, $this->nodeCount($on, $row . '//li[@data-metadata-source="nfo"]'));
        self::assertSame(1, $this->nodeCount($on, '//details[@data-metadata-field="rating_metacritic"]'));
    }

    public function testThePriorityListNamesOnlyTheSourcesThatHaveAConnection(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', $this->payload()));

        $sources = [];
        foreach ($xpath->query('//ol[@id="metadata-priority-list"]/li') ?: [] as $li) {
            $sources[] = $li instanceof \DOMElement ? $li->getAttribute('data-metadata-source') : '';
        }
        self::assertSame(['servarr', 'plex', 'mediainfo'], $sources);
        self::assertSame(1, $this->nodeCount($xpath, '//ol[@id="metadata-priority-list"]/li[@data-metadata-source="servarr"]//button[@data-metadata-move="up"][@disabled]'));
        self::assertSame(1, $this->nodeCount($xpath, '//ol[@id="metadata-priority-list"]/li[@data-metadata-source="mediainfo"]//button[@data-metadata-move="down"][@disabled]'));
        self::assertSame(0, $this->nodeCount($xpath, '//ol[@id="metadata-priority-list"][@hx-swap-oob]'));
    }

    /** A listed source shows its logo, or the letter tile when it has none, never an empty image. */
    public function testEveryPriorityRowShowsTheSourcesLogoOrTheLetterTile(): void
    {
        $counts = [];
        foreach (MetadataSource::cases() as $source) {
            $counts[$source->value] = 1;
        }
        $xpath = $this->xpath($this->renderer->render('pages/settings/metadata.php', ['metadata_precedence' => MetadataSource::cases(), 'metadata_source_counts' => $counts] + $this->payload()));

        foreach (MetadataSource::cases() as $source) {
            $row = '//ol[@id="metadata-priority-list"]/li[@data-metadata-source="' . $source->value . '"]';
            if (ServiceIconCatalog::hasLogo($source->value)) {
                self::assertSame(1, $this->nodeCount($xpath, $row . '//span[@data-logo="' . $source->logo() . '"]'), $source->value);
            } elseif ($source->value === MetadataSource::NFO) {
                self::assertSame(1, $this->nodeCount($xpath, $row . '//i[contains(@class, "settings-mark__icon")]'), 'NFO files are no service, so they show an icon.');
            } else {
                self::assertSame(1, $this->nodeCount($xpath, $row . '//span[contains(@class, "settings-mark--letter")]'), $source->value);
            }
            self::assertSame(0, $this->nodeCount($xpath, $row . '//span[@data-logo=""]'), $source->value);
        }
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'metadata_precedence'    => [MetadataSource::from('servarr'), MetadataSource::from('plex'), MetadataSource::from('jellyfin'), MetadataSource::from('emby'), MetadataSource::from('mediainfo')],
            'metadata_source_counts' => ['servarr' => 2, 'plex' => 1],
            'values'                 => ['episode_guard.not_matched' => '0'],
            'metadata_language_choice' => [
                'options' => [['value' => 'en-US', 'label' => 'English (United States)', 'group' => 'Common']],
                'value'   => 'en-US',
            ],
            'metadata_country_choice' => [
                'options' => [['value' => 'GB', 'label' => 'United Kingdom', 'group' => 'Countries']],
                'value'   => 'GB',
            ],
        ];
    }

    /**
     * The section keeps no warning on the page. Turning the Tabularr Metadata Provider on asks first, in a dialog that
     * says what can go wrong and what is needed, with a heading over each part, and names the needs
     * this install does not meet yet.
     */
    public function testTurningTheProviderOnAsksFirstWithWhatCanGoWrongAndWhatIsNeeded(): void
    {
        $page = $this->xpath($this->renderer->render('pages/settings/metadata.php', $this->payload() + ['plexProviderMissing' => [PlexProviderNeeds::PERMISSION, PlexProviderNeeds::THETVDB_KEY]]));

        self::assertSame(0, $this->nodeCount($page, '//section[@id="plex-provider"]//*[contains(@class, "experimental-notice") and contains(@class, "callout")][not(ancestor::template)]'), 'No warning stands on the page.');
        self::assertSame(1, $this->nodeCount($page, '//section[@id="plex-provider"]//template[@id="plex-provider-turn-on"]'));
        $dialog = '//template[@id="plex-provider-turn-on"]';
        self::assertSame(['Requirements', "TVDB's Episode Titles and Summaries"], $this->texts($page, $dialog . '//h3'));
        // A callout joins its last words with no-break spaces, which read as spaces here.
        $text = preg_replace('/\s+/', ' ', str_replace("\u{00A0}", ' ', $this->text($page, $dialog))) ?? '';
        foreach ([
            "Plex can ask Tabularr for what Tabularr shows of your TV shows and movies. Plex's custom metadata providers are still new, so a future version of Plex may change how they behave.",
            'Plex Series, or Plex Movie for a library of movies, must stay the primary provider of the agent, which is how Add to Plex sets it up.',
            "Never make Tabularr the primary provider. If you do, Plex matches every item in the library again using Tabularr's IDs, and your chosen posters and the original IMDb, TMDB, and TVDB IDs are gone until you switch the library back.",
            'Plex Media Server 1.43.0 or newer.',
            'A Plex connection in Tabularr with the Allow Changing Library Agents permission turned on. No Plex connection here has it turned on yet.',
            'Plex has to reach Tabularr at the address that Address for Plex saves.',
            'A TVDB connection that uses your own free API key, which is under Dashboard → API Keys on thetvdb.com. No TVDB connection here has a key of your own yet.',
            'One finished run of Get Latest from TVDB.',
            'TVDB lets its text be passed on only under your own key.',
            'The key has to be a v4 API key. The subscriber PIN that comes with a paid TVDB subscription gives a legacy API key instead.',
        ] as $sentence) {
            self::assertStringContainsString($sentence, $text);
        }
        self::assertSame(2, $this->nodeCount($page, $dialog . '//ol/li'), 'The two steps for TVDB are numbered.');
        self::assertSame(['Cancel', 'Turn On'], $this->texts($page, $dialog . '//div[contains(@class, "modal-footer")]//button'));
        self::assertSame(1, $this->nodeCount($page, $dialog . '//button[@data-action="plex-provider.turn-on"]'));

        $met = $this->xpath($this->renderer->render('pages/settings/metadata.php', $this->payload() + ['plexProviderMissing' => []]));
        self::assertStringNotContainsString('connection here has', $this->text($met, '//template[@id="plex-provider-turn-on"]'));
    }

    /** @return list<string> The trimmed text of every node an XPath expression selects. */
    private function texts(DOMXPath $xpath, string $expression): array
    {
        $texts = [];
        foreach ($xpath->query($expression) ?: [] as $node) {
            $texts[] = $node instanceof \DOMElement ? trim(preg_replace('/\s+/', ' ', $node->textContent) ?? '') : '';
        }

        return $texts;
    }

    /** @return array<mixed> The decoded combobox config of the picker with this id. */
    private function combo(DOMXPath $xpath, string $id): array
    {
        $config = json_decode($this->text($xpath, '//*[@id="' . $id . '"]/@data-combo'), true);
        self::assertIsArray($config);

        return $config;
    }

    /** The text of the first node an XPath expression selects. */
    private function text(DOMXPath $xpath, string $expression): string
    {
        $text = $xpath->evaluate('string(' . $expression . ')');
        self::assertIsString($text);

        return $text;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function nodeCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }
}

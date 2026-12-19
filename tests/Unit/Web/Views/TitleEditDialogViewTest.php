<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Servarr\Models\ServarrTitleEditField;
use App\Core\Files\WritePolicy;
use App\Core\Utils\NameMark;
use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleForm;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\ComboHosts;

/**
 * Pins the rows the Edit title dialog renders from a form, for the records the lab
 * measured: a Sonarr 4 series, a Sonarr 5 series with an episode file and a Radarr movie, and
 * for an app that did not answer.
 */
final class TitleEditDialogViewTest extends TestCase
{
    public function testSonarrFourSeriesRendersItsRowsWithNoLanguageOrEpisodeOrder(): void
    {
        $xpath = $this->render($this->form('Sonarr Main', 'Sonarr', 'series', [
            ServarrTitleEditField::Monitored->value => true,
            ServarrTitleEditField::NewSeasons->value => 'all',
            ServarrTitleEditField::SeasonFolder->value => false,
            ServarrTitleEditField::QualityProfile->value => '2',
            ServarrTitleEditField::SeriesType->value => 'standard',
            ServarrTitleEditField::Path->value => '/tv/Show',
            ServarrTitleEditField::Tags->value => ['1'],
        ]));

        self::assertSame(
            ['monitored', 'monitorNewItems', 'seasonFolder', 'qualityProfileId', 'seriesType', 'path', 'tags'],
            $this->rowKeys($xpath),
        );
        self::assertSame('Show in Sonarr Main', $this->text($xpath, '//p[@class="modal-header__subtitle"]'));
        self::assertSame('Edit Title', $this->text($xpath, '//h2[@id="title-edit-dialog-heading"]'));

        $monitored = $this->control($xpath, 'monitored');
        self::assertSame('checkbox', $monitored->getAttribute('type'));
        self::assertTrue($monitored->hasAttribute('checked'));
        self::assertSame('1', $monitored->getAttribute('data-initial'));
        self::assertSame('toggle', $monitored->getAttribute('data-title-edit-kind'));
        self::assertSame('0', $this->control($xpath, 'seasonFolder')->getAttribute('data-initial'));
        self::assertFalse($this->control($xpath, 'seasonFolder')->hasAttribute('checked'));
        self::assertSame(
            'Sonarr searches for this series while it is monitored.',
            $this->text($xpath, '//p[@id="title-edit-field-monitored-desc"]'),
        );

        self::assertSame(['1' => 'Any', '2' => 'HD-1080p'], $this->options($xpath, 'qualityProfileId'));
        self::assertSame('2', $this->selected($xpath, 'qualityProfileId'));
        self::assertSame(['standard' => 'Standard', 'daily' => 'Daily', 'anime' => 'Anime'], $this->options($xpath, 'seriesType'));
        self::assertSame('/tv/Show', $this->element($xpath, '//div[@data-title-edit-row="path"]//input[@readonly]')->getAttribute('value'));
        self::assertSame('Folder here: /media/Series/Show', $this->text($xpath, '//div[@data-title-edit-row="path"]//p[@class="field-help"]'));
        self::assertSame(['anime'], $this->texts($xpath, '//div[@data-title-edit-tags-list]/span'));
        self::assertCount(1, $xpath->query('//button[@data-title-edit-tags]') ?: []);
        self::assertCount(0, $xpath->query('//*[@data-title-edit-field="path" or @data-title-edit-field="tags"]') ?: []);
    }

    public function testSonarrFiveSeriesWithAnEpisodeFileShowsTheEpisodeOrderReadOnlyWithItsReason(): void
    {
        $xpath = $this->render($this->form('Sonarr 5', 'Sonarr', 'series', [
            ServarrTitleEditField::Monitored->value => true,
            ServarrTitleEditField::NewSeasons->value => 'none',
            ServarrTitleEditField::SeasonFolder->value => true,
            ServarrTitleEditField::QualityProfile->value => '1',
            ServarrTitleEditField::SeriesType->value => 'anime',
            ServarrTitleEditField::MetadataLanguage->value => '8',
            ServarrTitleEditField::EpisodeOrder->value => 'official',
            ServarrTitleEditField::Path->value => '/tv/Show',
            ServarrTitleEditField::Tags->value => [],
        ], 'Sonarr keeps the episode order of a series that has episode files.'));

        self::assertSame(
            ['monitored', 'monitorNewItems', 'seasonFolder', 'qualityProfileId', 'seriesType', 'language', 'seasonType', 'path', 'tags'],
            $this->rowKeys($xpath),
        );
        self::assertSame(['1' => 'English', '8' => 'Japanese'], $this->options($xpath, 'language'));
        self::assertSame('8', $this->selected($xpath, 'language'));

        self::assertTrue($this->combo($xpath, 'seasonType')['disabled'] ?? false);
        self::assertSame(['official' => 'Aired Order', 'dvd' => 'DVD Order'], $this->options($xpath, 'seasonType'));
        self::assertSame(
            'Sonarr keeps the episode order of a series that has episode files.',
            $this->text($xpath, '//div[@data-title-edit-row="seasonType"]//p[@class="field-help"]'),
        );
        self::assertFalse($this->combo($xpath, 'language')['disabled'] ?? true);
        self::assertSame(['No tags'], $this->texts($xpath, '//div[@data-title-edit-tags-list]/span'));
    }

    public function testRadarrMovieRendersMinimumAvailabilityAndNoSonarrRows(): void
    {
        $xpath = $this->render($this->form('Radarr', 'Radarr', 'movie', [
            ServarrTitleEditField::Monitored->value => false,
            ServarrTitleEditField::QualityProfile->value => '2',
            ServarrTitleEditField::MinimumAvailability->value => 'released',
            ServarrTitleEditField::Path->value => '/movies/Movie (2020)',
            ServarrTitleEditField::Tags->value => ['1'],
        ]), hasAutoTagRules: true);

        self::assertSame(['monitored', 'qualityProfileId', 'minimumAvailability', 'path', 'tags'], $this->rowKeys($xpath));
        self::assertSame(
            ['announced' => 'Announced', 'inCinemas' => 'In cinemas', 'released' => 'Released'],
            $this->options($xpath, 'minimumAvailability'),
        );
        self::assertSame('released', $this->selected($xpath, 'minimumAvailability'));
        self::assertSame('Radarr searches for this movie while it is monitored.', $this->text($xpath, '//p[@id="title-edit-field-monitored-desc"]'));
        self::assertStringContainsString(
            'Auto tagging rules in Radarr can change this title\'s tags when you save.',
            $this->text($xpath, '//div[@data-title-edit-row="tags"]'),
        );
    }

    public function testAnAppThatDidNotAnswerRendersTheErrorLineAndNoFields(): void
    {
        $xpath = $this->render(null, loadError: 'Sonarr Main did not answer series 5.');

        self::assertSame([], $this->rowKeys($xpath));
        self::assertSame('Sonarr Main did not answer series 5.', $this->text($xpath, '//div[@role="alert" and contains(@class, "inline-status--error")]'));
        self::assertCount(0, $xpath->query('//button[@type="submit"]') ?: []);
        self::assertSame('Close', $this->text($xpath, '//div[@class="modal-footer__actions"]/button[@data-title-edit-dialog-close]'));
        self::assertSame('Show in Sonarr Main', $this->text($xpath, '//p[@class="modal-header__subtitle"]'));
    }

    public function testTheFormPostsOnlyTheChangesAndWaitsForThem(): void
    {
        $xpath = $this->render($this->form('Radarr', 'Radarr', 'movie', [ServarrTitleEditField::Monitored->value => true]));

        $form = $this->element($xpath, '//form[@data-title-edit-form]');
        self::assertSame('/ui/title/10/edit?connection_id=3', $form->getAttribute('hx-post'));
        self::assertSame('none', $form->getAttribute('hx-swap'));
        self::assertTrue($form->hasAttribute('data-commit-when-changed'));
        $named = [];
        foreach ($xpath->query('//form//*[@name]') ?: [] as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $named[] = $node->getAttribute('name');
        }
        self::assertSame(['_csrf', 'changes'], $named, 'A control with a name would post an unchanged field.');
        self::assertTrue($this->element($xpath, '//button[@type="submit"]')->hasAttribute('disabled'));
    }

    public function testReadOnlyLibraryAccessRefusesMoveAndDeleteAndKeepsTheFields(): void
    {
        $xpath = $this->render($this->form('Radarr', 'Radarr', 'movie', [
            ServarrTitleEditField::Monitored->value => true,
            ServarrTitleEditField::Path->value => '/movies/Movie (2020)',
        ]), readOnlyReason: WritePolicy::GLOBAL_READ_ONLY_MESSAGE);

        foreach (['//button[@data-title-edit-move]', '//button[@data-title-edit-delete]'] as $query) {
            $button = $this->element($xpath, $query);
            self::assertTrue($button->hasAttribute('disabled'), $query);
            self::assertSame(NameMark::plain(WritePolicy::GLOBAL_READ_ONLY_MESSAGE), $button->getAttribute('data-tooltip'));
        }
        self::assertFalse($this->control($xpath, 'monitored')->hasAttribute('disabled'));
    }

    public function testMoveAndDeleteAreOfferedWhileLibraryAccessAllowsWrites(): void
    {
        $xpath = $this->render($this->form('Radarr', 'Radarr', 'movie', [ServarrTitleEditField::Path->value => '/movies/Movie (2020)']));

        self::assertFalse($this->element($xpath, '//button[@data-title-edit-move]')->hasAttribute('disabled'));
        self::assertFalse($this->element($xpath, '//button[@data-title-edit-delete]')->hasAttribute('disabled'));
        self::assertSame('Delete Title', $this->text($xpath, '//button[@data-title-edit-delete]'));
    }

    /**
     * The path cannot be edited here, so it takes the read-only look of a field with a lock that
     * the Settings pages give a path set at install, and Move Title, which changes it, is an
     * action of the whole dialog in the footer after Cancel rather than a button under the path.
     */
    public function testThePathIsReadOnlyAndMoveTitleIsInTheFooterAfterCancel(): void
    {
        $xpath = $this->render($this->form('Sonarr', 'Sonarr', 'series', [
            ServarrTitleEditField::Monitored->value => true,
            ServarrTitleEditField::Path->value => '/tv/Show',
        ]));

        $row = '//*[@data-title-edit-row="path"]';
        self::assertSame('/tv/Show', $this->element($xpath, $row . '//div[contains(@class, "control-affix--readonly")]/input[@readonly and not(@name) and contains(@class, "control--mono")]')->getAttribute('value'));
        self::assertCount(1, $xpath->query($row . '//div[contains(@class, "control-affix--readonly")]/span[contains(@class, "control-affix__lock")]/i') ?: []);
        self::assertCount(0, $xpath->query($row . '//button') ?: [], 'The path row holds no button.');
        self::assertSame(
            ['Cancel', 'Move Title', 'Save'],
            $this->texts($xpath, '//div[contains(@class, "modal-footer__actions")]/button'),
        );
        self::assertStringContainsString('btn--ghost', $this->element($xpath, '//div[contains(@class, "modal-footer__actions")]/button[@data-title-edit-move]')->getAttribute('class'));
    }

    /**
     * A form whose fields are built from the adapter's own declarations, in the order given.
     *
     * @param array<string, bool|string|list<string>> $values field key => value
     */
    private function form(string $connectionName, string $product, string $entity, array $values, ?string $episodeOrderLock = null): MediaManagerTitleForm
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $field = ServarrTitleEditField::from($key);
            $fields[] = new MediaManagerTitleField(
                $field->value,
                $field->label(),
                $field->description($product, $entity),
                $field->kind(),
                $value,
                self::fieldOptions($field, $value),
                $field === ServarrTitleEditField::EpisodeOrder ? $episodeOrderLock : null,
                $field === ServarrTitleEditField::Path && $entity === 'series' ? '/media/Series/Show' : null,
            );
        }

        return new MediaManagerTitleForm($connectionName, $fields);
    }

    /**
     * @param bool|string|list<string> $value
     * @return list<MediaManagerTitleFieldOption>
     */
    private static function fieldOptions(ServarrTitleEditField $field, bool|string|array $value): array
    {
        $labels = match ($field) {
            ServarrTitleEditField::QualityProfile => ['1' => 'Any', '2' => 'HD-1080p'],
            ServarrTitleEditField::MetadataLanguage => ['1' => 'English', '8' => 'Japanese'],
            ServarrTitleEditField::EpisodeOrder => ['official' => 'Aired Order', 'dvd' => 'DVD Order'],
            ServarrTitleEditField::Tags => array_intersect_key(['1' => 'anime', '3' => 'hd'], array_flip(is_array($value) ? $value : [])),
            default => $field->fixedOptions(),
        };
        $options = [];
        foreach ($labels as $value => $label) {
            $options[] = new MediaManagerTitleFieldOption((string) $value, $label);
        }

        return $options;
    }

    private function render(?MediaManagerTitleForm $form, string $loadError = '', bool $hasAutoTagRules = false, string $readOnlyReason = ''): DOMXPath
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/title-edit-dialog.php', [
            'mediaTitleId'    => 10,
            'connectionId'    => 3,
            'titleName'       => 'Show',
            'titlePath'       => '/media/Series/Show',
            'connectionName'  => $form === null ? 'Sonarr Main' : $form->connectionName,
            'form'            => $form,
            'loadError'       => $loadError,
            'hasAutoTagRules' => $hasAutoTagRules,
            'readOnlyReason'  => $readOnlyReason,
            'csrfToken'       => 'token',
        ]);
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR));

        return new DOMXPath($document);
    }

    /** @return list<string> */
    private function rowKeys(DOMXPath $xpath): array
    {
        $keys = [];
        foreach ($xpath->query('//div[@data-title-edit-row]') ?: [] as $row) {
            self::assertInstanceOf(DOMElement::class, $row);
            $keys[] = $row->getAttribute('data-title-edit-row');
        }

        return $keys;
    }

    private function control(DOMXPath $xpath, string $key): DOMElement
    {
        return $this->element($xpath, sprintf('//*[@data-title-edit-field="%s"]', $key));
    }

    /**
     * The configuration of a field's list, which the browser builds into Tabularr's own dropdown.
     *
     * @return array<string, mixed>
     */
    private function combo(DOMXPath $xpath, string $key): array
    {
        $config = json_decode($this->element($xpath, sprintf('//div[@data-title-edit-field="%s"][@data-combo]', $key))->getAttribute('data-combo'), true);
        self::assertIsArray($config);
        /** @var array<string, mixed> $config */
        return $config;
    }

    /** @return array<string, string> */
    private function options(DOMXPath $xpath, string $key): array
    {
        return ComboHosts::labels($this->combo($xpath, $key));
    }

    private function selected(DOMXPath $xpath, string $key): string
    {
        $value = $this->combo($xpath, $key)['value'] ?? null;
        self::assertIsString($value);

        return $value;
    }

    private function element(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        $node = $nodes === false ? null : $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node, $query);

        return $node;
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $this->element($xpath, $query)->textContent));
    }

    /** @return list<string> */
    private function texts(DOMXPath $xpath, string $query): array
    {
        $texts = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $texts[] = trim($node->textContent);
        }

        return $texts;
    }
}

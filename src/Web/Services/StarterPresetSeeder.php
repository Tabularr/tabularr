<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppSettingsRepository;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\MediaControlRegistry;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\TrackEditor\TrackPresetTemplates;

/**
 * Saves a few shipped templates as ordinary presets on a new install, once.
 *
 * Only the fresh-database build sets the marker, so an existing install never gets them. The
 * first boot to clear the marker saves the presets. Deleting one leaves it deleted, and Templates
 * adds it again. Each column, filter, and style preset keeps its template's description and a
 * record of what it was saved with, as every copy of a template does, so {@see TemplateCopyFollow}
 * brings it up to a newer form of its template until a person changes it. The style preset is turned on, as the styles the table
 * was last used with. The track templates become Edit Tracks presets, and none of them removes a
 * track.
 */
final readonly class StarterPresetSeeder
{
    /** Template ids per preset type, in the order they are saved. */
    public const array STARTER_TEMPLATES = [
        'column' => ['movie-browser', 'tv-episode-browser', 'media-tracks'],
        'filter' => ['video-files', 'audio-files', 'subtitle-files'],
        'style'  => ['tabularr-default'],
    ];

    /** The track template ids saved as Edit Tracks presets. */
    public const array STARTER_TRACK_TEMPLATES = ['anime-dual-audio', 'english-first', 'flags-from-titles', 'original-language-first'];

    /** The starter style preset a new install's table opens with. */
    public const string ACTIVE_STYLE_TEMPLATE = 'tabularr-default';

    public function __construct(
        private AppSettingsRepository $appSettings,
        private PresetTemplateRepository $templates,
        private UiPresetRepository $presets,
        private TrackPresetTemplates $trackTemplates,
        private TemplateCopyFollow $follow,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Saves the starter presets when the marker asks for them, and does nothing otherwise.
     *
     * @return Result<int> The number of presets saved.
     */
    public function seedIfPending(): Result
    {
        $marker = $this->appSettings->getByKey(SchemaMigrator::STARTER_PRESETS_PENDING_KEY)->log($this->resultHandler, __METHOD__);
        if ($marker->isFailure() || ($marker->getValue()['value'] ?? false) !== true) {
            return Result::successWithInt(0, 'No starter presets are pending.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Several workers boot together on a new install, and only the one that clears the
        // marker saves, so the presets are never saved twice.
        $claim = $this->appSettings->compareAndSetString(SchemaMigrator::STARTER_PRESETS_PENDING_KEY, '1', '0')->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure() || $claim->getValue() !== true) {
            return Result::successWithInt(0, 'Another process saves the starter presets.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $rows = [];
        foreach (self::STARTER_TEMPLATES as $type => $ids) {
            array_push($rows, ...$this->templateRows($type, $ids));
        }

        // Each row goes in through its type's own save, the path a settings bundle import
        // takes, so a starter preset is validated as an imported one is.
        $saved = $this->presets->importUserPresets($rows)->log($this->resultHandler, __METHOD__);
        if ($saved->isSuccess()) {
            $this->noteTemplates($rows);
            foreach ($this->templateRows('style', [self::ACTIVE_STYLE_TEMPLATE]) as $row) {
                $this->turnOnStyle($row['name']);
            }
        }

        // The track presets live in another table, so a failed save of the others keeps none of them back.
        $tracks = $this->saveTrackPresets();

        return $saved->isFailure()
            ? $saved
            : Result::successWithInt($saved->getValue() + $tracks, 'Starter presets saved.')->withCategory(LogCategory::forClass(self::class));
    }

    /** Saves the starter track presets, and returns how many it saved. */
    private function saveTrackPresets(): int
    {
        $count = 0;
        foreach (self::STARTER_TRACK_TEMPLATES as $id) {
            $imported = $this->trackTemplates->import($id)->log($this->resultHandler, __METHOD__);
            $count += $imported->isSuccess() ? 1 : 0;
        }

        return $count;
    }

    /**
     * Notes the template each saved starter preset came from, with what it was saved with.
     *
     * @param list<array{type: string, name: string, template: string}> $rows
     */
    private function noteTemplates(array $rows): void
    {
        $listed = $this->presets->listPresetIdentities()->log($this->resultHandler, __METHOD__);
        foreach ($listed->isSuccess() ? $listed->getValue() : [] as $identity) {
            $row = array_find($rows, static fn(array $row): bool => $row['type'] === $identity['type'] && $row['name'] === $identity['name']);
            if ($row === null) {
                continue;
            }
            $source = $this->follow->sourceOf($row['type'], $row['template'], (string) $identity['id'])->log($this->resultHandler, __METHOD__);
            if ($source->isSuccess()) {
                $this->presets->noteSource($row['type'], (string) $identity['id'], $source->getValue())->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /** Makes a saved style preset the styles the table was last used with. */
    private function turnOnStyle(string $name): void
    {
        $key = Cast::toString(MediaControlRegistry::descriptor('styles')['settingKey'] ?? '');
        $listed = $this->presets->listPresetIdentities()->log($this->resultHandler, __METHOD__);
        foreach ($listed->isSuccess() && $key !== '' ? $listed->getValue() : [] as $identity) {
            if ($identity['type'] === 'style' && $identity['name'] === $name) {
                $this->appSettings->upsertRaw($key, (string) $identity['id'])->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * One type's starter templates as preset rows, in the given order.
     *
     * @param list<string> $ids
     * @return list<array{type: string, name: string, template: string, description: string, config: array<int|string, mixed>}>
     */
    private function templateRows(string $type, array $ids): array
    {
        $listed = $this->templates->listTemplates($type)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return [];
        }
        $byId = [];
        foreach ($listed->getValue() as $template) {
            $byId[$template['id']] = $template;
        }

        $rows = [];
        foreach ($ids as $id) {
            $template = $byId[$id] ?? null;
            if ($template === null) {
                Result::fileNotFoundFailure('The starter template ' . $type . '/' . $id . ' is not shipped.', LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
                continue;
            }
            $rows[] = ['type' => $type, 'name' => $template['name'], 'template' => $id, 'description' => $template['description'], 'config' => $template['config']];
        }

        return $rows;
    }
}

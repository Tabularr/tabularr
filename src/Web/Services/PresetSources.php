<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Http\RequestJson;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\PresetSourceNote;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Http\Request;
use App\Web\Security\PresetSourceSeal;

/**
 * Says where a preset that is saved or exported came from.
 *
 * A saved preset has the source it was stored with, or the app's own when it is one that comes with it. A new
 * one has the source of the preset it is a copy of, of the template it was made from, or of what Online or a
 * file said.
 */
readonly class PresetSources
{
    /** What a save or an export of a draft posts. */
    public const string SOURCE = 'source_json';
    public const string SEAL = 'source_seal';
    /** What the seal of a preset from Online is over, beside the source. */
    public const string FINGERPRINT = 'source_fingerprint';
    /** The config a file was read as, so that an edit before the first save is said to be one. */
    public const string CONFIG = 'source_config';
    public const string TEMPLATE = 'template_id';
    public const string COPY_OF = 'source_of';
    /** That a save takes a newer version of the preset it edits, with the source a review sealed. */
    public const string UPDATE = 'source_update';

    public function __construct(
        private UiPresetRepository $presets,
        private IncludedPresets $included,
        private PresetSourceSeal $seal,
        private ResultHandler $resultHandler,
    ) {}

    /** The source for a save: of the saved preset that is edited, or of the new one the request makes. */
    public function ofSave(string $kind, Request $request, ?string $presetId): ?PresetSourceNote
    {
        if ($presetId === null) {
            return $this->ofNew($kind, $request);
        }
        $saved = $this->ofSaved($kind, $presetId);

        return $request->getStringInput(self::UPDATE) === '1' ? $this->ofUpdate($request, $saved) ?? $saved : $saved;
    }

    /**
     * The source of a newer version, which replaces the saved one only when this server sealed it and it
     * is of the same preset on the website.
     */
    private function ofUpdate(Request $request, ?PresetSourceNote $saved): ?PresetSourceNote
    {
        $source = PresetSource::claimedJson(trim($request->getStringInput(self::SOURCE)));
        $fingerprint = trim($request->getStringInput(self::FINGERPRINT));
        if ($source === null || $saved === null || $source->id === '' || $source->id !== $saved->source->id || !$this->seal->holds($source, $fingerprint, trim($request->getStringInput(self::SEAL)))) {
            return null;
        }

        return new PresetSourceNote($source->saidBy(PresetOrigin::Online), $fingerprint, true);
    }

    /** What a saved preset carries, with its config. */
    public function ofSaved(string $kind, string $presetId): ?PresetSourceNote
    {
        $preset = $this->presets->findPreset($kind, $presetId)->log($this->resultHandler, __METHOD__);
        $found = $preset->isSuccess() ? $preset->getValue() : null;
        $source = $found === null ? null : $this->ofPreset($found);

        return $found === null || $source === null ? null : PresetSourceNote::ofConfig($source, $found->config);
    }

    /** The source a preset was stored with, or the app's own when it is one that comes with the app. */
    public function ofPreset(UiPreset $preset): ?PresetSource
    {
        return $preset->source ?? $this->included->of($preset->type, $preset->config);
    }

    /**
     * The source of a config that is exported, whose preset may not be saved.
     *
     * @param array<array-key, mixed> $config
     */
    public function ofExport(string $kind, Request $request, array $config): ?PresetSource
    {
        $presetId = trim($request->getStringInput('preset_id'));
        $note = $presetId === '' ? $this->ofNew($kind, $request) : $this->ofSaved($kind, $presetId);
        $stored = UiPresetRepository::sanitizedConfig($kind, Cast::toStringKeyedArray($config));

        return $note === null ? $this->included->of($kind, $stored) : $note->of($stored);
    }

    private function ofNew(string $kind, Request $request): ?PresetSourceNote
    {
        $copyOf = trim($request->getStringInput(self::COPY_OF));
        if ($copyOf !== '') {
            return $this->ofSaved($kind, $copyOf);
        }
        $source = PresetSource::claimedJson(trim($request->getStringInput(self::SOURCE)));
        if ($source !== null) {
            $fingerprint = trim($request->getStringInput(self::FINGERPRINT));
            if ($this->seal->holds($source, $fingerprint, trim($request->getStringInput(self::SEAL)))) {
                return new PresetSourceNote($source->saidBy(PresetOrigin::Online), $fingerprint);
            }
            $read = RequestJson::decodeValue($request->getStringInput(self::CONFIG), $jsonError);

            return is_array($read) ? PresetSourceNote::ofConfig($source, $read) : new PresetSourceNote($source);
        }

        return $this->included->ofTemplate($kind, trim($request->getStringInput(self::TEMPLATE)));
    }
}

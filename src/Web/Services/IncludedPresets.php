<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\PresetSourceNote;
use App\Web\Repositories\PresetTemplateRepository;

/**
 * Tells the presets that come with the app from a person's own, by comparing them, so that nothing has to
 * be filled in for a preset that was saved before sources were kept.
 *
 * The templates are files of the install, which do not change while a process lives, so each kind is read once.
 */
final class IncludedPresets
{
    /** @var array<string, array<string, array<array-key, mixed>>> Each kind's templates as a save stores them, by template. */
    private array $configs = [];

    /** @var array<string, array<string, string>> The template of each fingerprint, by kind. */
    private array $templates = [];

    public function __construct(
        private readonly PresetTemplateRepository $repository,
        private readonly PresetFileReader $reader,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The website's id of a template, which its build makes of the kind and the file's name. */
    public static function id(string $kind, string $template): string
    {
        return substr(hash('sha256', $kind . '/' . $template), 0, 8);
    }

    /** The source of a preset made of a template, or null for a text that names none. */
    public function ofTemplate(string $kind, string $template): ?PresetSourceNote
    {
        $config = $this->configs($kind)[$template] ?? null;

        return $config === null ? null : PresetSourceNote::ofConfig(PresetSource::included(self::id($kind, $template)), $config);
    }

    /**
     * The source of a config that is a template's as it ships, or null.
     *
     * @param array<array-key, mixed> $config
     */
    public function of(string $kind, array $config): ?PresetSource
    {
        $this->configs($kind);
        $template = $this->templates[$kind][PresetSource::fingerprint($config)] ?? null;

        return $template === null ? null : PresetSource::included(self::id($kind, $template));
    }

    /** @return array<string, array<array-key, mixed>> */
    private function configs(string $kind): array
    {
        if (isset($this->configs[$kind])) {
            return $this->configs[$kind];
        }
        $listed = $this->repository->listTemplates($kind)->log($this->resultHandler, __METHOD__);
        $configs = [];
        foreach ($listed->isFailure() ? [] : $listed->getValue() as $template) {
            // As Import reads a file of it, which is what a save of it stores.
            $read = $this->reader->read(Json::encodeValue(PresetFile::of($kind, $template['name'], $template['config'])) ?? '', $kind);
            if ($read->isSuccess()) {
                $configs[$template['id']] = $read->getValue()->config;
                $this->templates[$kind][PresetSource::fingerprint($read->getValue()->config)] ??= $template['id'];
            }
        }

        return $this->configs[$kind] = $configs;
    }
}

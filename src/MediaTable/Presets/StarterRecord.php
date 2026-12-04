<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/**
 * What a starter preset was saved with on a new install, kept in its stored source, so that the preset
 * follows its template while nobody changes it.
 *
 * A newer Tabularr can ship a different template. When the template's config no longer has the
 * fingerprint saved here and the preset still has the config and the description it was saved with,
 * {@see \App\Web\Services\StarterPresetFollow} gives the preset the template's new config and
 * description. A preset whose config or description a person changed is their own and stays as it is.
 *
 * Only this install writes the record. A file, a settings bundle, and a form never carry it, because
 * {@see PresetSource::claimed()} does not read it and a copy of a preset leaves it out.
 */
final readonly class StarterRecord
{
    /** The key of the record in a stored source. */
    public const string KEY = 'starter';

    /**
     * @param string $template The template's ID, which is its file's name, such as `movie-browser`.
     * @param string $templateFingerprint {@see PresetSource::fingerprint()} of the template's config when it was saved.
     * @param string $savedFingerprint {@see self::fingerprintOf()} of the preset as it was saved.
     */
    public function __construct(
        public string $template,
        public string $templateFingerprint,
        public string $savedFingerprint,
    ) {}

    /** The record a stored source holds, or null when it holds none or one that cannot be read. */
    public static function fromStored(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }
        $template = $data['template'] ?? null;
        $templateFingerprint = $data['template_fingerprint'] ?? null;
        $savedFingerprint = $data['saved_fingerprint'] ?? null;
        if (!is_string($template) || preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D', $template) !== 1
            || !is_string($templateFingerprint) || !self::isFingerprint($templateFingerprint)
            || !is_string($savedFingerprint) || !self::isFingerprint($savedFingerprint)) {
            return null;
        }

        return new self($template, $templateFingerprint, $savedFingerprint);
    }

    /**
     * What tells a saved preset apart from another: its config and its description. Its name does not,
     * because a renamed preset still holds what it was saved with.
     *
     * @param array<array-key, mixed> $config
     */
    public static function fingerprintOf(array $config, string $description): string
    {
        return PresetSource::fingerprint(['config' => $config, 'description' => $description]);
    }

    /** @return array{template: string, template_fingerprint: string, saved_fingerprint: string} */
    public function toArray(): array
    {
        return ['template' => $this->template, 'template_fingerprint' => $this->templateFingerprint, 'saved_fingerprint' => $this->savedFingerprint];
    }

    private static function isFingerprint(string $text): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $text) === 1;
    }
}

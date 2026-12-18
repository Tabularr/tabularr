<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Json;

/**
 * What a copy of a shipped template was saved with, kept in its stored source, so that the copy follows
 * its template while nobody changes it.
 *
 * Every copy of a column, filter, or style template keeps one: a starter preset a new install saves, a
 * copy a person adds from Templates, and a copy an update recognized as one an earlier version saved. So
 * does a copy of a track template, an Edit Tracks preset, and of a starter Auto Tagging rule, whose
 * record {@see \App\Web\Services\TrackEditor\TrackTemplateCopyFollow} and
 * {@see \App\Web\Services\StarterRuleCopyFollow} read. A
 * newer Tabularr can ship a different template. When the template no longer has the fingerprint saved
 * here and the copy still has the config, the description, and the name it was saved with,
 * {@see \App\Web\Services\TemplateCopyFollow} gives the copy the template's present form. A copy a person
 * changed in any way, its name included, is their own and stays as it is.
 *
 * Only this install writes the record. A file, a settings bundle, and a form never carry it, because
 * {@see PresetSource::claimed()} does not read it and a copy of a preset leaves it out.
 */
final readonly class TemplateRecord
{
    /** The key of the record in a stored source. */
    public const string KEY = 'template';

    /**
     * @param string $template The template's ID, which is its file's name, such as `movie-browser`.
     * @param string $templateFingerprint {@see self::fingerprintOf()} of the template's config, description, and name when the copy was saved.
     * @param string $savedFingerprint {@see self::fingerprintOf()} of the copy as it was saved.
     * @param string $templateName The template's name when the copy was saved, which the copy takes up a new name of while it still has it.
     * @param string $language The code of the language a track template was written for when it was saved, such as `fr`, and empty for English and every other kind of template.
     */
    public function __construct(
        public string $template,
        public string $templateFingerprint,
        public string $savedFingerprint,
        public string $templateName,
        public string $language = '',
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
        $templateName = $data['template_name'] ?? null;
        $language = $data['language'] ?? '';
        if (!is_string($language) || preg_match('/^([a-z]{2,3}(-[A-Za-z0-9]{2,8})*)?$/D', $language) !== 1) {
            return null;
        }
        if (!is_string($template) || preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D', $template) !== 1
            || !is_string($templateFingerprint) || !self::isFingerprint($templateFingerprint)
            || !is_string($savedFingerprint) || !self::isFingerprint($savedFingerprint)
            || !is_string($templateName) || mb_strlen($templateName, 'UTF-8') > PresetLimits::NAME_LENGTH) {
            return null;
        }

        return new self($template, $templateFingerprint, $savedFingerprint, $templateName, $language);
    }

    /**
     * What tells one form of a saved preset or a template from another: its config, its description, and
     * its name, because a person who renames a copy makes it their own.
     *
     * @param array<array-key, mixed> $config
     */
    public static function fingerprintOf(array $config, string $description, string $name): string
    {
        return PresetSource::fingerprint(['config' => $config, 'description' => $description, 'name' => $name]);
    }

    /** @return array{template: string, template_fingerprint: string, saved_fingerprint: string, template_name: string, language?: string} */
    public function toArray(): array
    {
        return [
            'template'             => $this->template,
            'template_fingerprint' => $this->templateFingerprint,
            'saved_fingerprint'    => $this->savedFingerprint,
            'template_name'        => $this->templateName,
        ] + ($this->language === '' ? [] : ['language' => $this->language]);
    }

    /** The record as the text a task preset or a rule stores, in its `template_json` column. */
    public function json(): string
    {
        return Json::encodeValue($this->toArray()) ?? '';
    }

    /** The record a task preset or a rule stores in its `template_json` column, or null for none. */
    public static function fromJson(string $json): ?self
    {
        return $json === '' ? null : self::fromStored(Json::decodeValue($json, $problem));
    }

    private static function isFingerprint(string $text): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $text) === 1;
    }
}

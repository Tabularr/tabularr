<?php

declare(strict_types=1);

namespace PresetSite\Backup;

use PresetSite\Community\PublicPresets;
use PresetSite\Host\HostConfig;
use PresetSite\Submissions\Submission;

/**
 * The week's export: every public preset a person made, as the file they sent, with a list that names its
 * author and its license. It holds nothing that its public page does not show.
 */
final readonly class WeeklyExport
{
    /** The folder of the exports, beside the config. */
    public const string FOLDER = HostConfig::FOLDER . '/export';

    /** How many weeks are kept. */
    public const int WEEKS = 4;

    /** An export's folder name. */
    public const string NAME = '~^presets-\d{4}-\d{2}-\d{2}$~D';

    /** The list of an export. */
    public const string LIST = 'presets.json';

    private const string FULL = 'A file could not be written. The disk may be full.';

    public function __construct(
        private string $root,
        private PublicPresets $community,
        private string $url,
        private int $now,
    ) {}

    /** Writes the week's export and deletes those that are kept no longer. */
    public function write(): Outcome
    {
        $folder = $this->root . '/' . self::FOLDER;
        $name   = 'presets-' . gmdate('Y-m-d', $this->now);
        $part   = $folder . '/' . $name . '.part';
        Folders::removeParts($folder);
        if (!Folders::make($part)) {
            return Outcome::bad(self::FULL);
        }
        $list      = [];
        $isWritten = true;
        foreach ($this->community->all() as $preset) {
            $path      = $preset->kind->value . '/' . $preset->id . '-' . substr($preset->file(), strlen($preset->kind->value . '-preset-'));
            $isWritten = $isWritten && Folders::put($part . '/' . $path, $preset->json);
            $list[]    = $this->entry($preset, $path);
        }
        $isWritten = $isWritten
            && Folders::put($part . '/' . self::LIST, json_encode(['exported_at' => gmdate('Y-m-d H:i:s', $this->now), 'times' => 'UTC', 'presets' => $list], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n")
            && Folders::put($part . '/README.md', self::readme($this->url));
        if (!$isWritten) {
            Folders::remove($part);

            return Outcome::bad(self::FULL);
        }
        Folders::remove($folder . '/' . $name);
        if (!rename($part, $folder . '/' . $name)) {
            return Outcome::bad(self::FULL);
        }
        foreach (array_slice(self::names($folder), 0, -self::WEEKS) as $old) {
            Folders::remove($folder . '/' . $old);
        }

        return Outcome::good(count($list) . (count($list) === 1 ? ' preset' : ' presets'));
    }

    /**
     * The exports of a folder, the oldest first.
     *
     * @return list<string>
     */
    public static function names(string $folder): array
    {
        return Folders::names($folder, self::NAME);
    }

    /**
     * @return array<string, string|int>
     */
    private function entry(Submission $preset, string $path): array
    {
        return [
            'id'          => $preset->id,
            'kind'        => $preset->kind->value,
            'name'        => $preset->name,
            'category'    => $preset->category,
            'description' => $preset->description,
            'author'      => $preset->login === '' ? 'a former user' : $preset->login,
            'license'     => $preset->license->value,
            'version'     => $preset->number,
            'approved_at' => $preset->decidedAt,
            'made_with'   => $preset->madeWith,
            'page'        => $this->url . $preset->publicUrl(),
            'file'        => $path,
            'bytes'       => strlen($preset->json),
            'sha256'      => hash('sha256', $preset->json),
        ];
    }

    /** What an export says of itself. */
    public static function readme(string $url): string
    {
        return "# Presets for Tabularr that people made\n\n"
            . "Every one is public on {$url}. `" . self::LIST . "` names each file with its author, its license, and its page.\n"
            . "A license names the terms its author chose: CC0-1.0, or CC-BY-4.0, which asks for the author's name.\n";
    }
}

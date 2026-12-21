<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;
use App\MediaTable\Presets\PresetSource;

/**
 * Marks a source, and the config it is the source of, as what the website told this install, between a
 * preview and its save.
 *
 * The browser carries the source, the config's fingerprint, and the seal of both. A source without this
 * install's seal is what a file says, so nothing a file or a form holds can make itself look checked. An
 * install that can hold no key seals nothing.
 */
final readonly class PresetSourceSeal
{
    public const string KEY_FILE = AppDataRoot::PRESET_SOURCE_KEY;

    private RuntimeKeyFile $keyFile;

    public function __construct(string $keyPath)
    {
        $this->keyFile = new RuntimeKeyFile($keyPath);
    }

    /**
     * The seal of a source, or '' when no key can be had.
     *
     * @param string $fingerprint {@see PresetSource::fingerprint()} of the config it is the source of.
     */
    public function seal(PresetSource $source, string $fingerprint): string
    {
        $key = $this->keyFile->key(true);

        return $key === null ? '' : self::sign($source, $fingerprint, $key);
    }

    /** Whether this install sealed a source of a config. */
    public function holds(PresetSource $source, string $fingerprint, #[\SensitiveParameter] string $seal): bool
    {
        $key = $seal === '' ? null : $this->keyFile->key(false);

        return $key !== null && hash_equals(self::sign($source, $fingerprint, $key), $seal);
    }

    /** The signature, under a label of its own so no other signature under the key matches. */
    private static function sign(PresetSource $source, string $fingerprint, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'preset-source|' . implode("\n", [$source->id, $source->author, $source->license, (string) $source->number, $source->isChanged ? 'changed' : '', $fingerprint, $source->description, $source->categoryName, $source->words]), $key);
    }
}

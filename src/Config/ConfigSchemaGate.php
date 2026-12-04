<?php

declare(strict_types=1);

namespace App\Config;

use App\Core\Logging\BootError;
use App\Core\Utils\Json;

/**
 * Refuses a config document written for a newer schema.
 *
 * The file reader has no container dependency because web and CLI entry points call it
 * before the container exists.
 */
final class ConfigSchemaGate
{
    public function __construct(private readonly ?string $configPath = null) {}

    /** Returns the refusal shown to the user, or null when this build can read the file. */
    public function refusal(): ?string
    {
        $path = $this->configPath ?? AppDataRoot::configJsonPath();
        $source = @file_get_contents($path);
        if (!is_string($source)) {
            return null;
        }

        $document = Json::decodeValue(Json::withoutBom($source), $jsonError);
        if ($jsonError !== null || !is_array($document)) {
            BootError::log('Stored JSON could not be decoded in ' . __METHOD__ . ': ' . ($jsonError ?? 'Expected an array or object.'), 'json');
        }
        if (!is_array($document)) {
            return null;
        }

        return self::refusalForDocument($document);
    }

    /**
     * Returns the refusal for an already decoded document.
     *
     * @param array<array-key, mixed> $document
     */
    public static function refusalForDocument(array $document): ?string
    {
        $rawVersion = $document['schema_version'] ?? null;
        $version = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) && ctype_digit($rawVersion) ? (int) $rawVersion : null);
        if ($version === null || $version <= ConfigSchema::VERSION) {
            return null;
        }

        return sprintf(
            'This config.json uses schema v%d, but Tabularr supports up to v%d. '
            . 'Install the Tabularr version that wrote it or a newer one, or put back a copy of config.json from before that version. '
            . 'The file was not changed.',
            $version,
            ConfigSchema::VERSION,
        );
    }
}

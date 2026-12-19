<?php

declare(strict_types=1);

namespace App\Config\Loading;

use App\Core\Files\TempPlacement;
use App\Core\Logging\BootError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NulByteSweep;
use App\Core\Utils\PathNormalizer;

/**
 * Reads a config.json file into a decoded associative document.
 *
 * This is the single implementation of the step that opens config.json. It bootstraps from
 * a template when the file is missing and a template is supplied, strips a UTF-8 BOM, which
 * some editors add and which breaks `json_decode`, and decodes the JSON. The boot path
 * through {@see \App\Config\Config} and the save path through
 * {@see \App\Library\Services\LibrariesAndConnectionsSave} both go through here, so they cannot
 * drift on a detail such as BOM handling.
 *
 * It is stateless and dependency-free, returning errors as a {@see Result} rather than
 * throwing, so it can be constructed directly wherever it is needed.
 */
final class ConfigDocumentLoader
{
    /** config.json holds credentials, so only its owning account may read and write it. */
    private const int PRIVATE_FILE_MODE = 0600;

    /** The data root holds config.json, the databases and the logs. */
    private const int PRIVATE_DIR_MODE = 0700;

    /**
     * Directory keys a freshly created config must never carry over.
     *
     * The seed is often the config.json of an older install, per
     * {@see \App\Config\AppDataRoot::seedTemplatePath()}, whose paths point at wherever
     * that install kept its data. Copying those verbatim creates a data root the app then
     * ignores, which is the one thing a defaulted layout must not do. Blanking them makes
     * every directory resolve under the root, which is what a user gets by installing and
     * starting the app.
     *
     * `trash_dir` is deliberately preserved, because trash belongs on the media filesystem
     * rather than in the data root.
     */
    private const array UNPINNED_DIR_KEYS = [
        'log_dir',
        'db_dir',
        'db_backup_dir',
        'temp_dir',
        'transcode_dir',
    ];

    /**
     * Load and decode a config.json document.
     *
     * @param string $configJsonPath the path to the config file
     * @param string|null $templatePath when it is provided and the config file does not
     *                                     exist, the template is copied to create it. When
     *                                     it is null a missing file is an error, which is
     *                                     what the save path wants.
     * @return Result<array<string, mixed>>
     */
    public function load(string $configJsonPath, ?string $templatePath = null): Result
    {
        if (!file_exists($configJsonPath)) {
            $bootstrapResult = $this->bootstrapFromTemplate($configJsonPath, $templatePath);
            if ($bootstrapResult->isFailure()) {
                return $bootstrapResult;
            }
        }

        $raw = file_get_contents($configJsonPath);
        // Another bootstrap can reserve an empty file before it writes the template.
        // Wait for that document for up to 2 seconds, checking every 25 ms.
        $deadline = (hrtime(true) / 1_000_000_000) + 2.0;
        while ($raw === '' && (hrtime(true) / 1_000_000_000) < $deadline) {
            usleep(25_000);
            $raw = file_get_contents($configJsonPath);
        }
        if (!is_string($raw)) {
            return Result::fileSystemFailure('Failed to read config file: ' . LogText::path($configJsonPath))->withCategory(LogCategory::forClass(self::class));
        }
        if ($raw === '') {
            return Result::fileSystemFailure('Config file is empty after waiting 2 seconds: ' . LogText::path($configJsonPath))->withCategory(LogCategory::forClass(self::class));
        }

        $document = Json::decodeValue(Json::withoutBom($raw), $jsonError);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure(self::unreadable($configJsonPath, $jsonError))->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_array($document)) {
            return Result::invalidJsonFailure(self::unreadable($configJsonPath, 'it holds no JSON object'))->withCategory(LogCategory::forClass(self::class));
        }
        // A setting with a NUL byte refuses the whole file, where a request or an import leaves
        // such a text out, because a setting left out takes its default, and a default database
        // folder would open another database. The file is edited by hand or restored, so a person
        // corrects it once, as for a file that is not JSON.
        $sweep = NulByteSweep::of($document, 'A setting in ' . PathNormalizer::forDisplay($configJsonPath));
        if (!$sweep->isClean()) {
            return Result::invalidJsonFailure(
                self::unreadable($configJsonPath, 'the setting `' . ($sweep->places[0] ?? '') . '` holds a NUL byte, which no setting can hold'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, mixed> $document */
        return Result::successWithArray($document, '', LogLevel::Debug);
    }

    /** What a person reads about a settings file that cannot be used, in a log or on a terminal. */
    private static function unreadable(string $configJsonPath, string $reason): string
    {
        return 'Tabularr cannot read its settings file, ' . PathNormalizer::forDisplay($configJsonPath) . ': ' . $reason
            . '. Correct the file, or put a backup of it back, and start Tabularr again.';
    }

    /** @return Result<null> */
    private function bootstrapFromTemplate(string $configJsonPath, ?string $templatePath): Result
    {
        if ($templatePath === null) {
            return Result::fileNotFoundFailure('Config file not found: ' . LogText::path($configJsonPath))->withCategory(LogCategory::forClass(self::class));
        }
        if (!file_exists($templatePath)) {
            return Result::fileNotFoundFailure('Template config file not found at: ' . LogText::path($templatePath))->withCategory(LogCategory::forClass(self::class));
        }

        $templateContent = file_get_contents($templatePath);
        if (!is_string($templateContent)) {
            return Result::fileSystemFailure('Failed to read template config file: ' . LogText::path($templatePath))->withCategory(LogCategory::forClass(self::class));
        }

        $templateContent = self::withoutPinnedDirectories($templateContent);

        // The config's parent directory, which is the data root itself, may not exist yet
        // on first boot, because this bootstrap runs before DirectoryValidator. It is
        // created owner-only, since the root goes on to hold the databases and the logs.
        $configDir = dirname($configJsonPath);
        if (!is_dir($configDir) && !@mkdir($configDir, self::PRIVATE_DIR_MODE, true) && !is_dir($configDir)) {
            return Result::fileSystemFailure('Failed to create config folder: ' . LogText::path($configDir))->withCategory(LogCategory::forClass(self::class));
        }

        $reserved = self::reservePrivateFile($configJsonPath);
        if ($reserved->isFailure()) {
            return $reserved;
        }
        if (!$reserved->getValue()) {
            return Result::success('Config file already created by another process.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (file_put_contents($configJsonPath, $templateContent) === false) {
            return Result::fileSystemFailure('Failed to create config file at: ' . LogText::path($configJsonPath))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Config file created from template.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Create config.json empty and owner-only before any content reaches it.
     *
     * config.json carries API keys, the Mercure publisher and subscriber secrets and the
     * auth policy, so it must never exist on disk in a readable mode, not even for the
     * instant between `file_put_contents()` creating it at the umask default and a
     * follow-up chmod. Creating it empty first means the only window is on a zero-byte
     * file.
     *
     * Losing the race to another process that bootstrapped it first is a success with false.
     * Only a successful reservation with true permits the caller to write the template.
     * The caller reads the file either way, and the winner applied the same mode.
     *
     * @return Result<bool>
     */
    private static function reservePrivateFile(string $configJsonPath): Result
    {
        $handle = @fopen($configJsonPath, 'x');
        if ($handle === false) {
            return is_file($configJsonPath)
                ? Result::successWithBool(false, 'Config file already created by another process.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
                : Result::fileSystemFailure('Failed to create config file at: ' . LogText::path($configJsonPath))->withCategory(LogCategory::forClass(self::class));
        }
        fclose($handle);

        // This is best-effort by design. It is a no-op on Windows, and on POSIX a
        // filesystem that cannot represent the mode must not fail a boot that otherwise
        // succeeded. The permission audit lives with the deployment rather than here.
        @chmod($configJsonPath, self::PRIVATE_FILE_MODE);

        return Result::successWithBool(true, 'Config file reserved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Strip `data_dir` and blank the pinned per-directory keys in a seed document.
     *
     * It returns the input untouched when it is not decodable JSON, because bootstrapping a
     * literal copy is better than failing the boot on a malformed seed.
     */
    private static function withoutPinnedDirectories(string $seedContent): string
    {
        $document = Json::decodeValue(Json::withoutBom($seedContent), $jsonError);
        if ($jsonError !== null) {
            BootError::log('The config seed is invalid JSON: ' . $jsonError, 'json');
        }
        if (!is_array($document) || !isset($document['global_config']) || !is_array($document['global_config'])) {
            return $seedContent;
        }

        unset($document['global_config']['data_dir']);
        foreach (self::UNPINNED_DIR_KEYS as $key) {
            if (array_key_exists($key, $document['global_config'])) {
                $document['global_config'][$key] = '';
            }
        }

        // The placement goes with the directory it points at. `temp_dir` is blanked above,
        // and a seed carrying `temp_placement: custom` would leave the fresh install naming
        // a directory that is now empty, which the boot validator correctly refuses.
        // Resetting the pair together keeps a defaulted layout defaulted in both halves.
        if (array_key_exists('temp_placement', $document['global_config'])) {
            $document['global_config']['temp_placement'] = TempPlacement::Beside->value;
        }

        $encoded = Json::encodeValue(
            $document,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded === null ? $seedContent : $encoded . "\n";
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * Discovers the JSON preset templates shipped with the app.
 * @phpstan-type Template array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>}
 */
final readonly class PresetTemplateRepository
{
    /** @var list<string> */
    private const array ALLOWED_TYPES = ['column', 'filter', 'style', 'tracks'];

    public function __construct(
        private Config $config,
        private LoggerInterface $logger,
    ) {}

    /**
     * List all templates for the given preset type.
     *
     * @param string $type One of "column", "filter", "style", "tracks".
     * @return Result<list<Template>>
     */
    public function listTemplates(string $type): Result
    {
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return Result::invalidArgumentFailure(
                sprintf(
                    'Invalid template type "%s". Expected one of: %s.',
                    $type,
                    implode(', ', self::ALLOWED_TYPES),
                ),
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $dir = $this->getTemplatesDir($type);

        if (!is_dir($dir)) {
            // There is no templates directory yet, which is empty rather than an error.
            return Result::successWithArray([], 'No templates folder for type "' . $type . '".', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $files = glob($dir . '/*.json');
        if ($files === false) {
            return Result::runtimeFailure(
                sprintf('glob() failed for folder "%s".', LogText::path($dir)),
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var list<Template> $templates */
        $templates = [];

        foreach ($files as $filePath) {
            $template = $this->loadTemplateFile($filePath);
            if ($template === null) {
                // A malformed file is skipped, so one bad file does not break the whole
                // listing. loadTemplateFile() logged the error.
                continue;
            }
            $templates[] = $template;
        }

        // Sort by name for a stable UI order.
        usort(
            $templates,
            static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']),
        );

        return Result::successWithArray(
            $templates,
            sprintf(
                'Found %s for type "%s".',
                CountFormatter::withNoun(count($templates), 'template', 'templates'),
                $type,
            ),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One template of a type by its ID, which is its file's name, or an empty array when this version
     * ships none of that ID. It reads that file alone, so a check of a few templates reads no others.
     *
     * @return Result<Template|array{}>
     */
    public function findTemplate(string $type, string $id): Result
    {
        if (!in_array($type, self::ALLOWED_TYPES, true) || preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D', $id) !== 1) {
            return Result::invalidArgumentFailure('There is no ' . $type . ' template ' . $id . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $path = $this->getTemplatesDir($type) . '/' . $id . '.json';

        return Result::successWithArray(
            (is_file($path) ? $this->loadTemplateFile($path) : null) ?? [],
            'Read the ' . $type . ' template ' . $id . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Load and validate a single template file.
     *
     * @return Template|null
     */
    private function loadTemplateFile(string $filePath): ?array
    {
        $id = pathinfo($filePath, PATHINFO_FILENAME);

        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            $this->logger->debug('Skipping unreadable template file: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return null;
        }

        $decoded = Json::decodeValue($raw, $jsonError);
        if (!is_array($decoded)) {
            $this->logger->debug('Skipping file with invalid JSON: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return null;
        }

        /** @var array{version?: mixed, preset_type?: mixed, name?: mixed, category?: mixed, description?: mixed, keywords?: mixed, config?: mixed} $decoded */

        $presetType = Cast::toString($decoded['preset_type'] ?? '');
        $name = Cast::toString($decoded['name'] ?? '');
        $rawCategory = $decoded['category'] ?? null;
        $rawDescription = $decoded['description'] ?? null;
        $rawKeywords = $decoded['keywords'] ?? null;
        if (!is_string($rawCategory) || trim($rawCategory) === ''
            || !is_string($rawDescription) || trim($rawDescription) === ''
            || !is_array($rawKeywords) || !array_is_list($rawKeywords)) {
            $this->logger->debug('Skipping template with invalid category, description or keywords: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return null;
        }
        $category = trim($rawCategory);
        $description = trim($rawDescription);
        $keywords = [];
        foreach ($rawKeywords as $keyword) {
            if (!is_string($keyword) || trim($keyword) === '') {
                $this->logger->debug('Skipping template with invalid keyword: ' . LogText::path($filePath), LogCategory::forClass(self::class));
                return null;
            }
            $keywords[] = trim($keyword);
        }
        $config = isset($decoded['config']) && is_array($decoded['config'])
            ? $decoded['config']
            : [];

        if ($presetType === '' || $name === '') {
            $this->logger->debug(sprintf(
                'Skipping file "%s". Missing preset_type or name.',
                LogText::path($filePath),
            ), LogCategory::forClass(self::class));
            return null;
        }

        return [
            'id'          => $id,
            'name'        => $name,
            'category'    => $category,
            'description' => $description,
            'keywords'    => $keywords,
            'preset_type' => $presetType,
            'config'      => $config,
        ];
    }

    /**
     * Resolve the filesystem path to the templates directory for a type.
     */
    private function getTemplatesDir(string $type): string
    {
        return $this->config->getAppDir() . '/web/assets/templates/' . $type;
    }
}

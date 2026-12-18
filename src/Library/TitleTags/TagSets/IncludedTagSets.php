<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Presets\PresetMaker;

/**
 * The tag sets that come with the app, one JSON file each under `web/assets/templates/tag_set`,
 * named by its id. A file holds a set's file with the template's `category`, `description`, and
 * `keywords` beside it, as the other preset templates do, and may give each rule an `id` of its own,
 * which a saved copy of a starter rule names so that it follows the starter through a rename. The
 * rest passes {@see TagSetFileReader} as a stranger's set would, because the rule IDs are taken off
 * first, as they are from the file Export and the preset website give, so every version reads that
 * file. A file that does not pass is left out and logged.
 *
 * @phpstan-type IncludedTagSet array{id: string, name: string, category: string, description: string, keywords: list<string>, set: TagSet, rule_ids: list<string>}
 */
final readonly class IncludedTagSets
{
    /** The folder under the app's own. */
    public const string FOLDER = 'web/assets/templates/' . TagSetFile::KIND;

    /** The template keys a set's file does not have. */
    private const array TEMPLATE_KEYS = ['category', 'description', 'keywords'];

    /** The key of a rule's own ID, which a rule of a set's file does not have. */
    private const string RULE_ID = 'id';

    public function __construct(
        private Config $config,
        private LoggerInterface $logger,
        private TagSetFileReader $reader = new TagSetFileReader(),
    ) {}

    /**
     * Every included set that reads, by name.
     *
     * @return Result<list<IncludedTagSet>>
     */
    public function list(): Result
    {
        $files = glob($this->config->getAppDir() . '/' . self::FOLDER . '/*.json');
        if ($files === false) {
            return Result::runtimeFailure('The included tag sets could not be listed.')->withCategory(LogCategory::forClass(self::class));
        }
        $sets = [];
        foreach ($files as $file) {
            $set = $this->read($file);
            if ($set !== null) {
                $sets[] = $set;
            }
        }
        usort($sets, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return Result::successWithArray($sets, 'Read ' . count($sets) . ' included tag sets.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One included set by its id, or null when no file holds it.
     *
     * @return Result<IncludedTagSet|null>
     */
    public function find(string $id): Result
    {
        $sets = $this->list();
        if ($sets->isFailure()) {
            return $sets;
        }

        $set = array_find($sets->getValue(), static fn(array $set): bool => $set['id'] === $id);

        return $set === null
            ? Result::success('No included tag set has that ID.', LogLevel::Debug)
            : Result::successWithArray($set, 'Included tag set found.', LogLevel::Debug);
    }

    /**
     * The file a template's set is, as Export writes it, made with this version.
     *
     * @param array<array-key, mixed> $template
     * @return array<array-key, mixed>
     */
    public static function fileOf(array $template, ?string $madeWith = null): array
    {
        $file = array_diff_key($template, array_flip(self::TEMPLATE_KEYS));
        $config = $file['config'] ?? null;
        if (is_array($config) && is_array($config['rules'] ?? null)) {
            $config['rules'] = array_map(static fn(mixed $rule): mixed => is_array($rule) ? array_diff_key($rule, [self::RULE_ID => true]) : $rule, $config['rules']);
            $file['config'] = $config;
        }

        // The keys stand in the order Export writes them.
        return ['version' => $file['version'] ?? null, PresetMaker::KEY => $madeWith ?? PresetMaker::ofThisApp()] + $file;
    }

    /**
     * The ID each rule of a template's set has, in the order of its rules, and an empty one for a rule
     * the file gives none.
     *
     * @param array<array-key, mixed> $template
     * @return list<string>
     */
    private static function ruleIds(array $template): array
    {
        $config = $template['config'] ?? null;
        $rules = is_array($config) && is_array($config['rules'] ?? null) ? $config['rules'] : [];

        return array_values(array_map(static fn(mixed $rule): string => is_array($rule) && is_string($rule[self::RULE_ID] ?? null) ? $rule[self::RULE_ID] : '', $rules));
    }

    /** @return IncludedTagSet|null */
    private function read(string $path): ?array
    {
        $raw = @file_get_contents($path);
        $template = $raw === false ? null : Json::decodeValue($raw, $jsonError);
        if (!is_array($template)) {
            $this->logger->debug(sprintf('Skipping the included tag set %s, because it is not JSON.', LogText::path($path)), LogCategory::forClass(self::class));

            return null;
        }
        $read = $this->reader->read(Json::encodeValue(self::fileOf($template)) ?? '');
        if ($read->isFailure()) {
            $this->logger->debug(sprintf('Skipping the included tag set %s. %s', LogText::path($path), ReaderMessage::of($read)), LogCategory::forClass(self::class));

            return null;
        }

        return [
            'id'          => pathinfo($path, PATHINFO_FILENAME),
            'name'        => $read->getValue()->name,
            'category'    => trim(Cast::toString($template['category'] ?? '')),
            'description' => trim(Cast::toString($template['description'] ?? '')),
            'keywords'    => Cast::toStringList($template['keywords'] ?? []),
            'set'         => $read->getValue(),
            'rule_ids'    => self::ruleIds($template),
        ];
    }
}

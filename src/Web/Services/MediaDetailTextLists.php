<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;
use App\MediaServer\MediaServerService;

/** Decodes the stored source lists the detail panel displays. */
final class MediaDetailTextLists
{
    /**
     * Decodes source lists before the detail panel renders them.
     * @param array<string, mixed> $detail
     * @return Result<array<string, array<string, list<string>>>>
     */
    public static function fromDetail(array $detail): Result
    {
        $lists = [];
        $problems = [];
        $manager = is_array($detail['media_manager_details'] ?? null) ? $detail['media_manager_details'] : [];
        $genres = self::storedTextList($manager['genres'] ?? '', 'mediamanager_titles', 'genres_json', Cast::toString($manager['id'] ?? ''), $problem);
        if ($problem !== null) {
            $problems[] = $problem;
        }
        $names = self::titleNames($manager['names'] ?? '');
        $lists['media_manager'] = [
            'genres'            => $genres,
            'alternate_titles'  => $names['alternate'],
            'translated_titles' => $names['translation'],
        ];
        foreach (MediaServerService::cases() as $service) {
            $key = $service->value;
            $server = is_array($detail[$key . '_details'] ?? null) ? $detail[$key . '_details'] : [];
            $identity = 'connection_id=' . Cast::toString($server['connection_id'] ?? '') . ':remote_id=' . Cast::toString($server['remote_id'] ?? '');
            foreach (['genres', 'labels', 'collections'] as $field) {
                $lists[$key][$field] = self::storedTextList($server[$field] ?? '', 'mediaserver_titles', $field . '_json', $identity, $problem);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }
        return Result::successWithArray($lists, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The alternate names and the translations, each translation led by its language.
     *
     * The list is built by the detail query's own `json_group_array()`, so it is well formed
     * whenever it is present.
     *
     * @return array{alternate: list<string>, translation: list<string>}
     */
    private static function titleNames(mixed $value): array
    {
        $names = ['alternate' => [], 'translation' => []];
        $decoded = is_string($value) && $value !== '' ? Json::decodeValue($value, $jsonError) : null;
        foreach (is_array($decoded) ? $decoded : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $kind = Cast::toString($row['kind'] ?? '');
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($name === '' || !isset($names[$kind])) {
                continue;
            }
            $language = trim(Cast::toString($row['language'] ?? ''));
            $names[$kind][] = $language === '' ? $name : $language . ': ' . $name;
        }

        return $names;
    }

    /**
     * Decode a source-owned JSON text list without leaking invalid values into the view.
     *
     * @return list<string>
     */
    private static function storedTextList(mixed $value, string $table, string $field, string $identity, ?string &$problem): array
    {
        $problem = null;
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = Json::decodeValue($value, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = StoredJsonProblem::row($table, $field, $identity, $jsonError ?? 'Expected an array or object.', 'no ' . str_replace('_json', '', $field));
        }
        if (!is_array($decoded)) {
            return [];
        }

        $items = [];
        foreach ($decoded as $item) {
            $label = trim(Cast::toString($item));
            if ($label !== '') {
                $items[] = $label;
            }
        }
        return array_values(array_unique($items));
    }

}

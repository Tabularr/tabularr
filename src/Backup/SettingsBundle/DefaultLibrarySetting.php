<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Core\RowReference;
use App\Core\Utils\NameMark;
use App\Library\References\PortableReference;
use App\Library\References\ReferenceIndex;
use App\Library\References\ReferenceMatch;
use App\MediaTable\Presets\MediaControlRegistry;

/**
 * Default Library in a settings file: a word such as `last_used` as it is, and libraries as what
 * their row ids name, beside a word for an importer that does not read them.
 *
 * Libraries that are not here are left out and named. When none is here, the setting keeps the
 * value it has here. A row id in the value itself is never used.
 */
final class DefaultLibrarySetting
{
    /** The key of the exported row that holds the libraries. */
    public const string LIBRARIES = 'libraries';

    private const string LABEL = 'Default Library';

    /** Each value that names no library. */
    private const array WORDS = ['', 'last_used', '__all__', '__none__'];

    private function __construct() {}

    /** The setting's key, which the Media Table's control names. */
    public static function key(): string
    {
        return MediaControlRegistry::descriptor('library')['gate'] ?? '';
    }

    /** @return array{value: string, libraries?: list<array<string, string|bool>>} */
    public static function export(string $value, ReferenceIndex $index): array
    {
        $value = trim($value);
        if (in_array($value, self::WORDS, true)) {
            return ['value' => $value];
        }

        return [
            'value' => 'last_used',
            self::LIBRARIES => array_map(
                static fn(string $id): array => $index->describe(RowReference::Library, (int) trim($id))->toArray(),
                explode(',', $value),
            ),
        ];
    }

    /**
     * The value to store, or null to keep the one here, and what the report says.
     *
     * @return array{value: ?string, note: string}
     */
    public static function import(string $value, mixed $libraries, ReferenceIndex $index): array
    {
        if (!is_array($libraries)) {
            $value = trim($value);

            return in_array($value, self::WORDS, true)
                ? ['value' => $value, 'note' => '']
                : ['value' => null, 'note' => NameMark::of(self::LABEL) . " keeps this installation's value, because the file does not name the libraries."];
        }
        $ids = [];
        $problems = [];
        foreach ($libraries as $library) {
            $match = $index->find(PortableReference::fromFile(RowReference::Library, $library));
            if ($match->isFound()) {
                $ids[$match->id] = (string) $match->id;
            } else {
                $problems[] = $match->problem;
            }
        }
        if ($ids === []) {
            return ['value' => null, 'note' => NameMark::of(self::LABEL) . " keeps this installation's value."
                . ($problems === [] ? '' : ' The file names ' . ReferenceMatch::joined($problems) . '.')];
        }

        return [
            'value' => implode(',', $ids),
            'note' => $problems === [] ? '' : NameMark::of(self::LABEL) . ' came without ' . ReferenceMatch::joined($problems) . '.',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

use App\Core\Utils\Cast;

/**
 * The libraries a search condition names, by key in the API and by row id where a filter preset
 * stores them. A preset may also store a library by its name, which reads as that library.
 */
final readonly class LibraryKeys
{
    /**
     * @param array<string, int> $idsByKey
     * @param array<int, string> $keysById
     * @param array<string, int> $idsByName each library's id by its lowercased name
     */
    private function __construct(
        private array $idsByKey,
        private array $keysById,
        private array $idsByName,
    ) {}

    /** @param array<int, array<string, mixed>> $libraryRows rows with `id`, `config_key`, and `name` */
    public static function of(array $libraryRows): self
    {
        $idsByKey = [];
        $keysById = [];
        $idsByName = [];
        foreach ($libraryRows as $row) {
            $id = Cast::toInt($row['id'] ?? 0);
            $key = Cast::toString($row['config_key'] ?? '');
            $name = strtolower(trim(Cast::toString($row['name'] ?? '')));
            if ($id < 1) {
                continue;
            }
            if ($key !== '') {
                $idsByKey[$key] = $id;
                $keysById[$id] = $key;
            }
            if ($name !== '') {
                $idsByName[$name] = $id;
            }
        }

        return new self($idsByKey, $keysById, $idsByName);
    }

    /** The row id the condition stores for a library key, or null for a key no library has. */
    public function idOf(string $key): ?int
    {
        return $this->idsByKey[$key] ?? null;
    }

    /** The key of the library a stored value names, by id or by name, or null when none has it. */
    public function keyOfStored(string $stored): ?string
    {
        $stored = trim($stored);
        $id = preg_match('/^[0-9]+$/', $stored) === 1 ? (int) $stored : ($this->idsByName[strtolower($stored)] ?? 0);

        return $this->keysById[$id] ?? null;
    }
}

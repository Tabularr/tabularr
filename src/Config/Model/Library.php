<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * A configured library: a stable id/name plus its set of {@see LibraryPath}
 * entries.
 *
 * Built from the stored libraries by {@see \App\Config\Loading\ConfigNormalizer::normalizeLibraries()};
 * {@see \App\Config\Registry\LibraryRegistry::getLibraries()} hands these out so every
 * consumer (path matching, DB sync, the settings UI, the file scanner) reads the same
 * typed model rather than re-deriving fields from nested arrays.
 */
final readonly class Library
{
    /** The keys of {@see toConfigArray()} that a library's row keeps in its `settings_json`, because the library tables have no column for them. */
    public const array CONFIG_ONLY_KEYS = ['default_view'];

    /**
     * @param string $id Sanitized config key, unique across libraries.
     * @param string $name Human-readable name (falls back to the id).
     * @param string $description Optional free-text description.
     * @param list<LibraryPath> $paths Normalized path entries belonging to this library.
     * @param LibraryKind $kind A library or a work folder. An entry with no `kind` key is a
     *        library, so every config written before the key existed keeps its meaning.
     * @param list<array<array-key, mixed>> $refusedPaths The stored entries that name no
     *        folder, as they stand there. Nothing reads them as a path, and while there is one,
     *        what is stored of this library stays. See docs/SETTINGS.md "A library path that names
     *        no folder".
     * @param LibraryDefaultView $defaultView The view the Media page switches to when this
     *        library is picked. Last Used, the default, names none.
     */
    public function __construct(
        public string      $id,
        public string      $name,
        public string      $description,
        public array       $paths,
        public LibraryKind $kind = LibraryKind::Library,
        public array       $refusedPaths = [],
        public LibraryDefaultView $defaultView = LibraryDefaultView::LastUsed,
    ) {}

    public function isWorkFolder(): bool
    {
        return $this->kind === LibraryKind::WorkFolder;
    }

    /**
     * The ids of the connections its paths name.
     *
     * @return list<string>
     */
    public function connectionIds(): array
    {
        $ids = [];
        foreach ($this->paths as $path) {
            foreach ([$path->connectionId, ...$path->mediaServers] as $id) {
                if ($id !== null && $id !== '') {
                    $ids[$id] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    /** The sentence for a library path that names no folder. */
    public static function blankPathRefusal(string $id): string
    {
        return 'Library path cannot be empty for library: ' . $id;
    }

    /**
     * The flat snake_case representation matching a `libraries` entry of the copy of the libraries and the connections.
     * It is the boundary where a normalized model is written back to disk.
     *
     * @return array{
     *     id: string, name: string, description: string, kind: string, default_view: string,
     *     paths: list<array{
     *         path: string, media_type: string, title_depth: int,
     *         episode_notations: string, connection_id: string|null, inotify_enabled: bool,
     *         media_servers: list<string>, read_only: bool,
     *         title_folder_exceptions: list<array{folder: string, title_depth: int}>,
     *         episode_order: string, read_nfo: bool,
     *         metadata_source: string, provider_language: string, certification_country: string,
     *         use_original_title: bool|null
     *     }>
     * }
     */
    public function toConfigArray(): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'description' => $this->description,
            'kind'        => $this->kind->value,
            'default_view' => $this->defaultView->value,
            'paths'       => array_map(static fn(LibraryPath $p): array => $p->toConfigArray(), $this->paths),
        ];
    }
}

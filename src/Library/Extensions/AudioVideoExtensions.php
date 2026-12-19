<?php

declare(strict_types=1);

namespace App\Library\Extensions;

use App\Core\Files\FileTypeService;

/**
 * Whether a file's extension names audio or video, from the code's own list and the extensions a
 * person added to the `audio` and `video` extension groups.
 *
 * A person's groups add to the code's list and never take from it, so removing `mp3` from `audio`
 * changes the chips and `@audio` but not which files make a title. An empty extension and one in
 * neither list are neither audio nor video.
 */
final class AudioVideoExtensions
{
    /** @var list<string> The groups whose extensions count. */
    private const array GROUPS = ['audio', 'video'];

    public function __construct(private readonly ExtensionGroups $extensionGroups) {}

    /** Whether `$extension`, with or without its dot and in any case, names audio or video. */
    public function contains(string $extension): bool
    {
        $extension = strtolower(ltrim(trim($extension), '.'));
        if ($extension === '') {
            return false;
        }
        if (FileTypeService::isPrimaryMediaExtension($extension)) {
            return true;
        }

        $groups = $this->extensionGroups->getMergedGroups();
        foreach (self::GROUPS as $group) {
            if (in_array($extension, $groups[$group] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every extension {@see contains()} answers true for, lowercase and without the dot, for a
     * pass that asks the question of a stored `file_extension` in SQL.
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        $extensions = FileTypeService::primaryMediaExtensions();
        $groups = $this->extensionGroups->getMergedGroups();
        foreach (self::GROUPS as $group) {
            foreach ($groups[$group] ?? [] as $extension) {
                $extensions[] = strtolower(ltrim(trim($extension), '.'));
            }
        }

        return array_values(array_unique(array_filter($extensions, static fn(string $extension): bool => $extension !== '')));
    }
}

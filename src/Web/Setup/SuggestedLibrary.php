<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Model\MediaKind;

/**
 * A library the Libraries step suggests, built from the folders the connections report.
 *
 * `$note` says why a library starts unchecked, and is empty for one that starts checked.
 */
final readonly class SuggestedLibrary
{
    /** @param list<SuggestedPath> $paths */
    public function __construct(
        public string $name,
        public array  $paths,
        public bool   $checked,
        public string $note = '',
    ) {}

    /**
     * The kinds its paths hold, in path order, without repeats.
     *
     * @return list<MediaKind>
     */
    public function kinds(): array
    {
        $kinds = [];
        foreach ($this->paths as $path) {
            $kind = MediaKind::fromPathType($path->mediaType);
            if ($kind !== null && !in_array($kind, $kinds, true)) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * The connections its paths are linked to, each once, in path order: a path's media
     * servers, then its media manager.
     *
     * @return list<string>
     */
    public function apps(): array
    {
        $apps = [];
        foreach ($this->paths as $path) {
            foreach ([...$path->servers, ...($path->manager === null ? [] : [$path->manager])] as $id) {
                if (!in_array($id, $apps, true)) {
                    $apps[] = $id;
                }
            }
        }

        return $apps;
    }
}

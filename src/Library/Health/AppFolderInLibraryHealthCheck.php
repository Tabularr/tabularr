<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\Config;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderPlaces;
use Override;

/**
 * Reports a temp, trash, or transcode folder that is a library's or a work folder's own folder,
 * or holds one.
 *
 * Settings refuses to save one, so this is an install that was set that way before, by hand, or
 * by a drive that moved. It keeps running, and the warning ends with the setting.
 */
final readonly class AppFolderInLibraryHealthCheck implements HealthCheck
{
    public const string KEY = 'library.app_folder_holds_library';

    /** How many paths a sentence names. */
    private const int MAX_LISTED = 3;

    public function __construct(
        private AppFolderPlaces $places,
        private Config          $config,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $issues = [];
        foreach ($this->places->configured() as $key => $place) {
            $folder = AppFolder::from($key);
            $paths = [...$place->same, ...$place->holds];
            if ($paths === []) {
                continue;
            }
            $shown = PathNormalizer::forDisplay(PathNormalizer::normalize($folder->configured($this->config)));
            $issues[] = new HealthIssue(
                key        : self::KEY . '.' . $key,
                severity   : HealthSeverity::Warning,
                title      : $place->same !== []
                    ? 'The ' . $folder->label() . ' is also a library\'s folder'
                    : 'The ' . $folder->label() . ' holds a library',
                message    : sprintf(
                    'The %s is %s, which %s. Tabularr keeps using it and writes its own files among the media. Choose a folder that is not a library\'s folder or a work folder, and that holds neither.',
                    $folder->label(),
                    $shown,
                    self::where($shown, $place),
                ),
                actionUrl  : match ($folder) {
                    AppFolder::Temp => '/settings/tasks',
                    AppFolder::Trash => '/settings/trash',
                    AppFolder::Transcode => '/settings/media-table',
                },
                actionLabel: 'Change ' . $folder->label(),
                dismissable: true,
                fingerprint: PathNormalizer::onDiskKey($folder->configured($this->config)) . '=' . implode(',', array_map(PathNormalizer::onDiskKey(...), $paths)),
            );
        }

        return $issues;
    }

    /**
     * What the folder is or holds, after "which". A library path spelled as the setting spells
     * it is not named again, because "/media/Movies, the same folder as /media/Movies" reads as
     * two folders, while another spelling of the same folder, such as a second mount, is named so
     * that the reader can find the library.
     */
    private static function where(string $shown, AppFolderPlace $place): string
    {
        if ($place->same === []) {
            return 'holds ' . self::named($place->holds);
        }
        $others = array_values(array_filter(
            $place->same,
            static fn(string $path): bool => PathNormalizer::forDisplay($path) !== $shown,
        ));
        if (count($others) === count($place->same)) {
            return 'is the same folder as ' . self::named($others);
        }

        return 'is also the path of a library or a work folder'
            . ($others === [] ? '' : ', and the same folder as ' . self::named($others));
    }

    /** @param list<string> $paths */
    private static function named(array $paths): string
    {
        return ListWords::joined(array_map(PathNormalizer::forDisplay(...), array_slice($paths, 0, self::MAX_LISTED)))
            . (count($paths) > self::MAX_LISTED ? ', and more' : '');
    }
}

<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * Why a scan kept the rows under a path rather than marking them missing, worded for the
 * scan's warning and its closing sentence.
 */
enum LostRootReason: string
{
    /** The path answered with a storage error, or emptied, while the scan was in it. */
    case StoppedAnswering = 'stopped-answering';

    /** `/etc/fstab` mounts a share at the path, and nothing is mounted there now. */
    case FstabUnmounted = 'fstab';

    /** A systemd `.mount` unit mounts a share at the path, and nothing is mounted there now. */
    case UnitUnmounted = 'unit';

    /** An earlier scan saw a share mounted at the path, and it is an empty folder now. */
    case RecordedUnmounted = 'recorded';

    /** A systemd automount waits at the path, and the scan's access did not mount its share. */
    case AutomountFailed = 'automount';

    /** A share mounted at the path inside a library stayed silent, so the scan did not open it. */
    case SilentShare = 'silent-share';

    /**
     * One clause that starts with the paths and says why, such as "/media/films/nas has nothing
     * mounted on it, though /etc/fstab mounts a share there". It starts with a path so it reads
     * the same at the start of a sentence and after "Completed, but".
     *
     * @param list<string> $paths
     */
    public function clause(array $paths): string
    {
        $list = ListWords::firstAndMore($paths);
        $many = count($paths) > 1;
        $nothingMounted = $list . ($many ? ' have nothing mounted on them' : ' has nothing mounted on it');
        $shares = $many ? 'shares' : 'a share';

        return match ($this) {
            self::StoppedAnswering => $list . ' stopped answering or emptied during the scan',
            self::FstabUnmounted => $nothingMounted . ', though /etc/fstab mounts ' . $shares . ' there',
            self::UnitUnmounted => $nothingMounted . ', though ' . ($many ? 'systemd mount units mount ' : 'a systemd mount unit mounts ') . $shares . ' there',
            self::RecordedUnmounted => $nothingMounted . ', though an earlier scan saw ' . $shares . ' mounted there',
            self::AutomountFailed => $nothingMounted . ($many
                ? ', since their systemd automounts could not mount their shares'
                : ', since its systemd automount could not mount its share'),
            self::SilentShare => $list . ($many ? ' did not answer, so the scan left them unopened' : ' did not answer, so the scan left it unopened'),
        };
    }

    /**
     * The clauses for every path, grouped by reason and joined with ", and ". A path with no
     * reason stopped answering.
     *
     * @param list<string> $paths
     * @param array<string, self> $reasons
     */
    public static function describe(array $paths, array $reasons): string
    {
        $grouped = [];
        foreach ($paths as $path) {
            $grouped[($reasons[$path] ?? self::StoppedAnswering)->value][] = $path;
        }

        $clauses = [];
        foreach (self::cases() as $reason) {
            if (isset($grouped[$reason->value])) {
                $clauses[] = $reason->clause($grouped[$reason->value]);
            }
        }

        return implode(', and ', $clauses);
    }

    /**
     * How to stop keeping the rows under recorded mount points that stay unmounted, as one or two
     * sentences, or `''` when none of `$paths` is one. Only the person knows a share is gone for good.
     *
     * A point below a library path is retired by deleting its folder, which the next scan notices.
     * A point that is a library path itself is retired by removing the path in the settings,
     * because its folder is the library folder, and a scan refuses a library path whose folder is
     * gone rather than mark its files missing.
     *
     * @param list<string> $paths
     * @param array<string, self> $reasons
     * @param list<string> $libraryPaths every library path, to tell which points are one
     */
    public static function retireAdvice(array $paths, array $reasons, array $libraryPaths): string
    {
        $recorded = array_values(array_filter(
            $paths,
            static fn(string $path): bool => ($reasons[$path] ?? null) === self::RecordedUnmounted,
        ));
        $isLibraryPath = static function (string $point) use ($libraryPaths): bool {
            foreach ($libraryPaths as $libraryPath) {
                if (PathNormalizer::equalsOnDisk(PathNormalizer::normalize($libraryPath), PathNormalizer::normalize($point))) {
                    return true;
                }
            }

            return false;
        };
        $libraryPoints = array_values(array_filter($recorded, $isLibraryPath));
        $innerPoints = array_values(array_diff($recorded, $libraryPoints));

        $sentences = [];
        if ($libraryPoints !== []) {
            $sentences[] = count($libraryPoints) === 1
                ? 'If the share at ' . $libraryPoints[0] . ' is gone for good, remove that path from its library in '
                    . NameMark::of(SettingsPath::Libraries->value) . ' rather than delete the folder, because the folder is the library path itself.'
                : 'If the shares at ' . ListWords::firstAndMore($libraryPoints) . ' are gone for good, remove those paths from their'
                    . ' libraries in ' . NameMark::of(SettingsPath::Libraries->value) . ' rather than delete the folders, because each folder is'
                    . ' a library path itself.';
        }
        if ($innerPoints !== []) {
            $sentences[] = count($innerPoints) === 1
                ? 'If the share at ' . $innerPoints[0] . ' is gone for good, delete that folder, and the next scan marks its files missing.'
                : 'If the shares at ' . ListWords::firstAndMore($innerPoints) . ' are gone for good, delete those folders, and the next scan marks their files missing.';
        }

        return implode(' ', $sentences);
    }
}

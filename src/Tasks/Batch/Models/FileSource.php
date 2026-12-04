<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Config\Cli\RunOptions;

/**
 * The File List Source run option: where a run finds the files in its folders. Disk walks the
 * folders, and Library Database lists the files a scan has read. Automatic walks for a run a
 * trigger, an API call or the app started, and leaves the choice to the task's own search mode
 * for a run a person, a schedule or the CLI started. Named files are always walked.
 */
final class FileSource
{
    public const string AUTOMATIC = 'automatic';
    public const string DISK = 'disk';
    public const string DATABASE = 'database';

    /**
     * The choices the Run Task panel offers, in order. The first is the default.
     *
     * @var list<array{value: string, label: string}>
     */
    public const array CHOICES = [
        ['value' => self::AUTOMATIC, 'label' => 'Automatic'],
        ['value' => self::DISK, 'label' => 'Disk'],
        ['value' => self::DATABASE, 'label' => 'Library Database'],
    ];

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::CHOICES, 'value');
    }

    /** The choice `$value` names, or null for a value no choice has. Blank is Automatic. */
    public static function normalize(?string $value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return self::AUTOMATIC;
        }

        return in_array($normalized, self::values(), true) ? $normalized : null;
    }

    /** The label the Run Task panel shows for `$value`. */
    public static function label(string $value): string
    {
        foreach (self::CHOICES as $choice) {
            if ($choice['value'] === $value) {
                return $choice['label'];
            }
        }

        return $value;
    }

    /**
     * The source this run reads: Disk, Library Database, or Automatic when the task's own
     * search mode decides. Automatic becomes Disk for a run no person, schedule or CLI started,
     * because a trigger calls about a file no scan may have read yet.
     */
    public static function effective(RunOptions $runOptions): string
    {
        $chosen = self::normalize($runOptions->getFileSource()) ?? self::AUTOMATIC;
        if ($chosen !== self::AUTOMATIC) {
            return $chosen;
        }

        return $runOptions->isStartedByPersonOrSchedule() ? self::AUTOMATIC : self::DISK;
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/** What Empty Trash takes, as its dialog lists it. */
enum EmptiedTrash implements Consequence
{
    case Files;
    case BackupCopies;

    public function text(): string
    {
        return match ($this) {
            self::Files => 'The trashed files, which cannot be restored afterwards',
            self::BackupCopies => NameMark::fromStars('The copies tasks kept of what they replaced, and rejected outputs that could return to *Staged Files*'),
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Files => ['media_file_trash_entries.deleted_at', 'media_file_trash_entries.deleted_reason'],
            self::BackupCopies => ['staged_output_rejections', 'task_trash_copies'],
        };
    }
}

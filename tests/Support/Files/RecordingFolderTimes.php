<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\FolderTimes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Records each folder whose time it is asked to set, and sets none, or refuses every one. */
final class RecordingFolderTimes extends FolderTimes
{
    /** @var list<string> */
    public array $set = [];

    public function __construct(private readonly bool $refuse = false) {}

    public function setToNow(string $folder): Result
    {
        $this->set[] = $folder;

        return $this->refuse
            ? Result::fileSystemFailure('The modified time of ' . $folder . ' was not set, because the folder did not allow it.', LogLevel::Warning)
            : Result::successWithInt(1);
    }
}

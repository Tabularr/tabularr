<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Library\Rename\SidecarMove;

/** What keeps files from trading names: the name of a file, or of one beside it, that stays taken, or a folder that cannot go along. */
final readonly class TradeProblem
{
    /**
     * @param SidecarMove|null $sidecar The file or folder beside it whose new name is taken, or null for the file's own name.
     * @param bool $onAnotherDrive Whether `$sidecar` is a folder that would have to go to another drive, where a folder is only copied.
     */
    public function __construct(
        public string $path,
        public ?SidecarMove $sidecar = null,
        public bool $onAnotherDrive = false,
    ) {}
}

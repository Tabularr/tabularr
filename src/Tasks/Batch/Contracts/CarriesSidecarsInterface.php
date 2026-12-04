<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that renames or moves a video and takes the video's sidecars along with it, such
 * as its subtitles, its `.nfo`, and its pictures.
 *
 * {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer} leaves every sidecar of such a run's
 * videos out of the files the run processes, by {@see \App\Library\Rename\SidecarFiles::withoutSidecars()},
 * because the sidecar follows its video and is gone from its old name by the time the run
 * would reach it. A plan-driven task that names each file it moves, such as Move Files, does
 * not take this contract, because its plan already says which files go on their own.
 */
interface CarriesSidecarsInterface {}

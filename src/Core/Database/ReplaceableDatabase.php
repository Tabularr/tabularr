<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A database connection that can find out its file was swapped underneath it and reopen onto
 * the new one.
 *
 * The implementation is {@see \App\Core\Database\MainDatabase}, and the callers
 * are the places that begin a unit of work: the web kernel, the background runner's loop and
 * the task-worker drain. None of them reads or writes
 * a database. Each wants the lifecycle obligation that comes with living longer than a
 * restore, and taking the whole `MainDatabase` to express it would hand a request
 * dispatcher a connection it does not need.
 *
 * The interface also keeps `App\Core` and `App\Web` free of a dependency on
 * `App\Library`, as {@see \App\Core\Diagnostics\SqlitePageCacheReporter} and
 * {@see \App\Core\Diagnostics\SqliteMemoryReleaser} do for the same object. The binding is an
 * alias in `CoreDefinitions`.
 *
 * A caller calls {@see reopenIfReplaced()} at the top of each unit of work, where
 * per-request state is already being reset, and never mid-transaction, because it closes a
 * connection and an open transaction would be rolled back under the code that opened it.
 *
 * The implementation may use that moment for other work needing the same guarantee.
 * `MainDatabase` ends a transaction that leaked across the boundary there and reopens a
 * replaced `runtime.db`, so a call that replaces nothing has still done something, and it
 * stays a boundary that keeps being called.
 */
interface ReplaceableDatabase
{
    /**
     * Reopens when a restore has replaced the database file since this connection opened.
     *
     * @return bool True when it reopened. The caller's cached reads then come from a
     *              different database, and every per-unit-of-work memo is dropped.
     */
    public function reopenIfReplaced(): bool;

    /** Whether the database could not be reopened, or runtime.db not attached, so database work must wait. */
    public function runtimeAttachmentFailed(): bool;
}

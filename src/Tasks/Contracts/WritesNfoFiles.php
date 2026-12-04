<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/**
 * A task whose work is writing or filling NFO files, which no door starts while Allow Tabularr to Write
 * NFO Files is off. {@see \App\Tasks\Execution\TaskNfoPreflight} refuses it before a job exists, and
 * {@see \App\Core\Files\NfoWriteGate} refuses each write of a task that does not say so.
 */
interface WritesNfoFiles {}

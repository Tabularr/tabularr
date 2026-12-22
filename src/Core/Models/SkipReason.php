<?php

declare(strict_types=1);

namespace App\Core\Models;

/**
 * A failure reason that says a file is skipped on purpose, such as a copy into a MOV that would lose
 * a language QuickTime's table does not hold, which the run reports as the file's reason rather than
 * as an error.
 *
 * Every failure that carries such a reason in its cause chain is logged at Info, because each layer
 * that wraps the refusal with its own message, a processor, a writer, or a task, would otherwise log
 * it at its own level, Error for most, and a line at Error becomes a row on the Events page for a file
 * the run skipped as it should. {@see Result::withCause()} lowers the wrapper's level, so a failure for
 * any other reason keeps its own.
 */
interface SkipReason extends \UnitEnum {}

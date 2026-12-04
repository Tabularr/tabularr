<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * The registry key for `<log dir>/command_errors.log`.
 *
 * `LoggerFactory` registers it through {@see
 * \App\Core\Logging\Logger::registerExceptionLog()} as one of the two per-exception-class
 * detail files. Nothing in `src/` throws it today, because an external-command failure is a
 * `Result::commandFailure()` under RESULT_FLOW. The route is the documented feature, and this
 * class is what an adapter boundary would throw to reach that file. Retiring it is an owner
 * decision rather than a dead-code sweep.
 */
class CommandException extends AbstractException {}

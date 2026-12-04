<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * The registry key for `<log dir>/database_errors.log`.
 *
 * `LoggerFactory` registers it through {@see
 * \App\Core\Logging\Logger::registerExceptionLog()} as one of the two per-exception-class
 * detail files. Nothing in `src/` throws it today, because a database failure is a
 * `Result::databaseFailure()`. The route is the documented feature, and this class is what an
 * adapter boundary would throw to reach that file. Retiring it is an owner decision rather
 * than a dead-code sweep.
 */
class DatabaseException extends AbstractException {}

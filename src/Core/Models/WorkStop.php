<?php

declare(strict_types=1);

namespace App\Core\Models;

/**
 * What ended the work on a file before the work was done: a time limit that passed, or a Stop a
 * person pressed.
 *
 * Whatever ends the work, such as a command, a read, or a wait, gives its failure this reason, so a
 * reader can tell a stop from a failure that has a cause of its own. The clock cannot tell the two
 * apart, because a file can also fail for its own cause after the time limit has passed.
 * {@see WorkStops::in()} finds the reason in a failure's cause chain.
 */
interface WorkStop extends \UnitEnum {}

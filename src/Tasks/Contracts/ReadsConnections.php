<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Connections\Registry\ConnectionsNotRead;
use App\Core\ScriptTaskApi;

/**
 * Marks a task that reads one or more connections, such as Sonarr, Plex, Bazarr, or TMDB.
 *
 * Such a task leads its message with {@see ConnectionsNotRead}'s sentence for the connections that
 * did not answer, asks a connection the connection monitor holds unavailable nothing, and ends
 * Completed with errors when one could not be read. `TasksThatReadConnectionsTest` holds every
 * marked task to that: the task, or one of the classes `$through` names when the task hands the
 * reading to a service, goes through {@see ConnectionsNotRead}. The same test fails for a task
 * that reaches a connection's client through its constructor and is neither marked nor listed
 * there with why, so a new task that reads a connection cannot skip the rule unseen.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
#[ScriptTaskApi("The runner names the connections the run could not read, in the words the mark gives.")]
final readonly class ReadsConnections
{
    /**
     * @param list<class-string> $through the classes that hold the run's {@see ConnectionsNotRead} for the task, when it is not the task itself
     * @param string $one what the task did about one connection it could not read, such as "its titles were not read", for a task over files whose run names it, or '' for "it was not told about the changes"
     * @param string $many the same for several connections, such as "their titles were not read"
     */
    public function __construct(
        public array $through = [],
        public string $one = '',
        public string $many = '',
    ) {}
}

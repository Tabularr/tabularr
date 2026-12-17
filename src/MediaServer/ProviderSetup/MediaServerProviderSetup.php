<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Puts the app's metadata provider into a media server that can ask one, behind the server's own source.
 *
 * Reading needs no permission. {@see add()} changes the agent of libraries, so its caller asks the
 * connection first.
 */
interface MediaServerProviderSetup extends ConnectionPort
{
    /** @return Result<string> the server's own id, which it names itself with when it asks the provider */
    public function serverId(Connection $connection, string $baseUrl): Result;

    /** @return Result<list<string>> the identifiers of the providers the server lists */
    public function identifiers(Connection $connection, string $baseUrl): Result;

    /**
     * The titles of the libraries whose agent has the app's provider as its primary provider, read
     * from the server now. Such a library is matched again under the app's ids.
     *
     * @return Result<list<string>>
     */
    public function providerPrimary(Connection $connection, string $baseUrl): Result;

    /**
     * The keys of the libraries whose agent holds the app's provider, read from the server now. The
     * server's text in such a library is what the provider sent it, so a decision on Metadata Matches
     * asks the server to refresh a title there.
     *
     * @return Result<list<string>>
     */
    public function agentLibraries(Connection $connection, string $baseUrl): Result;

    /** @return Result<list<ProviderLibrary>> the libraries of TV shows and of movies, each with whether it can take the provider */
    public function libraries(Connection $connection, string $baseUrl, ProviderAddress $provider): Result;

    /**
     * Adds the provider behind the server's own source and gives the chosen libraries that agent.
     *
     * The order of the two is read back before any library is touched, and a library that does not
     * use the server's own source alone, or the app's agent, is left as it is. A refusal is the
     * answer only when no library took the agent, because otherwise the report has to say which
     * libraries changed and which were left with the refusal's reason.
     *
     * @param list<string> $libraryKeys
     * @return Result<ProviderSetupReport>
     */
    public function add(Connection $connection, string $baseUrl, ProviderAddress $provider, array $libraryKeys): Result;

    /**
     * A metadata refresh of each item by its own ID on the server, which has the server ask its
     * agents again for that one title and no other. It is never a metadata refresh of a whole
     * library.
     *
     * @param list<string> $remoteIds
     * @return Result<int> how many items the server held and took the refresh for
     */
    public function refreshItems(Connection $connection, string $baseUrl, array $remoteIds): Result;
}

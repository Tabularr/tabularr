<?php

declare(strict_types=1);

namespace App\Connections\Plex\ProviderSetup;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\ProviderAddress;
use App\MediaServer\ProviderSetup\ProviderLibrary;
use App\MediaServer\ProviderSetup\ProviderLibraryStand;
use App\MediaServer\ProviderSetup\ProviderSetupFailure;
use App\MediaServer\ProviderSetup\ProviderSetupReport;
use Override;

/**
 * Adds the app's provider to a Plex server, in the agent Tabularr Metadata Provider (TV Shows) behind
 * Plex Series for libraries of TV shows, and in the agent Tabularr Metadata Provider (Movies) behind
 * Plex Movie for libraries of movies.
 *
 * Plex Series, or Plex Movie, has to stay the agent's primary provider, because the primary provider
 * gives every item its GUID. A person may drag the provider above it in Plex, which changes only the
 * titles and summaries, so that place is kept, also for the provider of a new address that takes the
 * old one's place. The agent is read back after it is set, and no library is touched unless nothing
 * but the provider stands ahead of the primary provider. Each kind of library has an agent of its
 * own, because Plex gives an agent one primary provider, and that provider names one kind of item.
 * A checked library that is on the app's agent already is left as it is, and is neither changed nor
 * failed in the report.
 *
 * Tabularr never asks Plex for a metadata refresh of a library, so giving a library the agent changes
 * nothing that Plex shows yet: Plex queued no metadata refresh and no library scan for it on a library
 * of 230 shows (Plex 1.43.6.11212, 2026-12-16), and each item takes the provider's text at its own next
 * metadata refresh. {@see refreshItems()} is the metadata refresh of single items by their rating keys,
 * which a decision on Metadata Matches sends for the one title a person confirmed.
 * See docs/METADATA_PROVIDERS.md "The Tabularr Metadata Provider".
 */
final class PlexProviderSetup implements MediaServerProviderSetup
{
    /**
     * Each kind of library the provider serves, by Plex's type of the library: the provider that stays
     * first, what Plex shows for it, the name of the agent Add to Plex makes, the name an earlier Add
     * to Plex gave that agent, and Plex's type of the library's items. The agent's name starts with
     * Tabularr, never with Plex, so nothing Tabularr adds to Plex reads as one of Plex's own.
     */
    private const array KINDS = [
        'show'  => ['primary' => 'tv.plex.agents.series', 'name' => 'Plex Series', 'agent' => ProviderAddress::SHOWS_TITLE, 'former' => 'Tabularr Series', 'items' => 2],
        'movie' => ['primary' => 'tv.plex.agents.movie', 'name' => 'Plex Movie', 'agent' => ProviderAddress::MOVIES_TITLE, 'former' => 'Tabularr Movie', 'items' => 1],
    ];

    /**
     * The names Add to Plex gave the agents of both kinds before each kind had a name of its own,
     * Plex and Tabularr first and then Tabularr, so that Plex listed two agents of one name. Each is
     * told apart by its primary provider. An agent under one of these names, or under its kind's
     * former name, takes the kind's name when Add to Plex uses it, while a name a person gave it stays.
     */
    private const array FORMER_AGENTS = ['Tabularr', 'Plex and Tabularr'];

    /**
     * Plex's own old agents, which a sentence calls "Plex's old … agent". Personal Media Shows and
     * Personal Media name themselves.
     */
    private const array PLEX_OLD_AGENTS = ['com.plexapp.agents.thetvdb', 'com.plexapp.agents.themoviedb', 'com.plexapp.agents.imdb'];

    public function __construct(
        private readonly PlexApiClient $plex,
        private readonly PlexMetadataAgentClient $agents,
        private readonly PlexProviderAgentLibraries $holding,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        return $this->plex->getIdentity($baseUrl, $connection->apiKey);
    }

    #[Override]
    public function identifiers(Connection $connection, string $baseUrl): Result
    {
        $providers = $this->agents->providers($baseUrl, $connection->apiKey);

        return $providers->isFailure() ? $providers : Result::successWithArray(array_column($providers->getValue(), 'identifier'), '', LogLevel::Debug);
    }

    /** Plex gives a library the primary identifier of its agent, so one of the app's prefix tells it. */
    #[Override]
    public function providerPrimary(Connection $connection, string $baseUrl): Result
    {
        $sections = $this->agents->libraries($baseUrl, $connection->apiKey);

        return $sections->isFailure() ? $sections : Result::successWithArray(array_values(array_map(
            static fn(array $section): string => $section['title'],
            array_filter($sections->getValue(), static fn(array $section): bool => PlexMetadataAgent::isAppProvider($section['agent'])),
        )), '', LogLevel::Debug);
    }

    /** The libraries are read as a sync reads them, so Add to Plex and a sync keep the same verdict. */
    #[Override]
    public function agentLibraries(Connection $connection, string $baseUrl): Result
    {
        $sections = $this->plex->getSections($baseUrl, $connection->apiKey);

        return $sections->isFailure() ? $sections : $this->holding->holding($baseUrl, $connection->apiKey, $sections->getValue());
    }

    #[Override]
    public function libraries(Connection $connection, string $baseUrl, ProviderAddress $provider): Result
    {
        $token = $connection->apiKey;
        $providers = $this->agents->providers($baseUrl, $token);
        $agents = $providers->isFailure() ? $providers : $this->agents->agents($baseUrl, $token);
        $sections = $agents->isFailure() ? $agents : $this->agents->libraries($baseUrl, $token);
        if ($sections->isFailure()) {
            return $sections;
        }
        $names = $this->oldAgentNames($baseUrl, $token, $sections->getValue());
        $libraries = [];
        foreach (self::KINDS as $type => $kind) {
            $own = self::ownAgent($agents->getValue(), $providers->getValue(), self::addressOf($provider, $type), $kind);
            foreach ($sections->getValue() as $section) {
                if ($section['type'] !== $type) {
                    continue;
                }
                $items = $this->plex->getSectionItems($baseUrl, $token, $section['key'], $kind['items'], 0, 1);
                [$stand, $agentName, $ahead] = self::stand($section, $own, $agents->getValue(), $providers->getValue(), $names, $kind);
                $libraries[] = new ProviderLibrary(
                    $section['key'],
                    $section['title'],
                    $items->isSuccess() ? $items->getValue()['total'] : null,
                    $stand,
                    $agentName,
                    $ahead,
                    $type === 'movie',
                );
            }
        }

        return Result::successWithArray($libraries, '', LogLevel::Debug);
    }

    #[Override]
    public function add(Connection $connection, string $baseUrl, ProviderAddress $provider, array $libraryKeys): Result
    {
        $token = $connection->apiKey;
        $sections = $this->agents->libraries($baseUrl, $token);
        $agents = $sections->isFailure() ? $sections : $this->agents->agents($baseUrl, $token);
        $before = $agents->isFailure() ? $agents : $this->agents->providers($baseUrl, $token);
        if ($before->isFailure()) {
            return $before;
        }
        $checked = array_values(array_filter($sections->getValue(), static fn(array $section): bool => in_array($section['key'], $libraryKeys, true)));
        $changed = [];
        $failed = [];
        $renamed = [];
        foreach ($checked as $section) {
            if (!isset(self::KINDS[$section['type']])) {
                $failed[$section['title']] = 'It is no library of TV shows or movies, so it was left as it is.';
            }
        }
        // A kind's agent is made or brought up to date where a library of that kind is checked, and
        // where the agent is there already, so a new address takes the old one's place in it. A
        // server with no agent and nothing checked gets the agent of TV shows, as it always has.
        $nothing = array_all($checked, static fn(array $section): bool => !isset(self::KINDS[$section['type']]));
        // The first refusal of a kind's agent, which answers the whole request when no library took the agent.
        $refused = null;
        // Whether Plex was asked to give the agent to a library, which a refusal then says, so the
        // caller reads the libraries again only when one may have changed.
        $askedLibrary = false;
        foreach (self::KINDS as $type => $kind) {
            $ofKind = array_values(array_filter($checked, static fn(array $section): bool => $section['type'] === $type));
            $address = self::addressOf($provider, $type);
            $existing = self::ownAgent($agents->getValue(), $before->getValue(), $address, $kind);
            if ($ofKind === [] && $existing === null && !($nothing && $type === 'show')) {
                continue;
            }
            $agent = $this->agentWithProvider($baseUrl, $token, $address, $kind);
            if ($agent->isFailure()) {
                if ($ofKind === [] && $type !== 'show') {
                    continue;
                }
                // The libraries of TV shows may have taken their agent already, so a refusal of the
                // agent of movies leaves the movies and keeps what changed.
                $refused ??= $agent;
                foreach ($ofKind as $section) {
                    $failed[$section['title']] = $agent->getMessage();
                }
                continue;
            }
            $ours = $agent->getValue();
            if ($existing !== null && self::formerName($existing->title, $kind) && $ours->title === $kind['agent']) {
                $renamed[] = $kind['agent'];
            }
            $nowAgents = $this->agents->agents($baseUrl, $token);
            $providers = $nowAgents->isFailure() ? $nowAgents : $this->agents->providers($baseUrl, $token);
            if ($providers->isFailure()) {
                return $askedLibrary ? $providers->withFailureReason(ProviderSetupFailure::LibrariesChangedFirst) : $providers;
            }
            $names = $this->oldAgentNames($baseUrl, $token, $ofKind);
            foreach ($ofKind as $section) {
                [$stand, $agentName] = self::stand($section, $ours, $nowAgents->getValue(), $providers->getValue(), $names, $kind);
                // A library on the agent already is left as it is, as the agent made already is, so
                // Plex is not asked to set the agent again.
                if ($stand === ProviderLibraryStand::Added) {
                    continue;
                }
                if (!$stand->canTakeTheAgent()) {
                    $failed[$section['title']] = 'It uses ' . $agentName . ', so it was left as it is.';
                    continue;
                }
                $askedLibrary = true;
                $problem = $this->giveAgent($baseUrl, $token, $section['key'], $ours->id, $kind['primary']);
                if ($problem === '') {
                    $changed[] = $section['title'];
                } else {
                    $failed[$section['title']] = $problem;
                }
            }
        }
        if ($refused !== null && $changed === []) {
            return $askedLibrary ? $refused->withFailureReason(ProviderSetupFailure::LibrariesChangedFirst) : $refused;
        }
        $this->dropFormerProviders($baseUrl, $token, $provider);
        $this->dropFormerProviders($baseUrl, $token, $provider->ofMovies());

        return Result::successWithObject(new ProviderSetupReport($changed, $failed, $renamed), 'Added the metadata provider to ' . LogText::name($connection->name) . '.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The app's agent of one kind of library, with Plex Series or Plex Movie first and the provider
     * behind it, made and checked.
     *
     * @param array{primary: string, name: string, agent: string, former: string, items: int} $kind
     * @return Result<PlexMetadataAgent>
     */
    private function agentWithProvider(string $baseUrl, #[\SensitiveParameter] string $token, ProviderAddress $provider, array $kind): Result
    {
        $before = $this->agents->providers($baseUrl, $token);
        if ($before->isFailure()) {
            return $before;
        }
        $series = self::providerOf($before->getValue(), $kind['primary']);
        if ($series === null) {
            return self::refusal('This Plex server has no ' . $kind['name'] . ', which the provider stands behind.');
        }
        $known = array_find($before->getValue(), static fn(array $row): bool => $row['identifier'] === $provider->identifier);
        if ($known === null) {
            $added = $this->agents->addProvider($baseUrl, $token, $provider->uri);
            if ($added->isFailure()) {
                return $added;
            }
        } elseif ($known['uri'] !== $provider->uri) {
            return self::refusal('Plex knows this provider under another host. Delete it in Plex under ' . SettingsPath::of('Settings', 'Metadata Agents') . NameMark::fromStars(' first, or choose *Replace Address* here.'));
        } elseif ($known['title'] !== $kind['agent']) {
            // Plex keeps the name the address served when the provider was added, so a provider that an
            // earlier Add to Plex added under a former name is read again in place. One that Plex does
            // not read again still answers under its old name, so the refusal is only logged.
            $this->agents->readProviderAgain($baseUrl, $token, $known['id'], $provider->uri)->log($this->resultHandler, __METHOD__);
        }
        $providers = $this->agents->providers($baseUrl, $token);
        $agents = $providers->isFailure() ? $providers : $this->agents->agents($baseUrl, $token);
        if ($agents->isFailure()) {
            return $agents;
        }
        $ours = self::providerOf($providers->getValue(), $provider->identifier);
        if ($ours === null) {
            return self::refusal('Plex asked the address and did not keep the provider.');
        }
        $agent = self::ownAgent($agents->getValue(), $providers->getValue(), $provider, $kind);
        if ($agent === null) {
            $made = $this->agents->addAgent($baseUrl, $token, $kind['agent'], $kind['primary']);
            if ($made->isFailure()) {
                return $made;
            }
        }
        $agent ??= $this->readOwnAgent($baseUrl, $token, $provider, null, $kind);
        if ($agent === null || $agent->items === []) {
            return self::refusal('Plex did not keep the agent.');
        }
        $former = self::formerProviders($providers->getValue(), $provider);
        $seriesPlace = $agent->placeOf($series);
        if ($seriesPlace === null || !self::onlyOursAhead($agent, $seriesPlace, [$ours, ...$former])) {
            // Tabularr may stand above Plex Series or Plex Movie, so "it is not first" would be wrong
            // where a person dragged Tabularr up and another provider stands between the two.
            $primary = $kind['name'];
            return self::refusal(
                'Tabularr could not confirm that no provider but Tabularr stands above ' . $primary . ' in the agent ' . $agent->title . ', so no library was changed. '
                . 'In that agent, Tabularr may stand above or below ' . $primary . ', and every other provider has to stand below ' . $primary . '. '
                . 'Check the agent in Plex under ' . SettingsPath::of('Settings', 'Metadata Agents') . ', move any other provider below ' . $primary . NameMark::fromStars(', then use the *Add to Plex* button again.'),
            );
        }
        // A provider a person dragged above Plex Series keeps its place, because that changes only the
        // titles and summaries. One the agent does not hold yet takes the place of the provider of a
        // replaced address, which may stand above Plex Series for the same reason, and goes right
        // behind Plex Series when the agent holds none. Plex puts a provider the agent does not hold yet
        // at the end whatever the request names, and moves one it holds, so the request is sent twice.
        $placed = $agent->placeOf($ours) === null;
        $formerPlace = array_find_key($agent->items, static fn(array $item): bool => in_array($item['provider'], $former, true));
        $aheadBefore = $formerPlace !== null && $formerPlace < $seriesPlace;
        for ($sent = 0; $placed && $sent < 2; $sent++) {
            $put = $this->agents->putBehind($baseUrl, $token, $agent->id, $ours, $agent->items[$formerPlace ?? $seriesPlace]['item']);
            if ($put->isFailure()) {
                return $put;
            }
        }
        foreach ($agent->items as $item) {
            if (in_array($item['provider'], $former, true)) {
                $this->agents->takeOut($baseUrl, $token, $agent->id, $item['provider'])->log($this->resultHandler, __METHOD__);
            }
        }
        // An agent that an earlier Add to Plex named takes the name it gives now. A Plex that refuses
        // the rename keeps a working agent under the old name, so the refusal is only logged.
        if (self::formerName($agent->title, $kind)) {
            $this->agents->renameAgent($baseUrl, $token, $agent->id, $kind['agent'])->log($this->resultHandler, __METHOD__);
        }
        $checked = $this->readOwnAgent($baseUrl, $token, $provider, $agent->id, $kind);
        $checkedSeries = $checked?->placeOf($series);
        $checkedOurs = $checked?->placeOf($ours);

        return $checked !== null && $checkedSeries !== null && $checkedOurs !== null && self::onlyOursAhead($checked, $checkedSeries, [$ours])
            && (!$placed || ($checkedOurs < $checkedSeries) === $aheadBefore)
            ? Result::successWithObject($checked, '', LogLevel::Debug)
            : self::refusal(
                'Tabularr could not confirm that Plex kept the order it asked for in the agent ' . $agent->title . ', so no library was changed. '
                . 'In that agent, no provider but Tabularr may stand above ' . $kind['name'] . ', and Tabularr may stand above or below ' . $kind['name'] . '. '
                . 'Check the agent in Plex under ' . SettingsPath::of('Settings', 'Metadata Agents') . NameMark::fromStars(', then use the *Add to Plex* button again.'),
            );
    }

    /**
     * Whether every provider ahead of Plex Series in the agent is one of the app's.
     *
     * @param list<int> $ours
     */
    private static function onlyOursAhead(PlexMetadataAgent $agent, int $seriesPlace, array $ours): bool
    {
        return array_all(array_slice($agent->items, 0, $seriesPlace), static fn(array $item): bool => in_array($item['provider'], $ours, true));
    }

    /** @param array{primary: string, name: string, agent: string, former: string, items: int} $kind */
    private function readOwnAgent(string $baseUrl, #[\SensitiveParameter] string $token, ProviderAddress $provider, ?int $agentId, array $kind): ?PlexMetadataAgent
    {
        $agents = $this->agents->agents($baseUrl, $token);
        $providers = $this->agents->providers($baseUrl, $token);
        if ($agents->isFailure() || $providers->isFailure()) {
            return null;
        }

        return $agentId === null
            ? self::ownAgent($agents->getValue(), $providers->getValue(), $provider, $kind)
            : array_find($agents->getValue(), static fn(PlexMetadataAgent $agent): bool => $agent->id === $agentId);
    }

    /** Why a library did not take the agent, or '' when it has it. */
    private function giveAgent(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryKey, int $agentId, string $primary): string
    {
        $set = $this->agents->setAgent($baseUrl, $token, $libraryKey, $primary, $agentId);
        if ($set->isFailure()) {
            return $set->getMessage();
        }
        $sections = $this->agents->libraries($baseUrl, $token);
        $section = $sections->isFailure() ? null : array_find($sections->getValue(), static fn(array $row): bool => $row['key'] === $libraryKey);
        if ($section === null || $section['agent'] !== $primary || $section['agent_id'] !== $agentId) {
            return 'Plex did not keep the agent.';
        }
        return '';
    }

    #[Override]
    public function refreshItems(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $held = 0;
        foreach ($remoteIds as $ratingKey) {
            $asked = $this->plex->refreshItem($baseUrl, $connection->apiKey, $ratingKey);
            if ($asked->isFailure()) {
                return $asked;
            }
            $held += $asked->getValue() ? 1 : 0;
        }

        return Result::successWithInt($held, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The provider an agent of this type of library holds: the address itself for TV shows, its provider of movies for movies. */
    private static function addressOf(ProviderAddress $provider, string $type): ProviderAddress
    {
        return $type === 'movie' ? $provider->ofMovies() : $provider;
    }

    /** Deletes the providers of replaced addresses no agent holds any more. Plex refuses one that is in use. */
    private function dropFormerProviders(string $baseUrl, #[\SensitiveParameter] string $token, ProviderAddress $provider): void
    {
        $providers = $this->agents->providers($baseUrl, $token);
        foreach ($providers->isSuccess() ? self::formerProviders($providers->getValue(), $provider) : [] as $id) {
            $this->agents->deleteProvider($baseUrl, $token, $id)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The agent behind the kind's primary provider that Tabularr made: one under the kind's name or
     * a name an earlier Add to Plex gave, the one that holds the app's provider first, and else one
     * that holds the app's provider under a name a person gave it.
     *
     * A name comes before what an agent holds, because a person may put the app's provider into an
     * agent of their own beside other providers, and a library given that agent would take those
     * providers too. Plex lists the agents in the order they were made, so without the names the
     * agent chosen would depend on which of the two a person made first.
     *
     * @param list<PlexMetadataAgent> $agents
     * @param list<array{id: int, identifier: string, uri: string, title: string}> $providers
     * @param array{primary: string, name: string, agent: string, former: string, items: int} $kind
     */
    private static function ownAgent(array $agents, array $providers, ProviderAddress $provider, array $kind): ?PlexMetadataAgent
    {
        $own = [...self::formerProviders($providers, $provider), self::providerOf($providers, $provider->identifier) ?? 0];
        $theirs = array_filter($agents, static fn(PlexMetadataAgent $agent): bool => !$agent->builtIn && $agent->primaryIdentifier === $kind['primary']);
        $holds = static fn(PlexMetadataAgent $agent): bool => array_any($agent->items, static fn(array $item): bool => in_array($item['provider'], $own, true));
        $named = static fn(PlexMetadataAgent $agent): bool => $agent->title === $kind['agent'] || self::formerName($agent->title, $kind);

        return array_find($theirs, static fn(PlexMetadataAgent $agent): bool => $agent->title === $kind['agent'] && $holds($agent))
            ?? array_find($theirs, static fn(PlexMetadataAgent $agent): bool => $named($agent) && $holds($agent))
            ?? array_find($theirs, static fn(PlexMetadataAgent $agent): bool => $agent->title === $kind['agent'])
            ?? array_find($theirs, $named)
            ?? array_find($theirs, $holds);
    }

    /**
     * Whether an agent's name is one that an earlier Add to Plex gave the agent of this kind.
     *
     * @param array{primary: string, name: string, agent: string, former: string, items: int} $kind
     */
    private static function formerName(string $title, array $kind): bool
    {
        return $title === $kind['former'] || in_array($title, self::FORMER_AGENTS, true);
    }

    /**
     * How a library stands toward the provider, the name Plex shows for its agent, and whether the
     * provider was dragged ahead of Plex Series, or Plex Movie, in an agent that keeps it as its primary.
     *
     * A library on Plex Series or Plex Movie with no agent, or with one Plex no longer lists, is one
     * Plex kept from before its agents and fills in when the library is saved in Edit Library, so it is
     * on that provider alone. A library on one of Plex's old agents has no agent, and is named as
     * /system/agents names its agent identifier.
     *
     * @param array{key: string, title: string, type: string, agent: string, agent_id: int} $section
     * @param list<PlexMetadataAgent> $agents
     * @param list<array{id: int, identifier: string, uri: string, title: string}> $providers
     * @param array<string, string> $names what Plex names each agent identifier
     * @param array{primary: string, name: string, agent: string, former: string, items: int} $kind
     * @return array{ProviderLibraryStand, string, bool}
     */
    private static function stand(array $section, ?PlexMetadataAgent $own, array $agents, array $providers, array $names, array $kind): array
    {
        $agent = $section['agent_id'] > 0 ? array_find($agents, static fn(PlexMetadataAgent $agent): bool => $agent->id === $section['agent_id']) : null;
        $title = $agent === null || $agent->title === '' ? 'another agent' : $agent->title;
        if (PlexMetadataAgent::isAppProvider($section['agent']) || PlexMetadataAgent::isAppProvider($agent->primaryIdentifier ?? '')) {
            return [ProviderLibraryStand::ProviderPrimary, $title, false];
        }
        if ($agent === null) {
            return $section['agent'] === $kind['primary']
                ? [ProviderLibraryStand::ServerSource, $kind['name'], false]
                : [ProviderLibraryStand::OldAgent, self::oldAgentName($section['agent'], $names), false];
        }
        if ($section['agent'] !== $kind['primary'] || $agent->primaryIdentifier !== $kind['primary']) {
            return [ProviderLibraryStand::OtherAgent, $title, false];
        }
        if ($agent->builtIn) {
            return [ProviderLibraryStand::ServerSource, $title, false];
        }
        if ($agent->id !== $own?->id) {
            return [ProviderLibraryStand::OtherAgent, $title, false];
        }
        $series = $agent->placeOf(self::providerOf($providers, $kind['primary']) ?? 0);
        $tabularr = array_column(array_filter($providers, static fn(array $row): bool => PlexMetadataAgent::isAppProvider($row['identifier'])), 'id');
        $first = array_find_key($agent->items, static fn(array $item): bool => in_array($item['provider'], $tabularr, true));

        return [ProviderLibraryStand::Added, $title, $first !== null && $series !== null && $first < $series];
    }

    /**
     * What Plex names one of its old agents: "Personal Media Shows" as it is, Plex's old TheTVDB, The
     * Movie Database, and Plex Movie agents as such, any other by Plex's name, and "another agent"
     * when Plex gives none.
     *
     * @param array<string, string> $names
     */
    private static function oldAgentName(string $identifier, array $names): string
    {
        $name = trim($names[$identifier] ?? '');
        if ($name === '') {
            return 'another agent';
        }

        return in_array($identifier, self::PLEX_OLD_AGENTS, true) ? "Plex's old " . $name . ' agent' : $name;
    }

    /**
     * The names Plex shows for agents, read only when one of these libraries uses an old agent.
     *
     * @param list<array{key: string, title: string, type: string, agent: string, agent_id: int}> $sections
     * @return array<string, string>
     */
    private function oldAgentNames(string $baseUrl, #[\SensitiveParameter] string $token, array $sections): array
    {
        $old = array_any($sections, static fn(array $section): bool => isset(self::KINDS[$section['type']]) && $section['agent_id'] <= 0 && $section['agent'] !== self::KINDS[$section['type']]['primary']);
        $names = $old ? $this->agents->agentNames($baseUrl, $token)->log($this->resultHandler, __METHOD__) : null;

        return $names !== null && $names->isSuccess() ? $names->getValue() : [];
    }

    /**
     * @param list<array{id: int, identifier: string, uri: string, title: string}> $providers
     * @return list<int>
     */
    private static function formerProviders(array $providers, ProviderAddress $provider): array
    {
        return array_values(array_map(
            static fn(array $row): int => $row['id'],
            array_filter($providers, static fn(array $row): bool => in_array($row['identifier'], $provider->formerIdentifiers, true)),
        ));
    }

    /** @param list<array{id: int, identifier: string, uri: string, title: string}> $providers */
    private static function providerOf(array $providers, string $identifier): ?int
    {
        return array_find($providers, static fn(array $row): bool => $row['identifier'] === $identifier)['id'] ?? null;
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::runtimeFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}

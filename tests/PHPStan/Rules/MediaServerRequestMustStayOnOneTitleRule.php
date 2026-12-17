<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Refuses every way Tabularr's code could ask Plex for a metadata refresh beyond one item, or for an
 * analysis, whoever starts the request, a person's button included.
 *
 * A library scan and a metadata refresh are two different requests. A library scan reads the disk
 * for files that were added, moved, or removed, and is light. A metadata refresh asks the agents and
 * providers again, downloads images, and matches again, and is heavy. Plex turns `force=1`, with a
 * path or without, into a metadata refresh of every item in the section: one forced library scan of
 * a show's folder refreshed all 230 shows of a lab library (Plex 1.43.6.11212, 2026-12-16). So in
 * the namespaces this rule reads, it flags:
 *
 * - a string that holds `force=`, the query of a forced request;
 * - an array item keyed `force`, the same query built as an array;
 * - a string that holds `/analyze`, Plex's request to analyze media again;
 * - a string that holds `/library/sections/all`, Plex's request for every section at once;
 * - a command whose `name` is `RefreshSeries`, `RefreshMovie`, `RefreshArtist`, or `RefreshAlbum`, or
 *   the refresh command a Sonarr, Radarr, or Lidarr type holds, because a refresh command asks their
 *   metadata hosts again, and with no title named refreshes every series, movie, or artist, while a
 *   rescan reads only the disk (lab guest 1377, 2026-12-17: Sonarr 4.0.20 and Radarr 6.3.0 called no
 *   metadata host for a rescan of one title or of all 210 series and 1,048 movies);
 * - `ReplaceAllMetadata` or `ReplaceAllImages` set true, Jellyfin's and Emby's request to replace an
 *   item's metadata or images;
 * - a string that holds `/Library/Refresh`, Jellyfin's and Emby's refresh of every library, or
 *   `/ScheduledTasks/Running/`, the start of a scheduled task such as their library scan.
 *
 * The metadata refresh of one item by its rating key, `/library/metadata/{id}/refresh`, and a plain
 * library scan, `/library/sections/{key}/refresh` with no `force`, stay allowed; which callers may
 * send the library scan of a whole section, `ServerScanRequestsPassTheGuardTest` keeps. A comment is
 * not code, so docblocks may name what is refused.
 *
 * @implements Rule<Node>
 */
final class MediaServerRequestMustStayOnOneTitleRule implements Rule
{
    /** @param list<string> $namespacePrefixes the namespaces whose code talks to media servers */
    public function __construct(private readonly array $namespacePrefixes) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof String_ && !$node instanceof ArrayItem) {
            return [];
        }
        $namespace = $scope->getNamespace() ?? '';
        if (!array_any($this->namespacePrefixes, static fn(string $prefix): bool => str_starts_with($namespace . '\\', $prefix))) {
            return [];
        }

        $message = match (true) {
            $node instanceof ArrayItem => self::itemMessage($node),
            str_contains(strtolower($node->value), 'force=') => 'A media server request must not carry "force=", because Plex turns force=1 into a metadata refresh of every item in the section.',
            str_contains($node->value, '/analyze') => 'A media server request must not ask Plex to analyze media, which reads the files again. Tabularr sends a library scan, or a metadata refresh of one item.',
            str_contains($node->value, '/library/sections/all') => 'A media server request must not name every Plex section at once. Tabularr sends a library scan of one folder or of one section.',
            str_contains($node->value, '/Library/Refresh') => 'A media server request must not ask Jellyfin or Emby to refresh every library. Tabularr tells them of the paths that changed.',
            str_contains($node->value, '/ScheduledTasks/Running/') => 'A media server request must not start a scheduled task of Jellyfin or Emby, whose library task reads every library. Tabularr tells them of the paths that changed.',
            default => null,
        };

        return $message === null ? [] : [RuleErrorBuilder::message($message)->identifier('mediaServer.requestBeyondOneTitle')->build()];
    }

    /** The message for an array item that builds a refused request, or null. */
    private static function itemMessage(ArrayItem $node): ?string
    {
        if (!$node->key instanceof String_) {
            return null;
        }
        $key = $node->key->value;
        if (strtolower($key) === 'force') {
            return 'A media server request must not carry a "force" key, because Plex turns force=1 into a metadata refresh of every item in the section.';
        }
        if ($key === 'name' && (($node->value instanceof String_ && preg_match('/^Refresh(Series|Movie|Artist|Album)$/', $node->value->value) === 1)
            || ($node->value instanceof PropertyFetch && $node->value->name instanceof Identifier && $node->value->name->name === 'refreshCommand'))) {
            return 'A request must not send Sonarr, Radarr, or Lidarr a refresh command, which asks their metadata hosts again; with no title named it refreshes every series, movie, or artist. Tabularr sends a rescan, which reads only the disk.';
        }
        if (in_array($key, ['ReplaceAllMetadata', 'ReplaceAllImages'], true)
            && (($node->value instanceof String_ && strtolower($node->value->value) === 'true')
                || ($node->value instanceof ConstFetch && strtolower($node->value->name->toString()) === 'true'))) {
            return 'A media server request must not replace an item\'s metadata or images. Tabularr asks Jellyfin or Emby to fill in what is missing, for one item.';
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Api;

use App\Auth\ApiToken;
use App\Config\Model\PathMapper;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Rewrites the paths a token caller sends into server paths and the server paths an answer
 * carries back into the caller's, and reads the `targetPaths` field the job launch and a
 * script trigger share.
 *
 * Two passes run in order. The token's own rules run first, because the path dialect is a
 * property of the speaker and the token identifies the speaker on every request. The
 * install-wide Path Translation table in `path_mappings.client_mounts` runs second. The
 * specific rule narrows a path into the vocabulary the general table is written in, and
 * reversing them would ask the install's table to recognize a root only one caller uses.
 * A path no rule covers passes through unchanged, so an install with no rows translates
 * nothing. docs/API.md, "Paths are translated both ways", states the contract.
 *
 * The boundary owns this conversion rather than {@see \App\Tasks\Execution\TaskLifecycleService},
 * because that service is shared with the web UI, which hands it server paths.
 */
final class CallerPathTranslator
{
    public function __construct(
        private readonly MountMapResolver $mountMapResolver,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<string> $paths
     * @param ApiToken|null $token The caller, whose rules run first, or null for the browser session.
     * @return list<string>
     */
    public function toServer(array $paths, #[\SensitiveParameter] ?ApiToken $token): array
    {
        // Built per call. The services outlive the request in FrankenPHP worker mode, and
        // the rules belong to the caller.
        $callerMapper = (new PathMapper($token === null ? [] : $token->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);

        $translated = [];
        foreach ($paths as $path) {
            // A path the mapper refuses names no file, so it becomes a blank path in its place.
            $translated[] = $this->mountMapResolver->mapClientToServer($callerMapper->toLocal($path) ?? '');
        }

        return $translated;
    }

    /**
     * Turns server paths into the caller's view, the install's table first and the token's
     * rules second, the reverse of {@see toServer()}. A v1 answer reads paths in the dialect
     * its caller writes, as docs/API.md "Paths are translated both ways" states. One closure
     * serves one answer, so a page of rows builds the caller's mapper once.
     *
     * @param ApiToken|null $token The caller, or null for the browser session, which has no rules of its own.
     * @return \Closure(string): string
     */
    public function toCaller(#[\SensitiveParameter] ?ApiToken $token): \Closure
    {
        return $this->toCallerThrough($token === null ? [] : $token->pathMappings);
    }

    /**
     * {@see toCaller()} for a caller named by its rules rather than its token, as a
     * notification target is.
     *
     * @param list<array{remote: string, local: string}> $pathMappings
     * @return \Closure(string): string
     */
    public function toCallerThrough(array $pathMappings): \Closure
    {
        $callerMapper = $pathMappings === [] ? null : (new PathMapper($pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);

        return function (string $path) use ($callerMapper): string {
            $clientPath = $this->mountMapResolver->mapServerToClient($path);

            return $callerMapper === null ? $clientPath : $callerMapper->toRemoteCandidates($clientPath)[0];
        };
    }

    /**
     * The paths a `targetPaths` value names: one string, or a list of them. An absent value
     * is the empty list. A value naming no path is null, because an empty placeholder such as
     * Bazarr's `{{subtitles}}` must be refused as one. {@see LaunchScope} decides what a
     * launch naming no path may do. Each path is read by {@see sentPath()}.
     *
     * @return list<string>|null
     */
    public static function namedPaths(mixed $raw): ?array
    {
        if ($raw === null) {
            return [];
        }
        $named = [];
        foreach (is_array($raw) ? $raw : [$raw] as $item) {
            $path = is_string($item) || is_numeric($item) ? self::sentPath(Cast::toString($item)) : '';
            if ($path !== '' && !in_array($path, $named, true)) {
                $named[] = $path;
            }
        }

        return $named !== [] ? $named : null;
    }

    /**
     * A path as its caller sent it, and '' for a blank one. A name may end in a space, so only
     * space before the path and the line break a script leaves after it are dropped.
     */
    public static function sentPath(string $raw): string
    {
        return PathNormalizer::isBlank($raw) ? '' : rtrim(ltrim($raw), "\r\n");
    }

    /**
     * The first of $paths that is a placeholder its sender left in place, such as Bazarr's
     * `{{subtitles}}` from a command run in a shell, without its quotes. Null when every one
     * is a path. A placeholder names no file, so no path check may read it as one. Its name is
     * one line of at most 64 characters, because the refusal writes it to the log.
     *
     * @param list<string> $paths
     */
    public static function unreplacedPlaceholder(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (preg_match('/^(["\']?)(\{\{[^{}\r\n]{1,64}\}\})\1$/', trim($path), $match) === 1) {
                return $match[2];
            }
        }

        return null;
    }
}

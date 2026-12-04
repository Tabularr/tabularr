<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ConnectionAdapterMustNotBeNamedRule;

/**
 * Pins the rule on a fixture tree, and its allowlist against the real `src/`.
 *
 * The allowlist is a ratchet: each row names a file that still names an adapter class, and a
 * row whose file has no hit left fails here, so the work that retires a site deletes it.
 *
 * @extends RuleTestCase<ConnectionAdapterMustNotBeNamedRule>
 */
final class ConnectionAdapterMustNotBeNamedRuleTest extends RuleTestCase
{
    private const string FIXTURE_ROOT = __DIR__ . '/../../PHPStan/data/connection-adapter-must-not-be-named';
    private const string REPOSITORY_ROOT = __DIR__ . '/../../..';
    private const string DOC = self::REPOSITORY_ROOT . '/docs/CONNECTIONS.md';

    /** @var \Closure(): ConnectionAdapterMustNotBeNamedRule */
    private \Closure $ruleFactory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ruleFactory = static fn(): ConnectionAdapterMustNotBeNamedRule => new ConnectionAdapterMustNotBeNamedRule(
            ['src/Listed/Allowed.php' => ['reason' => 'The fixture allows it.', 'retiredBy' => ['T2']]],
            self::FIXTURE_ROOT,
        );
    }

    protected function getRule(): Rule
    {
        return ($this->ruleFactory)();
    }

    public function testFlagsEveryAdapterClassNamedInAppOutsideTheConnectionsKernelAndAllowlist(): void
    {
        $this->analyse(
            [
                self::FIXTURE_ROOT . '/src/Domain/Caller.php',
                self::FIXTURE_ROOT . '/src/Connections/Plex/Adapter.php',
                self::FIXTURE_ROOT . '/src/Kernel/Wiring.php',
                self::FIXTURE_ROOT . '/src/Listed/Allowed.php',
                self::FIXTURE_ROOT . '/src/Web/Views/template.php',
                self::FIXTURE_ROOT . '/Outside/Script.php',
            ],
            [
                [self::named('App\Connections\Servarr\Updates\ServarrProcessor', 'Servarr'), 10],
                [self::named('App\Connections\Servarr\Models\ServarrContext', 'Servarr'), 11],
                [self::named('App\Connections\Servarr\Models\ServarrTitleRef', 'Servarr'), 11],
                [self::named('App\Connections\Plex\Support\PlexBase', 'Plex'), 14],
                [self::named('App\Connections\Jellyfin\Probes\JellyfinProbe', 'Jellyfin'), 14],
                [self::named('App\Connections\Tdarr\TdarrQueueProbe', 'Tdarr'), 21],
                [self::named('App\Connections\Servarr\Clients\ServarrItemClient', 'Servarr'), 29],
                [self::named('App\Connections\Servarr\Models\ServarrReleaseTarget', 'Servarr'), 7],
            ],
        );
    }

    /** A row whose file no longer names an adapter class is stale, and the work that retired it deletes it. */
    public function testEveryAllowlistedFileStillNamesAnAdapterClass(): void
    {
        $this->ruleFactory = static fn(): ConnectionAdapterMustNotBeNamedRule => new ConnectionAdapterMustNotBeNamedRule(
            [],
            self::REPOSITORY_ROOT,
        );

        $files = [];
        foreach (array_keys(self::allowlist()) as $relative) {
            $path = self::REPOSITORY_ROOT . '/' . $relative;
            self::assertFileExists($path, $relative . ' is allowlisted but does not exist.');
            $files[] = (string) realpath($path);
        }

        $hits = [];
        foreach ($this->gatherAnalyserErrors($files) as $error) {
            if ($error->getIdentifier() === 'connections.adapterNamed') {
                $hits[str_replace('\\', '/', $error->getFilePath())] = true;
            }
        }

        $stale = array_values(array_filter(
            $files,
            static fn(string $file): bool => !isset($hits[str_replace('\\', '/', $file)]),
        ));
        self::assertSame([], $stale, 'These files no longer name an adapter class, so their allowlist rows are stale. Delete them.');
    }

    /** Each row says why in one sentence and names its row in CONNECTIONS.md "What a new type does not get". */
    public function testEveryAllowlistRowGivesAReasonAndItsPerTypeRow(): void
    {
        $doc = (string) file_get_contents(self::DOC);

        $problems = [];
        foreach (self::allowlist() as $file => $row) {
            if (preg_match('/^[A-Z][^\n]+\.$/', $row['reason']) !== 1) {
                $problems[] = $file . ': the reason is one sentence.';
            }
            if ($row['retiredBy'] === []) {
                $problems[] = $file . ': no row of CONNECTIONS.md keeps it.';
            }
            foreach ($row['retiredBy'] as $id) {
                if (preg_match('/^\| ' . preg_quote($id, '/') . ' \|/m', $doc) !== 1) {
                    $problems[] = $file . ': ' . $id . ' is no row of CONNECTIONS.md "What a new type does not get".';
                }
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * The rule's allowlist in its declared shape, which an empty list would otherwise hide.
     *
     * @return array<string, array{reason: string, retiredBy: list<string>}>
     */
    private static function allowlist(): array
    {
        return ConnectionAdapterMustNotBeNamedRule::ALLOWLIST;
    }

    private static function named(string $class, string $adapter): string
    {
        return \sprintf(
            '%s belongs to the %s adapter. Outside App\Connections and App\Kernel, reach an adapter through the port its module registers. See docs/CONNECTIONS.md "The ports".',
            $class,
            $adapter,
        );
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ConnectionTypeMustNotBeSwitchedOnRule;
use Tests\Support\Connections\FakeConnectionModule;

/**
 * Pins the rule on a fixture tree, and its allowlist against the real `src/`.
 *
 * The allowlist is a ratchet: each row names a file that still names a connection type, and
 * a row whose file has no hit left fails here, so a session that retires a site deletes it.
 *
 * @extends RuleTestCase<ConnectionTypeMustNotBeSwitchedOnRule>
 */
final class ConnectionTypeMustNotBeSwitchedOnRuleTest extends RuleTestCase
{
    private const string FIXTURE_ROOT = __DIR__ . '/../../PHPStan/data/connection-type-must-not-be-switched-on';
    private const string REPOSITORY_ROOT = __DIR__ . '/../../..';
    private const string DOC = self::REPOSITORY_ROOT . '/docs/CONNECTIONS.md';

    /** @var \Closure(): ConnectionTypeMustNotBeSwitchedOnRule */
    private \Closure $ruleFactory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ruleFactory = static fn(): ConnectionTypeMustNotBeSwitchedOnRule => new ConnectionTypeMustNotBeSwitchedOnRule(
            ConnectionsDefinitions::MODULES,
            ['src/Listed/Allowed.php' => ['reason' => 'The fixture allows it.', 'retiredBy' => ['T1']]],
            self::FIXTURE_ROOT,
        );
    }

    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        parent::tearDown();
    }

    protected function getRule(): Rule
    {
        return ($this->ruleFactory)();
    }

    public function testFlagsEveryTypeNameInAppOutsideTheAdaptersStepsAndAllowlist(): void
    {
        $this->analyse(
            [
                self::FIXTURE_ROOT . '/src/Domain/Dispatcher.php',
                self::FIXTURE_ROOT . '/src/Domain/NewType.php',
                self::FIXTURE_ROOT . '/src/Connections/Plex/Adapter.php',
                self::FIXTURE_ROOT . '/src/Core/Database/Migration/Steps/V1Fixture.php',
                self::FIXTURE_ROOT . '/src/Listed/Allowed.php',
                self::FIXTURE_ROOT . '/src/Web/Views/template.php',
                self::FIXTURE_ROOT . '/Outside/Script.php',
            ],
            [
                [self::literal('plex'), 17],
                [self::literal('emby'), 17],
                [self::literal('jellyfin'), 17],
                [self::literal('sonarr'), 24],
                [self::literal('radarr'), 29],
                [self::literal('lidarr'), 39],
                [self::literal('tdarr'), 40],
                [self::literal('plex'), 41],
                [self::literal('emby'), 48],
                ['ServarrTypeMeta::forType() reads one media manager type\'s wire facts outside its adapter. Read the type\'s descriptor from ConnectionTypes, or call the port its module registers.', 48],
                [self::literal('plex'), 8],
            ],
        );
    }

    /** The types come from the modules, so a type a new module declares needs no edit to the rule. */
    public function testFlagsATypeThatANewModuleDeclares(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'Fake Server', 8096, null, ScanRequests::Off),
        ];
        $this->ruleFactory = static fn(): ConnectionTypeMustNotBeSwitchedOnRule => new ConnectionTypeMustNotBeSwitchedOnRule(
            [FakeConnectionModule::class],
            [],
            self::FIXTURE_ROOT,
        );

        $this->analyse([self::FIXTURE_ROOT . '/src/Domain/NewType.php'], [[self::literal('fakeserver'), 12]]);
    }

    /** A row whose file no longer names a type is stale, and the session that retired it deletes it. */
    public function testEveryAllowlistedFileStillNamesAType(): void
    {
        $this->ruleFactory = static fn(): ConnectionTypeMustNotBeSwitchedOnRule => new ConnectionTypeMustNotBeSwitchedOnRule(
            ConnectionsDefinitions::MODULES,
            [],
            self::REPOSITORY_ROOT,
        );

        $files = [];
        foreach (array_keys(ConnectionTypeMustNotBeSwitchedOnRule::ALLOWLIST) as $relative) {
            $path = self::REPOSITORY_ROOT . '/' . $relative;
            self::assertFileExists($path, $relative . ' is allowlisted but does not exist.');
            $files[] = (string) realpath($path);
        }

        $hits = [];
        foreach ($this->gatherAnalyserErrors($files) as $error) {
            if ($error->getIdentifier() === 'connections.typeNamed') {
                $hits[str_replace('\\', '/', $error->getFilePath())] = true;
            }
        }

        foreach ($files as $file) {
            self::assertArrayHasKey(
                str_replace('\\', '/', $file),
                $hits,
                $file . ' no longer names a connection type, so its allowlist row is stale. Delete it.',
            );
        }
    }

    /** Each row says why in one sentence and names its row in CONNECTIONS.md "What a new type does not get". */
    public function testEveryAllowlistRowGivesAReasonAndItsPerTypeRow(): void
    {
        $doc = (string) file_get_contents(self::DOC);

        foreach (ConnectionTypeMustNotBeSwitchedOnRule::ALLOWLIST as $file => $row) {
            self::assertMatchesRegularExpression('/^[A-Z][^\n]+\.$/', $row['reason'], $file . ': the reason is one sentence.');
            self::assertNotSame([], $row['retiredBy'], $file . ': no row of CONNECTIONS.md keeps it.');
            foreach ($row['retiredBy'] as $id) {
                self::assertMatchesRegularExpression(
                    '/^\| ' . preg_quote($id, '/') . ' \|/m',
                    $doc,
                    $file . ': ' . $id . ' is no row of CONNECTIONS.md "What a new type does not get".',
                );
            }
        }
    }

    private static function literal(string $type): string
    {
        return \sprintf(
            '"%s" names a connection type outside its adapter. Read the type\'s descriptor from ConnectionTypes, or call the port its module registers. See CODING_STANDARDS.md "One source of truth for Servarr connections".',
            $type,
        );
    }
}

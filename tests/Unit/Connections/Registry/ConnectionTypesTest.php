<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Http\TlsVerificationPolicy;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\SecondFakeConnectionModule;

/**
 * The catalog holds what the installed modules declare, in module order, and refuses a
 * module defect or a read before the install.
 */
final class ConnectionTypesTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        SecondFakeConnectionModule::$descriptors = [];
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    public function testFindReturnsTheDescriptorOfADeclaredTypeAndNullOtherwise(): void
    {
        $plex = ConnectionTypes::find('plex');
        self::assertNotNull($plex);
        self::assertSame('Plex', $plex->label);
        self::assertSame(ConnectionRole::MediaServer, $plex->role);
        self::assertNull(ConnectionTypes::find('Plex'), 'A type is matched exactly, as config.json lowercases it first.');
        self::assertNull(ConnectionTypes::find('sabnzbd'));
        self::assertNull(ConnectionTypes::find(''));
    }

    public function testInstallReplacesTheCatalogAndARoleNoModuleFillsIsEmpty(): void
    {
        ConnectionTypes::install([self::module([self::descriptor('fakeserver', ConnectionRole::MediaServer)])]);

        self::assertSame(['fakeserver'], ConnectionTypes::typesOf(ConnectionRole::MediaServer));
        self::assertSame([], ConnectionTypes::typesOf(ConnectionRole::MediaManager));
        self::assertNull(ConnectionTypes::find('plex'));
    }

    public function testModulesListsTheInstalledModulesInInstallOrder(): void
    {
        self::assertSame(ConnectionsDefinitions::MODULES, ConnectionTypes::modules());

        ConnectionTypes::install([SecondFakeConnectionModule::class, FakeConnectionModule::class]);

        self::assertSame([SecondFakeConnectionModule::class, FakeConnectionModule::class], ConnectionTypes::modules());
    }

    public function testModulesBeforeTheInstallFailsLoudly(): void
    {
        (new \ReflectionProperty(ConnectionTypes::class, 'byType'))->setValue(null, null);

        $this->expectException(\LogicException::class);

        ConnectionTypes::modules();
    }

    /** @return iterable<string, array{string}> */
    public static function malformedTypes(): iterable
    {
        yield 'uppercase' => ['Plex'];
        yield 'empty' => [''];
        yield 'quote' => ["plex'"];
        yield 'leading digit' => ['1plex'];
        yield 'space' => ['plex server'];
    }

    /** A type is inlined into SQL by `ConnectionRole::sqlLiteral()`, so only letters and digits pass. */
    #[DataProvider('malformedTypes')]
    public function testAMalformedTypeIsRefused(string $type): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('which is not lowercase letters and digits');

        ConnectionTypes::install([self::module([self::descriptor($type, ConnectionRole::MediaServer)])]);
    }

    /** @return iterable<string, array{string}> */
    public static function reservedTypes(): iterable
    {
        foreach (ConnectionTypes::RESERVED_TYPES as $type) {
            yield $type => [$type];
        }
    }

    /** A reserved name would share a scan phase or a metadata source with something that is no connection. */
    #[DataProvider('reservedTypes')]
    public function testAReservedTypeIsRefused(string $type): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"' . $type . '", which is a reserved name');

        ConnectionTypes::install([self::module([self::descriptor($type, ConnectionRole::MediaServer)])]);
    }

    /** `all` would give a media server the preset `force-populate-all`, which forces every source. */
    public function testAMediaServerNamedAllIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares the connection type "all", which is a reserved name');

        ConnectionTypes::install([self::module([self::descriptor('all', ConnectionRole::MediaServer)])]);
    }

    public function testATypeTwoModulesDeclareIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The connection type "plex" is declared twice');

        ConnectionTypes::install([
            self::module([self::descriptor('plex', ConnectionRole::MediaServer)]),
            self::secondModule([self::descriptor('plex', ConnectionRole::MediaServer)]),
        ]);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidPorts(): iterable
    {
        yield 'zero' => [0];
        yield 'above the range' => [65536];
    }

    #[DataProvider('invalidPorts')]
    public function testAPortOutsideTheTcpRangeIsRefused(int $port): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('which is not a TCP port');

        ConnectionTypes::install([self::module([self::descriptor('fake', ConnectionRole::MediaServer, $port)])]);
    }

    public function testTheTcpRangeEndsAreAccepted(): void
    {
        ConnectionTypes::install([self::module([
            self::descriptor('low', ConnectionRole::MediaServer, 1),
            self::descriptor('high', ConnectionRole::MediaServer, 65535),
        ])]);

        self::assertSame(['low', 'high'], ConnectionTypes::typesOf(ConnectionRole::MediaServer));
    }

    public function testAMediaServerTableAliasAnotherMediaServerHasIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('the table alias "p"');

        ConnectionTypes::install([self::module([
            new ConnectionTypeDescriptor('first', ConnectionRole::MediaServer, 'First', 8096, null, ScanRequests::Off, tableAlias: 'p'),
            new ConnectionTypeDescriptor('second', ConnectionRole::MediaServer, 'Second', 8096, null, ScanRequests::Off, tableAlias: 'p'),
        ])]);
    }

    /** A type with no table alias uses its own name, so it collides with a type of that alias. */
    public function testATypeWithNoTableAliasTakesItsOwnName(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('gives "second" the table alias "first"');

        ConnectionTypes::install([self::module([
            self::descriptor('first', ConnectionRole::MediaServer),
            new ConnectionTypeDescriptor('second', ConnectionRole::MediaServer, 'Second', 8096, null, ScanRequests::Off, tableAlias: 'first'),
        ])]);
    }

    public function testAMalformedTableAliasIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('which is not lowercase letters and digits');

        ConnectionTypes::install([self::module([
            new ConnectionTypeDescriptor('first', ConnectionRole::MediaServer, 'First', 8096, null, ScanRequests::Off, tableAlias: 'P x'),
        ])]);
    }

    public function testATableAliasOnlyAppliesToAMediaServer(): void
    {
        ConnectionTypes::install([self::module([
            self::descriptor('manager', ConnectionRole::MediaManager),
            new ConnectionTypeDescriptor('server', ConnectionRole::MediaServer, 'Server', 8096, null, ScanRequests::Off, tableAlias: 'manager'),
        ])]);

        self::assertSame(['server'], ConnectionTypes::typesOf(ConnectionRole::MediaServer));
    }

    public function testAMetadataProviderWithoutAFixedBaseUrlIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares the metadata provider "provider" without a fixed base URL');

        ConnectionTypes::install([self::module([
            new ConnectionTypeDescriptor('provider', ConnectionRole::MetadataProvider, 'Provider', 443, null, null),
        ])]);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedFixedBaseUrls(): iterable
    {
        yield 'plain http' => ['http://api.example.org/3'];
        yield 'a trailing slash' => ['https://api.example.org/3/'];
        yield 'a query' => ['https://api.example.org/3?api_key=x'];
        yield 'no host' => ['https:///3'];
    }

    #[DataProvider('malformedFixedBaseUrls')]
    public function testAMalformedFixedBaseUrlIsRefused(string $url): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('which is not an https URL without a query or a trailing slash');

        ConnectionTypes::install([self::module([
            new ConnectionTypeDescriptor('provider', ConnectionRole::MetadataProvider, 'Provider', 443, null, null, fixedBaseUrl: $url),
        ])]);
    }

    public function testAMetadataProviderWithAFixedBaseUrlIsInstalled(): void
    {
        ConnectionTypes::install([self::module([
            new ConnectionTypeDescriptor('provider', ConnectionRole::MetadataProvider, 'Provider', 443, null, null, fixedBaseUrl: 'https://api.themoviedb.org/4'),
        ])]);

        self::assertSame(['provider'], ConnectionTypes::typesOf(ConnectionRole::MetadataProvider));
        self::assertSame('https://api.themoviedb.org/4', ConnectionTypes::find('provider')?->fixedBaseUrl);
    }

    public function testAFixedBaseUrlWhoseCertificateValidationCouldTurnOffIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('whose host is not a service whose certificate is always verified');

        ConnectionTypes::install([self::module([
            new ConnectionTypeDescriptor('provider', ConnectionRole::MetadataProvider, 'Provider', 443, null, null, fixedBaseUrl: 'https://api.example.org/3'),
        ])]);
    }

    public function testEveryInstalledFixedBaseUrlIsAlwaysVerified(): void
    {
        $fixed = 0;
        foreach (ConnectionsDefinitions::MODULES as $module) {
            foreach ($module::descriptors() as $descriptor) {
                if ($descriptor->fixedBaseUrl === null) {
                    continue;
                }
                ++$fixed;
                self::assertTrue(TlsVerificationPolicy::isAlwaysVerified((string) parse_url($descriptor->fixedBaseUrl, PHP_URL_HOST)), $descriptor->fixedBaseUrl);
            }
        }

        self::assertGreaterThanOrEqual(2, $fixed);
    }

    public function testAClassThatIsNotAModuleIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not implement ' . ConnectionModule::class);

        /** @phpstan-ignore argument.type (the refusal of a wrong class is what is tested) */
        ConnectionTypes::install([\stdClass::class]);
    }

    public function testAReadBeforeTheInstallFailsLoudly(): void
    {
        (new \ReflectionProperty(ConnectionTypes::class, 'byType'))->setValue(null, null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('read before ConnectionTypes::install() ran');

        ConnectionTypes::typesOf(ConnectionRole::MediaServer);
    }

    public function testFindBeforeTheInstallFailsLoudlyRatherThanAnsweringUnknown(): void
    {
        (new \ReflectionProperty(ConnectionTypes::class, 'byType'))->setValue(null, null);

        $this->expectException(\LogicException::class);

        ConnectionTypes::find('plex');
    }

    private static function descriptor(string $type, ConnectionRole $role, int $port = 8096): ConnectionTypeDescriptor
    {
        return new ConnectionTypeDescriptor($type, $role, ucfirst($type), $port, null, ScanRequests::Off);
    }

    /**
     * @param list<ConnectionTypeDescriptor> $descriptors
     * @return class-string<ConnectionModule>
     */
    private static function module(array $descriptors): string
    {
        FakeConnectionModule::$descriptors = $descriptors;

        return FakeConnectionModule::class;
    }

    /**
     * @param list<ConnectionTypeDescriptor> $descriptors
     * @return class-string<ConnectionModule>
     */
    private static function secondModule(array $descriptors): string
    {
        SecondFakeConnectionModule::$descriptors = $descriptors;

        return SecondFakeConnectionModule::class;
    }
}

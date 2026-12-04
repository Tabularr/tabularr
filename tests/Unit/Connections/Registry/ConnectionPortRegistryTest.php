<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionPortRegistry;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionRootFoldersRegistry;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTesterRegistry;
use App\Connections\Registry\ConnectionWebIdentity;
use App\Connections\Registry\ConnectionWebIdentityRegistry;
use App\Connections\Registry\RootFolderRequest;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Web\Services\ConnectionRootFolderProbe;
use App\Web\Services\WebUrlIdentityProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture;

/** A port registry answers a type with the service keyed under it, and the probes dispatch through it with no type of their own. */
final class ConnectionPortRegistryTest extends TestCase
{
    public function testATypeIsNormalizedAndAnUnservedTypeHasNoService(): void
    {
        $tester = self::createStub(ConnectionTester::class);
        $registry = new ConnectionTesterRegistry(['fake' => $tester, 'other' => $tester]);

        self::assertSame([$tester, null, ['fake', 'other']], [$registry->forType(' FAKE '), $registry->forType('missing'), $registry->types()]);
    }

    public function testEachServiceIsListedOnceInTheOrderOfItsFirstType(): void
    {
        $first = self::createStub(ConnectionTester::class);
        $second = self::createStub(ConnectionTester::class);
        $registry = new ConnectionTesterRegistry(['a' => $second, 'b' => $first, 'c' => $second]);

        self::assertSame([$second, $first], $registry->services());
        self::assertSame([], (new ConnectionTesterRegistry([]))->services());
    }

    /** @return iterable<string, array{ConnectionPortRegistry<covariant \App\Connections\Registry\ConnectionPort>}> */
    public static function registries(): iterable
    {
        yield 'root folders' => [new ConnectionRootFoldersRegistry([])];
        yield 'web identity' => [new ConnectionWebIdentityRegistry([])];
    }

    /** @param ConnectionPortRegistry<covariant \App\Connections\Registry\ConnectionPort> $registry */
    #[\PHPUnit\Framework\Attributes\DataProvider('registries')]
    public function testAnEmptyRegistryServesNothing(ConnectionPortRegistry $registry): void
    {
        self::assertSame([null, []], [$registry->forType('plex'), $registry->types()]);
    }

    public function testTheProbeReachesTheTesterOfATypeItHasNeverHeardOf(): void
    {
        $tester = $this->createMock(ConnectionTester::class);
        $tester->expects(self::once())->method('test')
            ->with('fakeserver', ['type' => ' FakeServer ', 'address' => 'fake.invalid'], ['timeout' => 1])
            ->willReturn(Result::successWithObject(new \App\Connections\Registry\ConnectionTestPass('Connected to Fake Server.')));
        $probe = new ConnectionProbe(new ConnectionTesterRegistry(['fakeserver' => $tester]), self::createStub(LoggerInterface::class));

        $result = $probe->test(['type' => ' FakeServer ', 'address' => 'fake.invalid'], ['timeout' => 1]);

        self::assertSame(['Connected to Fake Server.', true, false], [$result->getValue()->message, $probe->supports('fakeserver'), $probe->supports('plex')]);
    }

    public function testTheWebIdentityProbeReachesTheCheckOfATypeItHasNeverHeardOf(): void
    {
        $answer = ['verdict' => WebUrlIdentityVerdict::Confirmed, 'message' => 'Answers as Fake Server.'];
        $check = $this->createMock(ConnectionWebIdentity::class);
        $check->expects(self::once())->method('check')->with('fakeserver', 'https://fake.invalid', 'key')->willReturn($answer);

        self::assertSame($answer, (new WebUrlIdentityProbe(new ConnectionWebIdentityRegistry(['fakeserver' => $check])))->check('https://fake.invalid/ ', 'fakeserver', ' key '));
    }

    public function testTheRootFolderProbeReachesTheReaderOfATypeItHasNeverHeardOf(): void
    {
        $roots = Result::successWithArray(['/fake'], 'Read.');
        $reader = $this->createMock(ConnectionRootFolders::class);
        $reader->expects(self::once())->method('request')->with('fakeserver', 'http://fake.invalid', 'key')
            ->willReturn(new RootFolderRequest('http://fake.invalid/roots', [], 'Fake'));
        $reader->expects(self::once())->method('read')->with(['/fake'])->willReturn($roots);
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturn(ConnectionHttpFixture::response('["/fake"]'));
        $connections = self::createStub(ConnectionRegistry::class);
        $connections->method('buildConnectionBaseUrl')->willReturn('http://fake.invalid');
        $probe = new ConnectionRootFolderProbe(
            $connections,
            new ConnectionRootFoldersRegistry(['fakeserver' => $reader]),
            new ConnectionHttp($client, self::createStub(LoggerInterface::class)),
        );

        self::assertSame($roots, $probe->rootsFor(new Connection('fake', 'Fake', 'fakeserver', true, 'fake.invalid', 0, false, '', ' key ', '')));
    }
}

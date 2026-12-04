<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Connections\ConnectionPorts;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Verifies seven diagnostic boundaries with fabricated credentials and no network calls. */
final class CredentialLeakProbeTest extends TestCase
{
    private const string SECRET = 'wo45-fabricated-private-key';
    private const string PASSWORD = 'wo45-fabricated-password';
    private const string BASE_URL = 'https://fixture.invalid';

    public function testCustomFormatTransportErrorRedactsTheLiteralKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Connection refused for ' . self::SECRET)]);
        $result = (new ServarrCustomFormatClient($fixture->http, $fixture->logger))->list($this->context());

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('Connection refused', $result->getMessage());
        $this->assertRedacted($result->getMessage());
    }

    public function testServarrErrorBodyRedactsTheLiteralKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"message":"Rejected key ' . self::SECRET . '"}', 403)]);
        $result = $this->tags($fixture)->createTag($this->context(), 'example');

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('HTTP 403 Rejected key', $result->getMessage());
        $this->assertRedacted($result->getMessage());
    }

    public function testServarrTransportLogRedactsTheLiteralKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Connection refused for ' . self::SECRET)]);
        self::assertSame([], $this->tags($fixture)->getAllTags($this->context()));
        $messages = implode("\n", $fixture->diagnostics());

        self::assertStringContainsString('Connection refused', $messages);
        $this->assertRedacted($messages);
    }

    public function testTagCacheLogsRedactUserinfoWithoutChangingCacheKeys(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1,"label":"example"}]')]);
        $tags = $this->tags($fixture);
        $context = $this->context('https://operator:' . self::PASSWORD . '@fixture.invalid');
        self::assertSame([['id' => 1, 'label' => 'example']], $tags->getAllTags($context));
        self::assertSame([['id' => 1, 'label' => 'example']], $tags->getAllTags($context));
        $tags->invalidate($context);
        self::assertSame([['id' => 1, 'label' => 'example']], $tags->getAllTags($context));
        self::assertCount(2, $fixture->requests);

        $messages = $fixture->diagnostics();
        self::assertCount(6, $messages);
        foreach ($messages as $message) {
            self::assertStringNotContainsString(self::PASSWORD, $message);
            self::assertStringContainsString('https://operator:[redacted]@fixture.invalid', $message);
        }
        self::assertSame('https://operator:' . self::PASSWORD . '@fixture.invalid/api/v3/tag', $fixture->requests[0][1]);
    }

    public function testPlexTransportErrorRedactsTheToken(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Failed request with X-Plex-Token=' . self::SECRET)]);
        $result = (new PlexApiClient($fixture->logger, $fixture->http))->getIdentity(self::BASE_URL, self::SECRET);

        self::assertTrue($result->isRuntimeFailure());
        self::assertStringContainsString('Failed request', $result->getMessage());
        $this->assertRedacted($result->getMessage());
    }

    public function testRootFolderExceptionLogRedactsTheLiteralKeyAndEmbeddedUrl(): void
    {
        $fixture = $this->exceptionFixture();
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn(self::BASE_URL);
        $connection = new Connection('fixture', 'Fixture', 'sonarr', true, 'fixture.invalid', 0, true, '', self::SECRET, '');
        $result = ConnectionPorts::rootFolders($fixture->http, $registry, $fixture->logger)->rootsFor($connection);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Sonarr could not be reached.', $result->getMessage());
        $this->assertRedacted(implode("\n", $fixture->diagnostics()));
    }

    public function testIdentityExceptionLogRedactsTheLiteralKeyAndEmbeddedUrl(): void
    {
        $fixture = $this->exceptionFixture();
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check(self::BASE_URL, 'sonarr', self::SECRET);

        self::assertSame(WebUrlIdentityVerdict::Unknown, $result['verdict']);
        $this->assertRedacted(implode("\n", $fixture->diagnostics()));
    }

    /** Builds a Sonarr context with fabricated credentials. */
    private function context(string $baseUrl = self::BASE_URL): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        return new ServarrContext($meta, '', $baseUrl, self::SECRET, connectionName: 'Fixture');
    }

    /** Builds a tag client over the scripted transport. */
    private function tags(Fixture $fixture): ServarrTagClient
    {
        return new ServarrTagClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
    }

    /** Scripts an exception carrying a literal key and an authenticated URL. */
    private function exceptionFixture(): Fixture
    {
        return new Fixture(self::createStub(HttpClient::class), new RuntimeException(
            'Connection refused for ' . self::SECRET . ' at https://operator:' . self::PASSWORD . '@fixture.invalid/path?apikey=other-fabricated-key&page=2',
        ));
    }

    /** Verifies that a diagnostic retains a placeholder and contains no fabricated secret. */
    private function assertRedacted(string $message): void
    {
        self::assertStringNotContainsString(self::SECRET, $message);
        self::assertStringNotContainsString(self::PASSWORD, $message);
        self::assertStringNotContainsString('other-fabricated-key', $message);
        self::assertStringContainsString('[redacted]', $message);
    }
}

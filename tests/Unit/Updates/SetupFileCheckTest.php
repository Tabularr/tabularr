<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Updates\SetupFileCheck;
use App\Updates\UpdateSigningKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Updates\ThrowawaySigningKey;

/**
 * The tray of a Windows service on an account that is not an administrator checks the downloaded
 * Setup against the signed update feed itself before it starts it, because the file comes from the
 * service's folder and the person's Yes at Windows' prompt gives it administrator rights.
 */
final class SetupFileCheckTest extends TestCase
{
    private const string INSTALLED = '0.2.0.100-beta';

    private const string RELEASE = '0.2.0.200-beta';

    private const string SETUP = 'the checked Setup';

    private ThrowawaySigningKey $key;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = new ThrowawaySigningKey();
        $this->file = tempnam(sys_get_temp_dir(), 'setup-check-');
        file_put_contents($this->file, self::SETUP);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function testTheSetupTheSignedFeedListsForThatVersionPasses(): void
    {
        self::assertNull($this->check($this->feed()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        yield 'another file' => ['file', 'The installer is not the one the update feed lists for 0.2.0.200-beta, so it was not started.'];
        yield 'another version' => ['version', 'The update feed lists 0.2.0.200-beta on the beta channel, not 0.2.0.300-beta, so the installer was not started.'];
        yield 'an older version' => ['older', 'The update feed lists 0.2.0.50-beta on the beta channel, which is not newer than the installed 0.2.0.100-beta, so the installer was not started.'];
        yield 'another key' => ['key', 'The update feed is signed with a key this version does not know, so nothing it says is used.'];
        yield 'no Windows installer' => ['no-windows', 'The update feed lists no Windows installer for 0.2.0.200-beta, so the installer was not started.'];
    }

    #[DataProvider('refusals')]
    public function testAnythingElseIsRefusedWithItsReason(string $case, string $reason): void
    {
        $feed = match ($case) {
            'key'        => ThrowawaySigningKey::feed($this->list(self::RELEASE, hash('sha256', self::SETUP)), '2026-12-19T10:00:00Z', [new ThrowawaySigningKey()]),
            'older'      => $this->feed('0.2.0.50-beta'),
            'no-windows' => ThrowawaySigningKey::feed(['schema' => 1, 'channels' => ['beta' => ['version' => self::RELEASE, 'files' => []]]], '2026-12-19T10:00:00Z', [$this->key]),
            default      => $this->feed(),
        };
        if ($case === 'file') {
            file_put_contents($this->file, 'another file');
        }

        $result = $this->check($feed, $case === 'version' ? '0.2.0.300-beta' : ($case === 'older' ? '0.2.0.50-beta' : self::RELEASE));

        self::assertSame($reason, substr((string) $result, 0, strlen($reason)));
    }

    private function check(string $feed, string $version = self::RELEASE): ?string
    {
        return new SetupFileCheck(new UpdateSigningKeys([$this->key->public]))->check($this->file, $version, 'beta', $feed, self::INSTALLED);
    }

    private function feed(string $version = self::RELEASE): string
    {
        return ThrowawaySigningKey::feed($this->list($version, hash('sha256', self::SETUP)), '2026-12-19T10:00:00Z', [$this->key]);
    }

    /** @return array<string, mixed> */
    private function list(string $version, string $sha256): array
    {
        return ['schema' => 1, 'channels' => ['beta' => ['version' => $version, 'released' => '2026-12-19', 'notes_url' => 'https://example.test/notes', 'files' => [
            'windows' => ['url' => 'https://example.test/Tabularr.' . $version . '.windows-x64-setup.exe', 'sha256' => $sha256, 'size' => strlen(self::SETUP)],
        ]]]];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Config\SettingsRegistry;
use App\Core\Files\PrivateDataFile;
use App\Core\Net\SecretPath;
use App\Web\PlexProvider\PlexProviderKey;
use App\Web\PlexProvider\PlexProviderKeyFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\FullDiskStream;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class PlexProviderKeyFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('plex-provider') . '/runtime/' . PlexProviderKeyFile::FILE_NAME;
    }

    public function testThereIsNoKeyUntilOneIsMadeAndItStaysTheSame(): void
    {
        self::assertNull($this->file()->read());

        $made = $this->made();

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $made->secret);
        self::assertSame($made->secret, $this->made()->secret);
        self::assertSame($made->secret, $this->file()->read()?->secret);
        self::assertSame('/plex-provider/' . $made->secret, $made->path());
    }

    public function testTheFileIsTheAccountsAlone(): void
    {
        $this->made();
        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertFileExists($this->path);

            return;
        }
        self::assertSame(0600, fileperms($this->path) & 0777);
    }

    public function testAReplacedAddressIsAnotherOneWithAnotherNameAndSignsAsBefore(): void
    {
        $before = $this->made();
        $replaced = $this->file()->replace();
        self::assertTrue($replaced->isSuccess(), $replaced->getMessage());
        $after = $replaced->getValue();

        self::assertNotSame($before->secret, $after->secret);
        self::assertNotSame($before->identifier(), $after->identifier(), 'Plex asks the address it first learned for an identifier.');
        self::assertSame([['hash' => SecretPath::hash($before->secret), 'identifier' => $before->identifier()]], $after->replaced);
        self::assertTrue($after->signs('series 1 2026', $before->sign('series 1 2026')), 'A key Plex keeps means the same series.');
        self::assertStringNotContainsString($before->secret, (string) file_get_contents($this->path));
    }

    public function testADiskThatIsFullKeepsTheKey(): void
    {
        FullDiskStream::register();
        $file = new PlexProviderKeyFile(FullDiskStream::PATH, new PrivateDataFile());
        $made = $file->readOrMake();
        self::assertTrue($made->isSuccess(), $made->getMessage());

        FullDiskStream::$full = true;
        self::assertTrue($file->replace()->isFailure());
        self::assertSame($made->getValue()->secret, $file->read()?->secret, 'The page says that the old address still answers.');
        $again = $file->readOrMake();
        self::assertTrue($again->isSuccess(), 'A key that is there is not written again.');
        self::assertSame($made->getValue()->secret, $again->getValue()->secret);
    }

    public function testOnlyTheLastReplacedAddressesAreKept(): void
    {
        $this->made();
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REPLACED_KEPT + 3; $i++) {
            self::assertTrue($this->file()->replace()->isSuccess());
        }

        self::assertCount(SettingsRegistry::PLEX_PROVIDER_REPLACED_KEPT, $this->file()->read()->replaced ?? []);
    }

    public function testAFileThatCannotBeReadIsNoKey(): void
    {
        $this->made();
        foreach (['', '{', '{"secret":"short","signing_key":"' . str_repeat('a', 64) . '"}', '{"secret":"' . str_repeat('a', 43) . '"}'] as $text) {
            file_put_contents($this->path, $text);

            self::assertNull($this->file()->read(), $text);
        }
    }

    public function testTheIdentifierSaysNothingOfTheSecret(): void
    {
        $key = $this->made();

        self::assertStringStartsWith(PlexProviderKey::IDENTIFIER_PREFIX, $key->identifier());
        self::assertSame(1, preg_match('/\.[0-9a-f]{12}\z/', $key->identifier()));
        self::assertStringNotContainsString($key->secret, print_r($key, true));
    }

    private function made(): PlexProviderKey
    {
        $made = $this->file()->readOrMake();
        self::assertTrue($made->isSuccess(), $made->getMessage());

        return $made->getValue();
    }

    private function file(): PlexProviderKeyFile
    {
        return new PlexProviderKeyFile($this->path, new PrivateDataFile());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\CommonPasswords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The shipped list of common passwords: the file every package carries, and a match that is
 * the whole line with capitals folded.
 */
final class CommonPasswordsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The SHA-256 of `Top304Thousand-probable-v2.txt` as Probable-Wordlists publishes it. */
    private const string PUBLISHED_SHA256 = '0c6d3eec0406f02a47f3b32ded1548db9d02440d6243b216bd952724bbec6af7';

    public function testTheShippedListIsThePublishedFileUnchanged(): void
    {
        self::assertSame(self::PUBLISHED_SHA256, hash_file('sha256', CommonPasswords::LIST_FILE));
        self::assertSame(303872, substr_count((string) file_get_contents(CommonPasswords::LIST_FILE), "\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function listedPasswords(): iterable
    {
        yield 'the first line' => ['123456'];
        yield 'a common one of eight letters' => ['password'];
        yield 'another case of a listed word' => ['Password1'];
        yield 'the last line' => ['*123456*'];
    }

    /** @return iterable<string, array{string}> */
    public static function listedPasswordsInOtherCapitals(): iterable
    {
        yield 'all capitals' => ['PASSWORD123'];
        yield 'all capitals of another line' => ['ILOVEYOU1'];
        yield 'mixed capitals' => ['SuNsHiNe'];
        yield 'a keyboard row in capitals' => ['QWERTY'];
    }

    /** A listed password in other capitals is found, so `PASSWORD123` is refused as `password123` is. */
    #[DataProvider('listedPasswordsInOtherCapitals')]
    public function testAListedPasswordInOtherCapitalsIsFound(string $password): void
    {
        $result = (new CommonPasswords())->contains($password);

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    public function testACapitalOnTheListMatchesItsLowerCaseSpelling(): void
    {
        $result = (new CommonPasswords($this->writeList("first\nMiXeD-Line\nlast")))->contains('mixed-line');

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    #[DataProvider('listedPasswords')]
    public function testAListedPasswordIsFound(string $password): void
    {
        $result = (new CommonPasswords())->contains($password);

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    /** @return iterable<string, array{string}> */
    public static function unlistedPasswords(): iterable
    {
        yield 'a passphrase' => ['correct horse battery'];
        yield 'a listed word in full-width letters' => ['Ｐａｓｓｗｏｒｄ１'];
        yield 'a listed word with an accented letter' => ['pässword1'];
        yield 'a listed word with a trailing space' => ['sunshine '];
        yield 'part of a line' => ['unshin'];
        yield 'two listed lines joined by a line break' => ["password\n123456789"];
        yield 'nothing' => [''];
    }

    #[DataProvider('unlistedPasswords')]
    public function testAPasswordNotOnTheListIsNotFound(string $password): void
    {
        $result = (new CommonPasswords())->contains($password);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
    }

    public function testAListThatCannotBeReadIsAFailureThatSaysToReinstall(): void
    {
        foreach ([$this->createTemporaryDirectory('common-passwords') . '/missing.txt', $this->writeList('')] as $listFile) {
            $result = (new CommonPasswords($listFile))->contains('correct horse battery');

            self::assertTrue($result->isFileSystemFailure());
            self::assertStringContainsString('Reinstall Tabularr', $result->getMessage());
        }
    }

    public function testAListWithoutAFinalLineBreakStillMatchesItsLastLine(): void
    {
        $result = (new CommonPasswords($this->writeList("first\nlast-one")))->contains('last-one');

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    private function writeList(string $content): string
    {
        $path = $this->createTemporaryFile('common-passwords', 'list.txt');
        file_put_contents($path, $content);

        return $path;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Backup\SettingsBundle\SettingsBundleCipher;
use PHPUnit\Framework\TestCase;

/**
 * The sealed settings file: a round trip, the two refusals a person reads, and the header
 * fields bound to the ciphertext.
 */
final class SettingsBundleCipherTest extends TestCase
{
    private const string PASSWORD = 'correct horse battery';
    private const string PLAINTEXT = '{"version":10,"secrets":{"api_key":"abc123"}}';

    public function testTheRightPasswordOpensWhatWasSealed(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);

        $opened = $cipher->open($sealed, self::PASSWORD);

        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        self::assertSame(self::PLAINTEXT, $opened->getValue());
        self::assertTrue(SettingsBundleCipher::isSealed($sealed));
        self::assertFalse(SettingsBundleCipher::isSealed(['version' => 10, 'settings' => []]));
    }

    public function testTheFileHoldsNoPlaintextAndNamesItsConstruction(): void
    {
        $sealed = $this->seal(new SettingsBundleCipher());
        $json = json_encode($sealed, JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('abc123', $json);
        self::assertStringNotContainsString('secrets', $json);
        self::assertSame(11, $sealed['version']);
        $header = $sealed[SettingsBundleCipher::ENVELOPE_KEY];
        self::assertIsArray($header);
        self::assertSame('aes-256-gcm', $header['cipher']);
        self::assertSame('pbkdf2-sha256', $header['kdf']);
        self::assertSame(SettingsBundleCipher::ITERATIONS, $header['iterations']);
    }

    public function testTwoSealsOfOneFileDiffer(): void
    {
        $cipher = new SettingsBundleCipher();

        self::assertNotSame($this->seal($cipher)['ciphertext'], $this->seal($cipher)['ciphertext']);
    }

    public function testAWrongPasswordIsRefusedPlainly(): void
    {
        $cipher = new SettingsBundleCipher();

        $opened = $cipher->open($this->seal($cipher), 'wrong horse battery');

        self::assertTrue($opened->isFailure());
        self::assertSame('The password is wrong. Nothing was imported.', $opened->getMessage());
    }

    public function testAMissingPasswordAsksForOne(): void
    {
        $cipher = new SettingsBundleCipher();

        self::assertSame(
            'This file is encrypted. Enter the password it was exported with.',
            $cipher->open($this->seal($cipher), '')->getMessage(),
        );
    }

    public function testAChangedCiphertextIsRefusedAsTampered(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);
        self::assertIsString($sealed['ciphertext']);
        $bytes = (string) base64_decode($sealed['ciphertext'], true);
        $bytes[0] = chr(ord($bytes[0]) ^ 1);
        $sealed['ciphertext'] = base64_encode($bytes);

        $opened = $cipher->open($sealed, self::PASSWORD);

        self::assertTrue($opened->isFailure());
        self::assertStringContainsString('changed after it was exported', $opened->getMessage());
    }

    public function testAChangedVersionOrDateFailsTheOpen(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);
        $sealed['version'] = 10;

        self::assertStringContainsString('changed after it was exported', $cipher->open($sealed, self::PASSWORD)->getMessage());
    }

    public function testTheExportDateIsInTheHeaderAndBoundToTheCiphertext(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);
        $header = $sealed[SettingsBundleCipher::ENVELOPE_KEY];
        self::assertIsArray($header);
        self::assertArrayNotHasKey('exported_at', $sealed);
        self::assertSame($header['exported_at'], SettingsBundleCipher::exportedAt($sealed));
        self::assertSame($header['exported_at'], SettingsBundleCipher::exportedAt(['exported_at' => '1999-01-01T00:00:00+00:00'] + $sealed));
        self::assertSame('2026-01-02T03:04:05+00:00', SettingsBundleCipher::exportedAt(['exported_at' => '2026-01-02T03:04:05+00:00']));

        $header['exported_at'] = '1999-01-01T00:00:00+00:00';
        $sealed[SettingsBundleCipher::ENVELOPE_KEY] = $header;

        self::assertStringContainsString('changed after it was exported', $cipher->open($sealed, self::PASSWORD)->getMessage());
    }

    /** A header field the reader does not know is still bound, so adding one fails the open. */
    public function testAnAddedHeaderFieldFailsTheOpen(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);
        $header = $sealed[SettingsBundleCipher::ENVELOPE_KEY];
        self::assertIsArray($header);
        $header['note'] = 'added';
        $sealed[SettingsBundleCipher::ENVELOPE_KEY] = $header;

        self::assertStringContainsString('changed after it was exported', $cipher->open($sealed, self::PASSWORD)->getMessage());
    }

    public function testAChangedTagIsRefusedAsTampered(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);
        $header = $sealed[SettingsBundleCipher::ENVELOPE_KEY];
        self::assertIsArray($header);
        $header['tag'] = base64_encode(str_repeat("\0", 16));
        $sealed[SettingsBundleCipher::ENVELOPE_KEY] = $header;

        self::assertStringContainsString('changed after it was exported', $cipher->open($sealed, self::PASSWORD)->getMessage());
    }

    public function testAHeaderAskingForTooManyRoundsIsNotRun(): void
    {
        $cipher = new SettingsBundleCipher();
        $sealed = $this->seal($cipher);
        $header = $sealed[SettingsBundleCipher::ENVELOPE_KEY];
        self::assertIsArray($header);
        $header['iterations'] = 2_000_000_000;
        $sealed[SettingsBundleCipher::ENVELOPE_KEY] = $header;

        $started = hrtime(true);
        $opened = $cipher->open($sealed, self::PASSWORD);

        self::assertStringContainsString('cannot open', $opened->getMessage());
        self::assertLessThan(1_000_000_000, hrtime(true) - $started);
    }

    public function testAPasswordUnderTwelveCharactersSealsNothing(): void
    {
        foreach (['short', 'aaaaaaaa', 'elevenchars'] as $password) {
            $sealed = (new SettingsBundleCipher())->seal(self::PLAINTEXT, $password, 11);

            self::assertTrue($sealed->isFailure(), $password);
            self::assertSame('The password needs at least 12 characters.', $sealed->getMessage());
        }
    }

    public function testTwelveCharactersCountedAsCharactersSeal(): void
    {
        $cipher = new SettingsBundleCipher();

        self::assertTrue($cipher->seal(self::PLAINTEXT, 'twelve chars', 11)->isSuccess());
        self::assertTrue($cipher->seal(self::PLAINTEXT, str_repeat('é', 12), 11)->isSuccess());
        self::assertTrue($cipher->seal(self::PLAINTEXT, str_repeat('é', 11), 11)->isFailure());
    }

    public function testTheExportDialogAsksForTheSameMinimum(): void
    {
        $script = file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/settings-bundle.js');
        self::assertIsString($script);

        self::assertStringContainsString('const PASSWORD_MIN_LENGTH = ' . SettingsBundleCipher::PASSWORD_MIN_LENGTH . ';', $script);
    }

    /** The fixture was sealed with the 8-character password `eight ch` while 8 was the minimum. */
    public function testAFileSealedWithAShorterPasswordStillOpens(): void
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/SettingsBundle/sealed-with-an-8-character-password.json');
        self::assertIsString($json);
        /** @var array<string, mixed> $sealed */
        $sealed = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $opened = (new SettingsBundleCipher())->open($sealed, 'eight ch');

        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        self::assertSame('{"version":10,"settings":{"fixture":"sealed under the 8 character rule"}}', $opened->getValue());
    }

    /** @return array<string, mixed> */
    private function seal(SettingsBundleCipher $cipher): array
    {
        $sealed = $cipher->seal(self::PLAINTEXT, self::PASSWORD, 11);
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(json_encode($sealed->getValue(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\SettingsRegistry;
use App\Web\Security\CommonPasswords;
use App\Web\Security\PasswordHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Password hashing, verification, and the two rules that are easy to get subtly wrong:
 * the unknown-user timing path and bcrypt's 72-byte ceiling.
 */
final class PasswordHasherTest extends TestCase
{
    private PasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new PasswordHasher(new CommonPasswords());
    }

    public function testHashVerifiesAgainstItsOwnPlaintext(): void
    {
        $hash = $this->hasher->hash('correct horse battery');

        self::assertTrue($this->hasher->verify('correct horse battery', $hash));
        self::assertFalse($this->hasher->verify('wrong horse battery', $hash));
    }

    public function testHashesAreSaltedSoTwoRunsDiffer(): void
    {
        $a = $this->hasher->hash('same password');
        $b = $this->hasher->hash('same password');

        self::assertNotSame($a, $b, 'Equal hashes for equal passwords would mean no salt.');
        self::assertTrue($this->hasher->verify('same password', $a));
        self::assertTrue($this->hasher->verify('same password', $b));
    }

    public function testAnEmptyStoredHashNeverVerifies(): void
    {
        self::assertFalse($this->hasher->verify('anything', ''));
        self::assertFalse($this->hasher->verify('', ''));
    }

    /**
     * The dummy must be a *real* bcrypt hash, not a hash-shaped placeholder.
     * `password_verify()` against a malformed string returns in microseconds where a
     * genuine one costs ~150 ms, and that gap is a username oracle readable off a
     * stopwatch. Asserting the cost directly is flaky on shared CI, so this pins the
     * property that produces it: the call must do real work, i.e. take materially
     * longer than a malformed-hash rejection.
     */
    public function testTheUnknownUserPathDoesRealHashingWork(): void
    {
        $malformedStart = hrtime(true);
        password_verify('probe', 'not-a-real-hash');
        $malformedNs = hrtime(true) - $malformedStart;

        $dummyStart = hrtime(true);
        $result = $this->hasher->verifyAgainstDummy('probe');
        $dummyNs = hrtime(true) - $dummyStart;

        self::assertFalse($result, 'The dummy hash must never verify.');
        self::assertGreaterThan(
            $malformedNs * 10,
            $dummyNs,
            'verifyAgainstDummy() returned almost instantly, so DUMMY_HASH is not a valid bcrypt '
            . 'hash — an unknown username would be distinguishable from a wrong password by timing.',
        );
    }

    public function testNeedsRehashIsFalseForACurrentHash(): void
    {
        self::assertFalse($this->hasher->needsRehash($this->hasher->hash('fresh password')));
    }

    /** A hash from an older/weaker cost must be flagged for transparent upgrade. */
    public function testNeedsRehashIsTrueForAWeakerCost(): void
    {
        $weak = password_hash('old password', PASSWORD_BCRYPT, ['cost' => 4]);

        self::assertTrue($this->hasher->needsRehash($weak));
        self::assertTrue($this->hasher->verify('old password', $weak), 'The old hash must still authenticate.');
    }

    public function testTooShortIsRejected(): void
    {
        $result = $this->hasher->validate(str_repeat('a', SettingsRegistry::PASSWORD_MIN_LENGTH - 1));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('at least', $result->getMessage());
    }

    public function testMinimumLengthIsAccepted(): void
    {
        self::assertTrue($this->hasher->validate(self::unlisted(SettingsRegistry::PASSWORD_MIN_LENGTH))->isSuccess());
    }

    /**
     * The boundary that matters: bcrypt silently ignores bytes past 72, so a 73-byte
     * password would authenticate on its first 72 and the extra characters would be
     * security theater. Rejected, not truncated.
     */
    public function testTheBcryptCeilingIsEnforcedExactly(): void
    {
        $atLimit = self::unlisted(SettingsRegistry::PASSWORD_MAX_BYTES);
        $overLimit = self::unlisted(SettingsRegistry::PASSWORD_MAX_BYTES + 1);

        self::assertTrue($this->hasher->validate($atLimit)->isSuccess(), '72 bytes must be allowed.');
        self::assertTrue($this->hasher->validate($overLimit)->isFailure(), '73 bytes must be refused.');
    }

    /**
     * The limit is in BYTES, not characters. A multi-byte passphrase hits it sooner,
     * and measuring in characters would let a 72-character UTF-8 password through to
     * be silently truncated mid-sequence.
     */
    public function testTheCeilingIsCountedInBytesNotCharacters(): void
    {
        // 30 × 3-byte characters = 90 bytes, but only 30 characters.
        $multibyte = str_repeat('あ', 30);

        self::assertSame(90, strlen($multibyte));
        self::assertTrue($this->hasher->validate($multibyte)->isFailure());
    }
    /**
     * The refusal is shown to the person typing the password, so it has to name the
     * limit AND say why. "too long" with no number is a form that cannot be satisfied
     * by anyone who does not already know bcrypt's ceiling.
     *
     * Kills `PasswordHasher.php:94:Concat` and both `:94:ConcatOperandRemoval` mutants.
     */
    public function testTheOverLengthRefusalNamesTheLimitAndTheReason(): void
    {
        $message = $this->hasher->validate(str_repeat('a', SettingsRegistry::PASSWORD_MAX_BYTES + 1))->getMessage();

        self::assertStringStartsWith(
            sprintf('Password must be %d bytes or fewer', SettingsRegistry::PASSWORD_MAX_BYTES),
            $message,
        );
        self::assertStringEndsWith('An accented letter takes two bytes.', $message);
    }

    /** @return iterable<string, array{string}> */
    public static function commonPasswords(): iterable
    {
        yield 'eight letters' => ['password'];
        yield 'a run of one letter' => ['aaaaaaaa'];
        yield 'digits' => ['123456789'];
        yield 'a word with a capital and a digit' => ['Password1'];
        yield 'a listed password in capitals' => ['PASSWORD123'];
        yield 'a listed password in mixed capitals' => ['SuNsHiNe'];
    }

    /** A new password on the shipped list is refused with the sentence that says why. */
    #[DataProvider('commonPasswords')]
    public function testACommonPasswordIsRefusedWithTheReason(string $password): void
    {
        $result = $this->hasher->validate($password);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(PasswordHasher::COMMON_PASSWORD, $result->getMessage());
    }

    public function testAPasswordNotOnTheListIsAccepted(): void
    {
        self::assertTrue($this->hasher->validate('correct horse battery')->isSuccess());
        self::assertTrue($this->hasher->validate('Ｐａｓｓｗｏｒｄ１')->isSuccess(), 'full-width letters are not folded');
    }

    /** A list that cannot be read refuses the password rather than letting it through unchecked. */
    public function testAnUnreadableListRefusesTheNewPassword(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords(sys_get_temp_dir() . '/no-such-common-passwords.txt'));
        $result = $hasher->validate('correct horse battery');

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('Reinstall Tabularr', $result->getMessage());
    }

    /** A password of `$length` bytes that is not on the list. */
    private static function unlisted(int $length): string
    {
        return substr(str_repeat('Kp4#vZ', intdiv($length, 6) + 1), 0, $length);
    }
}

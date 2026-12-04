<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\SessionDataDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reader {@see \App\Tasks\Housekeeping\SessionFileSweeper} judges each session file
 * with. It has to read what PHP writes, and refuse what it cannot read rather than guess.
 */
final class SessionDataDecoderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The file PHP itself writes, read back. Hand-written fixtures prove only what their
     * author believed the format to be.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testItReadsTheFilePhpWrites(): void
    {
        $directory = $this->createTemporaryDirectory('sessiondecode');
        ini_set('session.serialize_handler', 'php');
        ini_set('session.use_cookies', '0');
        session_save_path($directory);
        self::assertTrue(session_start());

        $written = [
            '_csrf_token'      => bin2hex(random_bytes(32)),
            '_auth_user_id'    => 1,
            '_auth_expires_at' => 1_798_000_000,
            'flag'             => true,
            'off'              => false,
            'nothing'          => null,
            'ratio'            => 0.1,
            'huge'             => 1.0E+25,
            'negative'         => -42,
            'text'             => "pipe | semicolon ; quote \" brace } and caf\u{e9}",
            'nested'           => ['a' => [1, 2, ['deep' => 'x']], 7 => 'seven', '' => 'empty key'],
            'empty'            => [],
        ];
        $_SESSION = $written;
        $id = session_id();
        session_write_close();

        $data = file_get_contents($directory . '/sess_' . $id);
        self::assertIsString($data);

        $decoded = SessionDataDecoder::decode($data);

        self::assertTrue($decoded->isSuccess(), $decoded->getMessage());
        self::assertSame($written, $decoded->getValue());
    }

    public function testAnEmptyFileIsAnEmptySession(): void
    {
        $decoded = SessionDataDecoder::decode('');

        self::assertTrue($decoded->isSuccess());
        self::assertSame([], $decoded->getValue());
    }

    public function testInfinityAndNanAreRead(): void
    {
        $decoded = SessionDataDecoder::decode('a|d:INF;b|d:-INF;c|d:NAN;');

        self::assertTrue($decoded->isSuccess());
        $values = $decoded->getValue();
        self::assertSame(INF, $values['a']);
        self::assertSame(-INF, $values['b']);
        self::assertIsFloat($values['c']);
        self::assertNan($values['c']);
    }

    #[DataProvider('unreadable')]
    public function testDataItCannotReadIsRefused(string $data): void
    {
        self::assertTrue(SessionDataDecoder::decode($data)->isFailure());
    }

    /** @return array<string, array{string}> */
    public static function unreadable(): array
    {
        return [
            'not session data'            => ['x'],
            'no value after the name'     => ['_csrf_token|'],
            'no name'                     => ['|i:1;'],
            'truncated string'            => ['a|s:10:"short";'],
            'string length past the end'  => ['a|s:3:"ab'],
            'string without its quote'    => ['a|s:2:"ab;'],
            'length shorter than the text' => ['a|s:1:"ab";b|i:1;'],
            'missing semicolon'           => ['a|i:1'],
            'array missing its brace'     => ['a|a:1:{i:0;i:1;'],
            'array with too few items'    => ['a|a:2:{i:0;i:1;}'],
            'array with a float key'      => ['a|a:1:{d:1.5;i:1;}'],
            'an object'                   => ['a|O:8:"stdClass":0:{}'],
            'a reference'                 => ['a|i:1;b|R:1;'],
            'an integer too large'        => ['a|i:99999999999999999999;'],
            'unknown token'               => ['a|z:1;'],
            'nesting past the depth cap'  => ['a|' . str_repeat('a:1:{i:0;', 40) . 'i:1;' . str_repeat('}', 40)],
        ];
    }
}

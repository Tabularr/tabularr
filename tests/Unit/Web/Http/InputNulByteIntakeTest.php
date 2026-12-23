<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Holds every place a path or a file name enters Tabularr from outside to the check of a NUL byte,
 * as docs/PATHS.md "Names with a NUL byte" lists them, so a new endpoint, import, or connection
 * cannot take one in around the check.
 *
 * A request enters only through `Request`, which sweeps its query, its body, and its route, so the
 * first case fails on any other reader of PHP's request input. The JSON inside a request is held
 * to `RequestJson` by `RequestInputMustUseRequestJsonRule`, and a connection's paths to
 * `PathMapper` by `PathMapperRefusalLogTest`. The second case fails when one of the places that
 * take text in from outside stops sweeping it. A rule cannot find a new intake of a file or of a
 * program's answer, because its decode looks like the read of a stored value, so a developer who
 * adds one reads CODING_STANDARDS "Paths" and adds it to {@see INTAKES}.
 */
final class InputNulByteIntakeTest extends TestCase
{
    /** PHP's request input, which only {@see self::READERS} read. */
    private const array REQUEST_INPUT = ['$_GET', '$_POST', '$_REQUEST', '$_FILES', '$_COOKIE', "'php://input'", 'getallheaders'];

    /**
     * The files that read PHP's request input, by their path under the repository, with what each
     * reads and why that is safe.
     *
     * @var array<string, array{list<string>, string}>
     */
    private const array READERS = [
        'src/Web/Http/Request.php' => [['$_GET', '$_POST', "'php://input'", 'getallheaders'], 'It takes every request in and sweeps it.'],
        'src/Web/Controllers/UploadController.php' => [["'php://input'"], 'It streams an upload chunk\'s bytes into a file whose name came through Request.'],
        'src/Web/Controllers/ReceivedSubtitleController.php' => [["'php://input'"], 'It streams a subtitle chunk\'s bytes into a file whose name came through Request.'],
        'src/Web/Api/HeldCalls/HeldCallGate.php' => [['$_POST', "'php://input'", 'getallheaders'], 'It keeps a call as it arrived, and HeldCallsDuty takes it up through Request, which sweeps it then.'],
        'src/Web/WebKernel.php' => [['$_COOKIE'], 'It reads the session id, which names no file.'],
    ];

    /**
     * The places that take text in from outside, each with the call that sweeps it.
     *
     * @var array<string, string>
     */
    private const array INTAKES = [
        'src/Web/Http/Request.php' => 'NulByteSweep::of(',
        'src/Web/Http/RequestBody.php' => 'NulByteSweep::of(',
        'src/Core/Http/RequestJson.php' => 'NulByteSweep::of(',
        'src/Config/Model/PathMapper.php' => 'PathNormalizer::refuseNulByte(',
        'src/Config/Loading/ConfigDocumentLoader.php' => 'NulByteSweep::of(',
        'src/Config/Cli/TaskOptionArgParser.php' => 'NulByteSweep::of(',
        'src/MediaTable/OnlinePresets/OnlinePresetClient.php' => 'NulByteSweep::of(',
        'src/Backup/SettingsBundle/SettingsBundleService.php' => 'RequestJson::decodeValue($opened->getValue()',
    ];

    /**
     * The files that keep a text with a NUL byte in request JSON, because they refuse it
     * themselves, each with that refusal.
     *
     * @var array<string, string>
     */
    private const array KEEPERS = [
        'src/Library/Rename/RenameEditList.php' => 'RenameEdit refuses an insert with the byte, with the sentence rename-edits.js gives too.',
    ];

    public function testOnlyTheListedFilesKeepANulByteInRequestJson(): void
    {
        $root = dirname(__DIR__, 4);
        $found = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($file->getExtension() === 'php' && !isset(self::KEEPERS[$relative]) && str_contains((string) file_get_contents($file->getPathname()), 'keepNulBytes: true')) {
                $found[] = $relative;
            }
        }

        self::assertSame([], $found, 'These keep a text with a NUL byte in request JSON. Leave it out, or refuse it with a reason of your own and list the file here.');
    }

    public function testOnlyTheListedFilesReadPhpsRequestInput(): void
    {
        $root = dirname(__DIR__, 4);
        $found = [];
        foreach (['src', 'web', 'bin'] as $folder) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, RecursiveDirectoryIterator::SKIP_DOTS));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                foreach (self::readsOf((string) file_get_contents($file->getPathname())) as $input) {
                    if (!in_array($input, self::READERS[$relative][0] ?? [], true)) {
                        $found[] = $relative . ' reads ' . $input;
                    }
                }
            }
        }

        self::assertSame([], $found, 'These read PHP\'s request input around Request, which sweeps out a text with a NUL byte. Read the request through Request.');
    }

    public function testEveryListedReaderStillReadsWhatItIsListedFor(): void
    {
        $root = dirname(__DIR__, 4) . '/';
        foreach (self::READERS as $relative => [$inputs]) {
            self::assertSame($inputs, array_values(array_intersect($inputs, self::readsOf((string) file_get_contents($root . $relative)))), $relative . ' no longer reads all it is listed for, so its entry is out of date.');
        }
    }

    public function testEveryPlaceThatTakesTextInFromOutsideChecksItForANulByte(): void
    {
        $root = dirname(__DIR__, 4) . '/';
        foreach (self::INTAKES as $relative => $check) {
            self::assertFileExists($root . $relative);
            self::assertStringContainsString($check, (string) file_get_contents($root . $relative), $relative . ' takes text in from outside and no longer checks it for a NUL byte.');
        }
    }

    /**
     * The request inputs a file's code names, read from its tokens, so a comment or a docblock
     * that names one does not count.
     *
     * @return list<string>
     */
    private static function readsOf(string $source): array
    {
        $reads = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_VARIABLE, T_CONSTANT_ENCAPSED_STRING, T_STRING], true) && in_array($token[1], self::REQUEST_INPUT, true)) {
                $reads[$token[1]] = true;
            }
        }

        return array_keys($reads);
    }
}

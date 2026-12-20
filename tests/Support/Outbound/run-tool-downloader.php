<?php

declare(strict_types=1);

/**
 * Runs {@see App\Tools\Provisioning\CurlToolDownloader} once in a process of its own, because the
 * certificate authorities cURL trusts are set only as PHP starts, with `-d curl.cainfo=`.
 *
 * Arguments: the URL, the pinned size, and the file. It prints one line of JSON with the result and
 * the figures of the progress.
 */

require __DIR__ . '/../../../vendor/autoload.php';

$figures = [];
$result  = (new App\Tools\Provisioning\CurlToolDownloader(new Tests\Support\Logging\SpyLogger()))->download(
    new App\Tools\Provisioning\ToolDownload(
        package: App\Tools\Provisioning\ToolPackage::SpeechLanguageModel,
        version: '1.0',
        url: $argv[1],
        sha256: str_repeat('0', 64),
        bytes: (int) $argv[2],
        stripPrefix: '',
        executables: [],
    ),
    $argv[3],
    static function (int $received, int $_expected) use (&$figures): void {
        $figures[] = $received;
    },
);
echo json_encode([
    'success'   => $result->isSuccess(),
    'continued' => $result->isSuccess() && $result->getValue() === true,
    'message'   => $result->getMessage(),
    'first'     => $figures[0] ?? null,
    'last'      => $figures === [] ? null : $figures[array_key_last($figures)],
], JSON_THROW_ON_ERROR);

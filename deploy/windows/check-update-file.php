<?php

declare(strict_types=1);

/**
 * Checks a downloaded Windows Setup against the signed update feed before the tray starts it.
 *
 * The tray of a Windows service whose account is not an administrator runs this as the signed-in
 * person, with the bundled php.exe and no php.ini, because the person cannot read the one in the
 * data root, which the service's account could also change. It takes the Setup, the version, the
 * channel, the feed's address, and the certificate list to check the feed's host with. It reads
 * the feed itself, over HTTPS with the certificate checked, and App\Updates\SetupFileCheck says
 * whether the file is the Windows installer the feed lists for that version.
 *
 * It prints one sentence. Exit 0 means the file passed, 1 that it did not, and 2 that the feed
 * could not be read. It lives beside the other Windows scripts rather than in bin/, because it is
 * no process of the app and writes no log of its own.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Core\AppVersion;
use App\Updates\SetupFileCheck;
use App\Updates\UpdateSigningKeys;

$arguments = [];
$rawArguments = $GLOBALS['argv'] ?? [];
foreach (is_array($rawArguments) ? $rawArguments : [] as $argument) {
    if (is_string($argument) && $argument !== '') {
        $arguments[] = $argument;
    }
}
if (count($arguments) !== 6 || preg_match('~^https://~i', $arguments[4]) !== 1) {
    fwrite(STDOUT, "The check needs the installer, its version, the channel, the update feed's https:// address, and the certificate list.\n");
    exit(2);
}
[$file, $version, $channel, $feedUrl, $certificates] = array_slice($arguments, 1);

// The feed is at most 1 MB, as the app reads it, and the transfer stops there.
$limit = 1_048_576;
$tooLarge = false;
$curl = curl_init($feedUrl);
curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
    CURLOPT_PROTOCOLS_STR => 'https', CURLOPT_REDIR_PROTOCOLS_STR => 'https',
    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CAINFO => $certificates,
    CURLOPT_FAILONERROR => true, CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_TIMEOUT => 120,
    CURLOPT_USERAGENT => 'Tabularr-Tray', CURLOPT_NOPROGRESS => false,
    CURLOPT_XFERINFOFUNCTION => static function ($curl, int $total, int $received) use ($limit, &$tooLarge): int {
        $tooLarge = $received > $limit;

        return $tooLarge ? 1 : 0;
    },
]);
$document = curl_exec($curl);
if (!is_string($document)) {
    fwrite(STDOUT, 'The update feed could not be read: ' . ($tooLarge ? 'it is larger than 1 MB.' : curl_error($curl) . '.') . "\n");
    exit(2);
}

$reason = new SetupFileCheck(UpdateSigningKeys::fromFile())->check($file, $version, $channel, $document, AppVersion::full());
fwrite(STDOUT, ($reason ?? "The installer is the one the signed update feed lists for {$version}.") . "\n");
exit($reason === null ? 0 : 1);

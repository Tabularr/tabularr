<?php

declare(strict_types=1);

/**
 * Answers a web request's questions about paths on one share, so the request never makes a
 * call that a silent share would hold.
 *
 *     php -n bin/disk-answer.php [share root] [seconds to wait for it] [seconds to wait for questions]
 *
 * It first writes `{"ready":true}`, before it touches the share, so the parent can tell a slow
 * start from a silent share. The questions arrive on stdin as one JSON line per batch, each question `[question, path,
 * limit]` as {@see \App\Core\Files\DiskOps} names them. For each batch the child prints one
 * JSON line per answer as it gets it, `{"i": index, "v": answer}`. A path and a string answer travel
 * base64 encoded so a name that is not UTF-8 survives. It then prints a `done` line and waits for the
 * next batch. The parent stops listening once its patience runs out, so a question held in the
 * kernel costs the request that patience only.
 *
 * A thread of the web server asks the same child again, so a request pays a pipe's round trip
 * rather than a new PHP process. The child exits at the end of its input, or once it has waited
 * the seconds its third argument names for a batch, which the parent sets from
 * {@see \App\Config\SettingsRegistry::SHARE_CHILD_IDLE_SECONDS}. With none given, and on Windows,
 * it waits for the end of input alone, because `stream_select()` does not wait on a Windows pipe.
 * On Windows a child closes its output before it exits, because Windows drops the output a parent
 * had not read from a socket the exit closes. A closed one keeps it until the parent reads it.
 * Each batch clears PHP's stat and realpath caches first, so every answer comes from the share.
 *
 * A false answer is passed on only once the share root answers, through
 * {@see \App\Core\Files\ShareRootCheck}, because a silent or unmounted share fails its calls
 * at once and each failure would read as a file that is not there. While it waits, the child
 * writes a space now and then, which ends it once the parent has stopped listening. It waits
 * for the share at most the seconds its second argument names, 60 when none is given, because a
 * parent can keep it to learn when a silent share answers again.
 *
 * It loads no autoloader and no ini, so it starts in a few tens of milliseconds.
 *
 * Exit codes: 0 = answered, 1 = the parent stopped listening or the share stayed silent,
 * 2 = the questions could not be read.
 */

require_once __DIR__ . '/../src/Core/Files/DiskOps.php';
require_once __DIR__ . '/../src/Core/Files/FolderListing.php';
require_once __DIR__ . '/../src/Core/Files/ShareRootCheck.php';
require_once __DIR__ . '/../src/Core/Platform/HostPlatform.php';
require_once __DIR__ . '/../src/Core/Process/WindowsLongPath.php';

use App\Core\Files\DiskOps;
use App\Core\Files\ShareRootCheck;
use App\Core\Platform\HostPlatform;

$root = is_string($argv[1] ?? null) ? $argv[1] : '';
$giveUp = is_numeric($argv[2] ?? null) ? max(0.0, (float) $argv[2]) : ShareRootCheck::GIVE_UP_SECONDS;
$idleSeconds = is_numeric($argv[3] ?? null) ? max(0, (int) $argv[3]) : null;
$windows = HostPlatform::current() === HostPlatform::Windows;

$nextBatch = static function () use ($windows, $idleSeconds): ?string {
    if (!$windows && $idleSeconds !== null) {
        $read = [STDIN];
        $none = null;
        if (@stream_select($read, $none, $none, $idleSeconds) !== 1) {
            return null;
        }
    }
    $line = fgets(STDIN);

    return $line === false ? null : $line;
};

if (@fwrite(STDOUT, "{\"ready\":true}\n") === false) {
    exit(1);
}

$batches = 0;
while (($line = $nextBatch()) !== null) {
    $questions = json_decode($line, true);
    if (!is_array($questions)) {
        exit(2);
    }
    $batches++;
    clearstatcache(true);
    $shareAnswered = $root === '';
    foreach ($questions as $index => $question) {
        $op = is_array($question) && is_string($question[0] ?? null) ? $question[0] : '';
        $path = is_array($question) && is_string($question[1] ?? null) ? (string) base64_decode($question[1], true) : '';
        $limit = is_array($question) && is_int($question[2] ?? null) ? $question[2] : 0;
        $known = in_array($op, DiskOps::ALL, true) && $path !== '';
        $answer = $known ? DiskOps::answer($op, $path, $limit) : false;
        if ($known && $answer === false && !$shareAnswered) {
            $listening = static fn(): bool => @fwrite(STDOUT, ' ') !== false;
            if (!ShareRootCheck::await($root, $windows, $listening, $giveUp)) {
                exit(1);
            }
            $shareAnswered = true;
            $answer = DiskOps::answer($op, $path, $limit);
        }
        if (is_string($answer)) {
            $answer = ['s' => base64_encode($answer)];
        } elseif ($op === DiskOps::LIST && is_array($answer)) {
            $answer = ['l' => array_values(array_map(static fn(string $name): string => base64_encode($name), array_filter($answer, is_string(...))))];
        }
        if (@fwrite(STDOUT, json_encode(['i' => $index, 'v' => $answer]) . "\n") === false) {
            exit(1);
        }
    }
    if (@fwrite(STDOUT, "{\"done\":true}\n") === false) {
        exit(1);
    }
}
if ($windows) {
    // The exit closes the socket abortively, and the parent loses what it had not read, so a watch
    // read later would say the share gave no answer. A close first keeps it. The child exits at
    // once, so another process that sees its watch gone asks the share itself.
    fclose(STDOUT);
}

exit($batches > 0 ? 0 : 2);

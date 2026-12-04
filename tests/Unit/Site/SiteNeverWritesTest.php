<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Fails on any call that writes a file, a cookie or a session in the code the web user runs, on either host.
 *
 * The web user cannot write the site's files, so no site code tries. `build-release.php` is
 * the one writer, and it runs on the development machine. The feedback website's ledger writes its
 * counts, and `FeedbackLedgerTest` holds what is in them. The preset website's log, in its `Host`
 * folder, and its `DrawSeal` write above the web root. `PresetHostTest` holds what is in the log, and
 * `SubmittingOverMariaDbTest` that nothing anyone sends is a file. {@see NETWORK_WRITES} names the one write
 * that goes to a network connection rather than a file.
 */
final class SiteNeverWritesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The folders and files the web server runs, with the floor of PHP files each must yield. */
    private const array SCANNED = [
        'site/src'                   => 15,
        'site/templates'             => 3,
        'site/public'                => 1,
        'site/bin/dev-router.php'    => 1,
        'presets/src/Catalog'        => 4,
        'presets/src/View'           => 2,
        'presets/src/PresetApp.php'  => 1,
        'presets/src/AccountPages.php' => 1,
        'presets/src/SubmitPages.php' => 1,
        'presets/src/ReviewPages.php' => 1,
        'presets/src/Community'      => 1,
        'presets/src/Mail'           => 4,
        'presets/src/Releases'       => 4,
        'presets/src/Reviews'        => 10,
        'presets/src/Submissions'    => 7,
        'presets/src/Text'           => 1,
        'presets/src/Drawer'         => 4,
        'presets/src/Drawings/DrawClient.php' => 1,
        'presets/src/Drawings/DrawnPreset.php' => 1,
        'presets/drawer/autoload.php' => 1,
        'presets/src/Accounts'       => 8,
        'presets/src/Database'       => 3,
        'presets/src/GitHub'         => 5,
        'presets/src/Http'           => 2,
        'presets/templates'          => 3,
        'presets/public'             => 1,
        'presets/autoload.php'       => 1,
        'presets/bin/dev-router.php' => 1,
        'feedback/src/Form'          => 5,
        'feedback/src/Http'          => 1,
        'feedback/src/Mail'          => 3,
        'feedback/src/View'          => 2,
        'feedback/src/FeedbackApp.php' => 1,
        'feedback/src/Shell.php'     => 1,
        'feedback/templates'         => 2,
        'feedback/public'            => 1,
        'feedback/autoload.php'      => 1,
    ];

    /**
     * The writes that go to a network connection, by file, each with its reason. `Mailbox` writes the SMTP
     * commands and the mail to its TLS connection to the mail server, which is no file.
     */
    private const array NETWORK_WRITES = [
        'site/src/Mail/Mailbox.php' => ['fwrite'],
    ];

    /** Functions that write to the file system, or keep state between requests. */
    private const array WRITERS = [
        'file_put_contents', 'fopen', 'fwrite', 'fputs', 'fputcsv', 'ftruncate', 'flock',
        'mkdir', 'rmdir', 'unlink', 'rename', 'copy', 'touch', 'chmod', 'chown', 'chgrp',
        'lchown', 'lchgrp', 'tempnam', 'tmpfile', 'symlink', 'link', 'move_uploaded_file',
        'error_log', 'setcookie', 'setrawcookie', 'session_start', 'splfileobject',
        'spltempfileobject',
    ];

    public function testNoSiteCodeWritesAFile(): void
    {
        $offenders = [];
        foreach (self::SCANNED as $path => $floor) {
            $files = $this->phpFiles(self::ROOT . '/' . $path);
            self::assertGreaterThanOrEqual($floor, count($files), "{$path} yielded too few PHP files, so this gate is checking nothing.");
            foreach ($files as $file) {
                $relative = str_replace('\\', '/', substr($file, strlen(self::ROOT) + 1));
                foreach ($this->writersIn((string) file_get_contents($file)) as [$name, $line]) {
                    if (in_array($name, self::NETWORK_WRITES[$relative] ?? [], true)) {
                        continue;
                    }
                    $offenders[] = sprintf('%s:%d calls %s()', substr($file, strlen(self::ROOT) + 1), $line, $name);
                }
            }
        }

        self::assertSame([], $offenders, "Site code must not write. The release builder is the one writer.\n" . implode("\n", $offenders));
    }

    public function testTheScanFindsAWriteInEachForm(): void
    {
        $found = $this->writersIn('<?php file_put_contents("x", ""); $f = new \SplFileObject("x", "w"); FOPEN("x", "w"); $o->copy(); Foo::rename();');

        self::assertSame(['file_put_contents', 'splfileobject', 'fopen'], array_column($found, 0));
    }

    /**
     * @return list<array{0: string, 1: int}> Each writer called, with its line.
     */
    private function writersIn(string $source): array
    {
        $tokens = array_values(\PhpToken::tokenize($source));
        $found  = [];
        foreach ($tokens as $i => $token) {
            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $name = strtolower(ltrim($token->text, '\\'));
            if (!in_array($name, self::WRITERS, true)) {
                continue;
            }

            $previous = $this->neighbor($tokens, $i, -1);
            $next     = $this->neighbor($tokens, $i, 1);
            $isMethod = $previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION]);
            $isCall   = !$isMethod && $next?->text === '(';
            if ($isCall || $previous?->is(T_NEW) === true) {
                $found[] = [$name, $token->line];
            }
        }

        return $found;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private function neighbor(array $tokens, int $i, int $step): ?\PhpToken
    {
        for ($j = $i + $step; isset($tokens[$j]); $j += $step) {
            if (!$tokens[$j]->isIgnorable()) {
                return $tokens[$j];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }
        if (!is_dir($path)) {
            return [];
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}

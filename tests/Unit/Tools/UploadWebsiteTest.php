<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use Closure;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Release\FeedbackTree;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Host\HostCheck;
use Site\Http\Response;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use UploadArchive;
use UploadConfig;
use UploadHost;
use UploadLiveCheck;
use UploadRun;
use UploadRuntimes;
use UploadSite;

require_once __DIR__ . '/../../../tools/prepare-release-core.php';
require_once __DIR__ . '/../../../tools/upload-website-core.php';

/**
 * What `tools/upload-website.php` refuses, the archive it sends, and the commands it would run.
 *
 * The host's half runs in `UploadWebsiteRemoteTest`, on Linux.
 */
final class UploadWebsiteTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    private const string REPOSITORY = __DIR__ . '/../../..';

    private const string EXAMPLE = self::REPOSITORY . '/tools/upload-website.example.json';

    public function testTheExampleFileHoldsEveryWebsiteWithExampleValuesAlone(): void
    {
        $text = (string) file_get_contents(self::EXAMPLE);
        foreach (UploadSite::cases() as $site) {
            $config = UploadConfig::load(self::EXAMPLE, $site);
            self::assertInstanceOf(UploadConfig::class, $config, is_string($config) ? $config : '');
            self::assertStringEndsWith('example.com', $config->host);
            self::assertSame('public_html', $config->webRoot);
            self::assertSame($config->folder . '.uploads', $config->uploads);
        }
        preg_match_all('/[a-z0-9-]+(?:\.[a-z0-9-]+)+/', $text, $hosts);
        self::assertSame([], array_values(array_filter($hosts[0], static fn(string $host): bool => !str_ends_with($host, 'example.com'))), 'The example names a host other than example.com.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedSettings(): iterable
    {
        yield 'a host with a space' => [['host' => 'example.com evil'], 'host'];
        yield 'a user with a quote' => [['user' => "u1'"], 'user'];
        yield 'a folder that climbs' => [['folder' => 'domains/../..'], 'folder'];
        yield 'a folder that starts with a dash' => [['folder' => '-rf'], 'folder'];
        yield 'an empty host' => [['host' => ''], 'host'];
        yield 'a web root with a slash' => [['web_root' => 'public_html/x'], 'web_root'];
        yield 'another switch' => [['switch' => 'copy'], 'switch'];
        yield 'an address over http' => [['url' => 'http://example.com'], 'url'];
        yield 'an address with a path' => [['url' => 'https://example.com/site'], 'url'];
        yield 'uploads inside the folder' => [['uploads' => 'domains/example.com/uploads'], 'uploads'];
        yield 'no folder to go back to' => [['keep' => 0], 'keep'];
        yield 'a port out of range' => [['port' => 70_000], 'port'];
        yield 'a connect address with a space' => [['connect' => '1.2.3.4 x'], 'connect'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('refusedSettings')]
    public function testASettingThatCannotTravelSafelyIsRefused(array $change, string $named): void
    {
        $config = UploadConfig::fromArray(UploadSite::Site, $change + self::settings(), []);

        self::assertIsString($config);
        self::assertStringContainsString($named, $config);
    }

    public function testAMissingFileSaysWhereTheExampleIs(): void
    {
        $config = UploadConfig::load($this->createTemporaryDirectory('upload') . '/none.json', UploadSite::Presets);

        self::assertIsString($config);
        self::assertStringContainsString('tools/upload-website.example.json', $config);
    }

    public function testEachFloorComesFromTheWebsitesOwnSource(): void
    {
        $composer = json_decode((string) file_get_contents(self::REPOSITORY . '/site/composer.json'), true);
        self::assertIsArray($composer);

        self::assertIsArray($composer['require'] ?? null);
        self::assertSame('>=' . UploadSite::Site->phpFloor(self::REPOSITORY), $composer['require']['php'] ?? null);
        self::assertSame(HostCheck::PHP_FLOOR, UploadSite::Presets->phpFloor(self::REPOSITORY));
        self::assertSame(FeedbackTree::PHP_FLOOR, UploadSite::Feedback->phpFloor(self::REPOSITORY));
        self::assertContains('mbstring', UploadSite::Site->extensions(self::REPOSITORY, false));
        self::assertSame([], UploadSite::Presets->extensions(self::REPOSITORY, false));
        self::assertSame(HostCheck::EXTENSIONS, UploadSite::Presets->extensions(self::REPOSITORY, true));
        self::assertContains('pdo_mysql', UploadSite::Feedback->extensions(self::REPOSITORY, false));
        self::assertSame(FeedbackTree::EXTENSIONS, UploadSite::Feedback->extensions(self::REPOSITORY, false));
    }

    public function testTheKeptFoldersAreTheOnesTheWebsitesWrite(): void
    {
        self::assertSame(['private'], UploadSite::Presets->kept());
        self::assertSame([], UploadSite::Site->kept());
        self::assertSame(['state', FeedbackConfig::FOLDER], UploadSite::Feedback->kept());
        $index = (string) file_get_contents(self::REPOSITORY . '/feedback/public/index.php');
        self::assertStringContainsString("\$root . '/" . UploadSite::Feedback->kept()[0] . "'", $index);
        self::assertContains('/' . FeedbackConfig::FILE, UploadSite::Feedback->unserved());
    }

    /**
     * The upload checks that the live feedback website serves none of the files its state folder
     * holds, so it names the Inbox's sign-ins beside the ledger of sends.
     */
    public function testTheUploadChecksThatNoStateFileOfTheFeedbackWebsiteIsServed(): void
    {
        $unserved = UploadSite::Feedback->unserved();

        self::assertContains('/state/ledger.json', $unserved);
        self::assertContains('/state/inbox.json', $unserved);

        // A stand-in of the live website that serves the Inbox's file, as a host whose web root is
        // the wrong folder would, and refuses the ledger.
        $config = UploadConfig::fromArray(UploadSite::Feedback, self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $lines = new UploadLiveCheck($config, static function (string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);

            return ['status' => $path === '/state/inbox.json' ? 200 : 404, 'headers' => [], 'body' => '{"sessions":{}}', 'error' => ''];
        })->check('');

        self::assertContains('FAIL  /state/inbox.json is not served, with HTTP 200.', $lines);
        self::assertContains('ok    /state/ledger.json is not served, with HTTP 404.', $lines);
    }

    public function testTheArchiveHoldsEveryFileWithModesTheListAndTheFacts(): void
    {
        $tree = $this->createTemporaryDirectory('upload-tree');
        $long = str_repeat('a', 60) . '/' . str_repeat('b', 60) . '/' . str_repeat('c', 70) . '.txt';
        $pax  = str_repeat('d', 150) . '/' . str_repeat('e', 120) . '.txt';
        $files = [
            'public_html/.htaccess' => "Options -Indexes\n",
            'public_html/index.php' => "<?php\n",
            'public_html/empty.txt' => '',
            'src/A.php'             => str_repeat('x', 1500),
            $long                   => 'long',
            $pax                    => 'longer',
        ];
        foreach ($files as $path => $content) {
            @mkdir(dirname($tree . '/' . $path), 0o777, true);
            file_put_contents($tree . '/' . $path, $content);
        }
        $archive = $this->createTemporaryDirectory('upload-archive') . '/a.tgz';

        $sent = UploadArchive::write($tree, $archive, ['id' => 'x', 'preview' => false]);

        self::assertSame(hash_file('sha256', $archive), $sent['sha256']);
        self::assertSame(filesize($archive), $sent['size']);
        self::assertSame(count($files) + 1, $sent['files']);
        $entries = self::entries((string) gzdecode((string) file_get_contents($archive)));
        foreach ($files as $path => $content) {
            self::assertSame([0o644, $content], $entries[$path] ?? null, $path);
        }
        self::assertSame(0o755, $entries['public_html'][0]);
        self::assertSame(0o755, $entries[dirname($pax)][0]);
        self::assertSame(['id' => 'x', 'preview' => false], json_decode($entries[UploadArchive::FACTS][1], true));
        $listed = [];
        foreach (explode("\n", trim($entries[UploadArchive::LIST][1])) as $line) {
            [$hash, $path] = explode('  ', $line, 2);
            $listed[$path] = $hash;
        }
        $expected = array_map(static fn(string $content): string => hash('sha256', $content), $files + [UploadArchive::FACTS => $entries[UploadArchive::FACTS][1]]);
        ksort($expected);
        ksort($listed);
        self::assertSame($expected, $listed);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paths(): iterable
    {
        yield 'a plain path' => ['public_html/assets/site.css', true];
        yield 'a hidden file' => ['public_html/.htaccess', true];
        yield 'a space and brackets' => ['shots/light/A (1).png', true];
        yield 'a new line' => ["a\nb", false];
        yield 'a backslash' => ['a\\b', false];
        yield 'a folder that climbs' => ['a/../b', false];
        yield 'a quote' => ["it's.txt", false];
    }

    #[DataProvider('paths')]
    public function testOnlyAPathTheHostsCheckReadsTravels(string $path, bool $travels): void
    {
        self::assertSame($travels, UploadArchive::pathProblem($path) === null);
    }

    public function testSshNeverAsksForAPasswordAndNamesTheHostLast(): void
    {
        $config = self::config();
        $ssh    = (new UploadHost($config, true))->ssh('true');

        $at = array_search('BatchMode=yes', $ssh, true);
        self::assertIsInt($at);
        self::assertSame('-o', $ssh[$at - 1] ?? null);
        self::assertSame(['-p', '65002', 'u123456789@example.com', 'true'], array_slice($ssh, -4));
    }

    public function testAHostThatWritesMuchToStandardErrorIsReadToItsEnd(): void
    {
        // PHP stands in for ssh. The arguments ssh would get follow `--`, where the code ignores them.
        $config = UploadConfig::fromArray(UploadSite::Site, ['ssh' => PHP_BINARY] + self::settings(), ['ssh_options' => ['-r', 'fwrite(STDERR, str_repeat("tar: a warning\n", 30000)); print "done\n";', '--']]);
        self::assertInstanceOf(UploadConfig::class, $config);

        $result = (new UploadHost($config, false))->command('true');

        self::assertSame(0, $result['code']);
        self::assertCount(30_001, $result['lines']);
        self::assertContains('done', $result['lines']);
    }

    public function testAWordThatWouldNeedQuotingNeverReachesTheHost(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new UploadHost(self::config(), true))->script('switch', ['id; rm -rf ~', '3']);
    }

    public function testADryRunPrintsEveryStepAndRemoteCommandWithoutRunningOne(): void
    {
        $config = UploadConfig::fromArray(UploadSite::Site, ['ssh' => '/no/such/ssh'] + self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['dry-run' => true], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        self::assertSame(0, $code);
        $text = implode("\n", $run->out);
        foreach (['1. Build', 'build-release.php', '--web-root=public_html', '2. Send', 'cat > domains/example.com.uploads/.incoming/', 'sh -s -- facts', 'sh -s -- stage', '4. Runtimes', 'sh -s -- runtimes', 'sh -s -- verify', 'sh -s -- probe', 'sh -s -- unprobe', 'sh -s -- switch', '7. Read the live website'] as $step) {
            self::assertStringContainsString($step, $text);
        }
        self::assertStringContainsString('/no/such/ssh', $text);
    }

    public function testAStagedUploadStopsBeforeTheSwitch(): void
    {
        $run = new UploadRun(self::config(), self::REPOSITORY, ['dry-run' => true, 'stage' => true], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $run->upload();
        ob_end_clean();

        $text = implode("\n", $run->out);
        self::assertStringContainsString('sh -s -- stage', $text);
        self::assertStringNotContainsString('sh -s -- switch', $text);
        self::assertStringContainsString('php tools/upload-website.php site switch --to=', $text);
    }

    /**
     * Until the release's tag exists the preset website builds only as a preview, so a closed test before the
     * release puts a preview build live, and only when the switch names it and allows it.
     */
    public function testAPreviewBuildGoesLiveOnlyWhenTheSwitchNamesAndAllowsIt(): void
    {
        $preview = '20261203T170000Z-0.1.0-beta-6eb1026a3-preview';
        [$code, , $sent] = $this->switchToPreview($preview, ['to' => $preview]);
        self::assertSame(1, $code);
        self::assertStringContainsString('sh -s -- verify', $sent);
        self::assertStringNotContainsString('sh -s -- switch', $sent);

        [$code, , $sent] = $this->switchToPreview($preview, ['allow-preview' => true]);
        self::assertSame(1, $code, 'A preview goes live only by its name.');
        self::assertStringNotContainsString('sh -s -- verify', $sent);
        self::assertStringNotContainsString('sh -s -- switch', $sent);

        [, $out, $sent] = $this->switchToPreview($preview, ['to' => $preview, 'allow-preview' => true]);
        self::assertStringContainsString("sh -s -- switch domains/example.com domains/example.com.uploads public_html symlink private {$preview} 3 preview", $sent);
        self::assertStringContainsString("{$preview} is a preview build, which the checkout drew rather than the release's tag.", $out);
    }

    public function testAPreviewUploadSaysWhyItIsOneAndHowToPutItLive(): void
    {
        $tree = $this->stampedTree(['data/release.json' => (string) json_encode(['commit' => 'abcdef123', 'preview' => true, 'reasons' => ['There is no tag v0.1.0-beta, so nothing says which release of Tabularr draws the previews.']])]);
        $run  = new UploadRun(self::config(), self::REPOSITORY, ['dry-run' => true, 'tree' => $tree], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        $text = implode("\n", $run->out);
        self::assertSame(0, $code);
        self::assertStringNotContainsString('sh -s -- switch', $text);
        self::assertStringContainsString('-abcdef123-preview is a preview build, which waits and goes live only when a switch names it with --allow-preview.', $text);
        self::assertStringContainsString('  It is a preview because: There is no tag v0.1.0-beta, so nothing says which release of Tabularr draws the previews.', $text);
        self::assertMatchesRegularExpression('~\n  php tools/upload-website\.php site switch --to=\S+-abcdef123-preview --allow-preview$~', $text);
        self::assertStringContainsString('|allow-preview|', (string) file_get_contents(self::REPOSITORY . '/tools/upload-website.php'));
    }

    public function testATreeWithoutTheBuildersStampIsNeverSent(): void
    {
        $tree = $this->createTemporaryDirectory('upload-unstamped');
        mkdir($tree . '/public_html');
        file_put_contents($tree . '/public_html/.htaccess', '');
        $config = UploadConfig::fromArray(UploadSite::Site, ['ssh' => '/no/such/ssh'] + self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['tree' => $tree], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertStringNotContainsString('2. Send', implode("\n", $run->out));
    }

    public function testATreeHoldingAKeptFolderIsNeverSent(): void
    {
        $tree = $this->createTemporaryDirectory('upload-kept');
        mkdir($tree . '/public_html');
        mkdir($tree . '/data');
        mkdir($tree . '/private');
        file_put_contents($tree . '/public_html/.htaccess', '');
        file_put_contents($tree . '/data/release.json', '{"commit": "abc", "preview": false}');
        $config = UploadConfig::fromArray(UploadSite::Presets, ['ssh' => '/no/such/ssh'] + self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['tree' => $tree], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertStringNotContainsString('2. Send', implode("\n", $run->out));
    }

    public function testADryRunRefusesANameTheRealRunRefuses(): void
    {
        $tree = $this->stampedTree(['public_html/café.txt' => 'x']);
        $run  = new UploadRun(self::config(), self::REPOSITORY, ['dry-run' => true, 'tree' => $tree], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertStringNotContainsString('sh -s -- stage', implode("\n", $run->out));
    }

    public function testTwoRunsInTheSameSecondWriteTheirArchivesApart(): void
    {
        $archives = [];
        foreach ([1, 2] as $run) {
            $upload = new UploadRun(self::config(), self::REPOSITORY, ['dry-run' => true], 1_795_000_000, runtimes: self::noRuntimes());
            ob_start();
            $upload->upload();
            ob_end_clean();
            $writes     = array_values(array_filter($upload->out, static fn(string $line): bool => str_starts_with($line, '  Writes ')));
            $archives[] = explode(' ', $writes[0] ?? '   ')[3] ?? '';
        }

        self::assertNotSame('', $archives[0]);
        self::assertNotSame($archives[0], $archives[1], 'A second run would overwrite the first one\'s archive before it is sent.');
    }

    public function testADryRunOfThePresetWebsiteShowsItsOwnHostCheck(): void
    {
        $config = UploadConfig::fromArray(UploadSite::Presets, self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['dry-run' => true], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $run->upload();
        ob_end_clean();

        self::assertStringContainsString('/bin/check-host.php', implode("\n", $run->out));
    }

    public function testADryRunOfTheFeedbackWebsiteShowsItsOwnHostCheck(): void
    {
        $config = UploadConfig::fromArray(UploadSite::Feedback, self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['dry-run' => true], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $run->upload();
        ob_end_clean();

        self::assertStringContainsString('/bin/check-host.php', implode("\n", $run->out));
    }

    /** The form keeps each message in the database its config names, so a host without one never goes live. */
    public function testAFeedbackSwitchToAHostWithoutItsConfigIsRefused(): void
    {
        [$config, $log] = $this->fakeHost(UploadSite::Feedback);
        $run            = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $this->answers([]), static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->switch();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertStringContainsString('sh -s -- facts', (string) file_get_contents($log));
        self::assertStringNotContainsString('sh -s -- probe', (string) file_get_contents($log), 'The refusal comes after the facts and before anything else.');
        self::assertStringNotContainsString('sh -s -- switch', (string) file_get_contents($log));
    }

    /**
     * The feedback website's host check runs before each switch, by links or by renames, and reads the
     * live website's folder, which holds `private/` before the first switch by renames.
     */
    #[DataProvider('switchModes')]
    public function testTheFeedbackHostCheckRunsBeforeEverySwitch(string $mode): void
    {
        $php = ['tabularr-php-' => static fn(): array => ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['php' => '8.5.13', 'extensions' => ['mbstring' => true, 'openssl' => true, 'pdo_mysql' => true]]), 'error' => '']];
        [$config, $log] = $this->fakeHost(UploadSite::Feedback, settings: ['switch' => $mode], facts: "folder: there\naccounts: config there\n", check: "FAIL  The tables are version 0 and this upload needs 1.\n");
        $run = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $this->answers($php), static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->switch();
        ob_end_clean();

        $sent = (string) file_get_contents($log);
        self::assertSame(1, $code, $sent);
        self::assertStringContainsString('php domains/example.com.uploads/20261201T000100Z-b/bin/check-host.php domains/example.com', $sent);
        self::assertStringNotContainsString('sh -s -- switch', $sent, 'A host whose check failed was switched.');

        [$config, $log] = $this->fakeHost(UploadSite::Feedback, settings: ['switch' => $mode], facts: "folder: there\naccounts: config there\n");
        $run = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $this->answers($php), static function (int $seconds): void {}, runtimes: self::noRuntimes());
        ob_start();
        $run->switch();
        ob_end_clean();
        $sent = (string) file_get_contents($log);
        self::assertLessThan(strpos($sent, 'sh -s -- switch'), strpos($sent, 'bin/check-host.php'), $sent);
    }

    /**
     * The feedback website sends its notice to the mail server over TLS, so a host whose PHP lacks openssl
     * is refused before its check runs, and the function mail is no longer asked for.
     */
    public function testTheFeedbackWebsiteNeedsOpensslAndNotTheFunctionMail(): void
    {
        $php = ['tabularr-php-' => static fn(): array => ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['php' => '8.5.13', 'extensions' => ['mbstring' => true, 'pdo_mysql' => true]]), 'error' => '']];
        [$config, $log] = $this->fakeHost(UploadSite::Feedback, facts: "folder: there\naccounts: config there\n");
        $run = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $this->answers($php), static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->switch();
        ob_end_clean();

        $sent = (string) file_get_contents($log);
        self::assertSame(1, $code, $sent);
        self::assertStringNotContainsString('bin/check-host.php', $sent, 'A host whose PHP lacks openssl was checked as if it could send the notice.');
        self::assertStringNotContainsString('sh -s -- switch', $sent);
        self::assertStringNotContainsString('function_exists(\'mail\')', (string) file_get_contents(self::REPOSITORY . '/tools/upload-website-remote.sh'));
    }

    /**
     * The preset website's host check runs before each switch too, by links or by renames, and reads the
     * live website's folder, because an upload that goes live by renames holds no `private/` of its own.
     */
    #[DataProvider('switchModes')]
    public function testThePresetHostCheckRunsBeforeEverySwitch(string $mode): void
    {
        $php = ['tabularr-php-' => static fn(): array => ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['php' => '8.5.13', 'extensions' => array_fill_keys(HostCheck::EXTENSIONS, true)]), 'error' => '']];
        [$config, $log] = $this->fakeHost(UploadSite::Presets, settings: ['switch' => $mode], facts: "folder: there\naccounts: config there\n", check: "FAIL  The tables are version 6 and this upload needs 7.\n");
        $run = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $this->answers($php), static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->switch();
        ob_end_clean();

        $sent = (string) file_get_contents($log);
        self::assertSame(1, $code, $sent);
        self::assertStringContainsString('php domains/example.com.uploads/20261201T000100Z-b/bin/check-host.php domains/example.com', $sent);
        self::assertStringNotContainsString('sh -s -- switch', $sent, 'A host whose check failed was switched.');

        [$config, $log] = $this->fakeHost(UploadSite::Presets, settings: ['switch' => $mode], facts: "folder: there\naccounts: config there\n");
        $run = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $this->answers($php), static function (int $seconds): void {}, runtimes: self::noRuntimes());
        ob_start();
        $run->switch();
        ob_end_clean();
        $sent = (string) file_get_contents($log);
        self::assertLessThan(strpos($sent, 'sh -s -- switch'), strpos($sent, 'bin/check-host.php'), $sent);
    }

    /** @return array<string, array{string}> */
    public static function switchModes(): array
    {
        return ['by links' => ['symlink'], 'by renames' => ['rename']];
    }

    public function testAFailedSendRemovesWhatArrivedOfIt(): void
    {
        [$config, $log] = $this->fakeHost(UploadSite::Site);
        $archive = $this->createTemporaryDirectory('upload-send') . '/a.tgz';
        file_put_contents($archive, 'archive');

        $result = (new UploadHost($config, false))->send($archive, 'domains/example.com.uploads/.incoming/x.tgz.part');

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('rm -f domains/example.com.uploads/.incoming/x.tgz.part', (string) file_get_contents($log));
    }

    /**
     * Each pinned runtime is looked for on this PC before anything is built or sent: in the checkout's build
     * caches, in `deploy/macos/dist` under the name the build gives it, and in the folders the settings name,
     * one folder deep. A file of the pinned name with another SHA-256 is never taken.
     */
    public function testEachPinnedRuntimeIsFoundOnThisPcByItsSha256(): void
    {
        $checkout = $this->createTemporaryDirectory('upload-runtimes-checkout');
        $kept     = $this->createTemporaryDirectory('upload-runtimes-kept');
        $pins     = self::pins();
        @mkdir($checkout . '/deploy/windows/installer/build-cache', 0o777, true);
        file_put_contents($checkout . '/deploy/windows/installer/build-cache/frankenphp-9.9.9-windows-x86_64.zip', 'a rebuilt zip');
        @mkdir($kept . '/frankenphp-9.9.9', 0o777, true);
        file_put_contents($kept . '/frankenphp-9.9.9/frankenphp-9.9.9-windows-x86_64.zip', 'the windows zip');
        file_put_contents($kept . '/frankenphp-9.9.9/frankenphp-mac-arm64', 'the mac runtime');

        $found = (new UploadRuntimes($pins, UploadRuntimes::folders($checkout, [$kept])))->locate();

        self::assertSame([
            hash('sha256', 'the windows zip') . '/frankenphp-9.9.9-windows-x86_64.zip' => $kept . '/frankenphp-9.9.9/frankenphp-9.9.9-windows-x86_64.zip',
            hash('sha256', 'the mac runtime') . '/frankenphp-9.9.9-tabularr-mac-arm64' => $kept . '/frankenphp-9.9.9/frankenphp-mac-arm64',
        ], $found);
    }

    /** A pinned file that is not on this PC stops the upload before the build, and nothing reaches the host. */
    public function testAPinnedRuntimeThatIsNotOnThisPcStopsTheUploadBeforeAnythingIsSent(): void
    {
        [$config, $log] = $this->fakeHost(UploadSite::Site);
        $folder = $this->createTemporaryDirectory('upload-runtimes-one');
        file_put_contents($folder . '/frankenphp-9.9.9-windows-x86_64.zip', 'the windows zip');
        $run = new UploadRun($config, self::REPOSITORY, ['tree' => $this->stampedTree([])], 1_795_000_000, $this->answers([]), static function (int $seconds): void {}, new UploadRuntimes(self::pins(), [$folder]));

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertFileDoesNotExist($log, 'Something reached the host.');
        self::assertNotContains('2. Send', $run->out);
        $said = implode("\n", $run->out) . "\n" . $run->refused;
        self::assertStringContainsString('frankenphp-9.9.9-tabularr-mac-arm64 (sha256 ' . hash('sha256', 'the mac runtime') . ')', $said);
        self::assertStringContainsString($folder, $said);
        self::assertStringNotContainsString('frankenphp-9.9.9-windows-x86_64.zip (sha256', $said);
    }

    /**
     * The host says which pins it keeps already, only the others are sent, and each one sent is kept only
     * after the host compared its SHA-256 with the pin. Then the website is read for each one.
     */
    public function testOnlyTheRuntimesTheHostLacksAreSentAndEachIsCheckedThere(): void
    {
        $windows = hash('sha256', 'the windows zip') . '/frankenphp-9.9.9-windows-x86_64.zip';
        $mac     = hash('sha256', 'the mac runtime') . '/frankenphp-9.9.9-tabularr-mac-arm64';
        [$config, $log] = $this->fakeHost(UploadSite::Site, runtimes: "runtime: {$windows} there\nruntime: {$mac} missing\n");
        $read = [];
        $live = new UploadLiveCheck($config, static function (string $url) use (&$read): array {
            $read[] = $url;

            return ['status' => 200, 'headers' => ['content-length' => ['15']], 'body' => '', 'error' => ''];
        });
        $run = new UploadRun($config, self::REPOSITORY, [], 1_795_000_000, $live, static function (int $seconds): void {}, new UploadRuntimes(self::pins(), [$this->runtimeFolder()]));

        ob_start();
        $code = $run->runtimes();
        ob_end_clean();

        self::assertSame(0, $code, implode("\n", $run->out) . $run->refused);
        $sent = (string) file_get_contents($log);
        self::assertStringContainsString("sh -s -- runtimes domains/example.com domains/example.com.uploads public_html symlink none {$windows} {$mac}", $sent);
        self::assertSame(1, substr_count($sent, 'cat > '), 'A file the host keeps was sent again.');
        // The file arrives under a name of this run's own, and the host keeps the file of that run alone, so two
        // runs that send one pin at once never write into the file the other checks and keeps.
        self::assertSame(1, preg_match('~cat > domains/example\.com\.uploads/\.incoming/runtime-' . hash('sha256', 'the mac runtime') . '-([0-9a-f]{8})\.part~', $sent, $part), $sent);
        self::assertStringContainsString("sh -s -- runtime domains/example.com domains/example.com.uploads public_html symlink none {$mac} {$part[1]}", $sent);
        self::assertLessThan(strpos($sent, 'sh -s -- runtime domains'), (int) strpos($sent, 'cat > '));
        self::assertSame(['https://example.com/runtime/' . $windows, 'https://example.com/runtime/' . $mac], $read);
        self::assertContains('  ok    https://example.com/runtime/' . $mac . ' is served, 15 bytes.', $run->out);
    }

    /** A file the host found changed is not kept, and the run stops with the host's reason. */
    public function testARuntimeTheHostFoundChangedStopsTheRun(): void
    {
        $mac = hash('sha256', 'the mac runtime') . '/frankenphp-9.9.9-tabularr-mac-arm64';
        [$config] = $this->fakeHost(UploadSite::Site, runtimes: "runtime: {$mac} missing\n", runtime: "refused: frankenphp-9.9.9-tabularr-mac-arm64 arrived as another file (sha256 abc), so nothing was kept\n");
        $run = new UploadRun($config, self::REPOSITORY, [], 1_795_000_000, $this->answers([]), static function (int $seconds): void {}, new UploadRuntimes([self::pins()[1]], [$this->runtimeFolder()]));

        ob_start();
        $code = $run->runtimes();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertContains('  refused: frankenphp-9.9.9-tabularr-mac-arm64 arrived as another file (sha256 abc), so nothing was kept', $run->out);
        self::assertStringContainsString('frankenphp-9.9.9-tabularr-mac-arm64 was not kept on the host', $run->refused);
    }

    /** A runtime the website does not serve fails the read of the live website, with the address and its answer. */
    public function testARuntimeTheWebsiteDoesNotServeFailsTheCheck(): void
    {
        [$config] = $this->fakeHost(UploadSite::Site);
        $run = new UploadRun($config, self::REPOSITORY, [], 1_795_000_000, $this->answers([]), static function (int $seconds): void {}, new UploadRuntimes([self::pins()[1]], []));

        ob_start();
        $code = $run->check();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertContains('  FAIL  https://example.com/runtime/' . hash('sha256', 'the mac runtime') . '/frankenphp-9.9.9-tabularr-mac-arm64 answers HTTP 404, so a build cannot download it from the website.', $run->out);
        self::assertStringContainsString('Send them with: php tools/upload-website.php site runtimes', $run->refused);
    }

    /** Only tabularr.com keeps the runtimes, and the pins it carries are the ones `deploy/frankenphp.json` names. */
    public function testTheRuntimesAreTheOnesThePinFileNamesAndOnlyTabularrComKeepsThem(): void
    {
        $pin  = json_decode((string) file_get_contents(self::REPOSITORY . '/deploy/frankenphp.json'), true);
        self::assertIsArray($pin);
        $want = [];
        foreach (['windows', 'macos'] as $platform) {
            self::assertIsArray($pin[$platform]);
            if (!isset($pin[$platform]['pending'])) {
                $want[] = ['name' => $pin[$platform]['published_as'], 'asset' => $pin[$platform]['asset'], 'sha256' => $pin[$platform]['sha256']];
            }
        }
        $runtimes = UploadRuntimes::fromRepository(self::REPOSITORY, []);
        self::assertInstanceOf(UploadRuntimes::class, $runtimes);
        self::assertSame($want, $runtimes->pins);
        self::assertSame('runtime', UploadRuntimes::FOLDER);
        $script = (string) file_get_contents(self::REPOSITORY . '/tools/upload-website-remote.sh');
        self::assertStringContainsString('RUNTIMES="$UPLOADS/' . UploadRuntimes::FOLDER . '"', $script);
        self::assertStringContainsString('/$WEB_ROOT/' . UploadRuntimes::FOLDER . '"', $script);

        $config = UploadConfig::fromArray(UploadSite::Presets, self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['dry-run' => true], 1_795_000_000, runtimes: new UploadRuntimes(self::pins(), []));
        ob_start();
        $code = $run->runtimes();
        ob_end_clean();
        self::assertSame(1, $code);
        self::assertStringContainsString('Only tabularr.com keeps the runtimes', $run->refused);
    }

    /** The settings file may name folders that hold runtimes, which every run of the website searches. */
    public function testTheSettingsFileNamesTheFoldersOfRuntimes(): void
    {
        $config = UploadConfig::fromArray(UploadSite::Site, ['runtimes' => ['C:/runtimes', 7]] + self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        self::assertSame(['C:/runtimes'], $config->runtimes);
        self::assertSame(['C:/runtimes'], $config->withCa('')->runtimes);
    }

    /** A tree that holds the folder the website keeps the runtimes in is never sent. */
    public function testATreeHoldingTheRuntimeFolderIsNeverSent(): void
    {
        $tree   = $this->stampedTree(['public_html/runtime/x.zip' => 'x']);
        $config = UploadConfig::fromArray(UploadSite::Site, ['ssh' => '/no/such/ssh'] + self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $run = new UploadRun($config, self::REPOSITORY, ['tree' => $tree], 1_795_000_000, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->upload();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertStringContainsString('public_html/runtime, which the host keeps between uploads', $run->refused);
    }

    /** Each of the three websites asks a browser for HTTPS alone, so the check after an upload asks each for the header. */
    #[DataProvider('sites')]
    public function testTheLiveCheckAsksEveryWebsiteForStrictTransportSecurity(UploadSite $site): void
    {
        $config = UploadConfig::fromArray($site, self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);
        $without = (new UploadLiveCheck($config, static fn(string $url): array => ['status' => 200, 'headers' => [], 'body' => '', 'error' => '']))->check('');
        $with    = (new UploadLiveCheck($config, static fn(string $url): array => ['status' => 200, 'headers' => ['strict-transport-security' => ['max-age=31536000']], 'body' => '', 'error' => '']))->check('');

        self::assertContains('FAIL  The home page sends Strict-Transport-Security.', $without);
        self::assertContains('ok    The home page sends Strict-Transport-Security.', $with);
    }

    /**
     * Hostinger adds `Content-Security-Policy: upgrade-insecure-requests` after the website's own policy, so
     * the reader keeps every copy of a header rather than the last one, which a real server shows.
     */
    public function testTheReaderKeepsEveryCopyOfARepeatedHeader(): void
    {
        $root = $this->createTemporaryDirectory('upload-headers');
        file_put_contents($root . '/router.php', "<?php\nheader('Content-Security-Policy: " . str_replace("'", "\\'", Response::CONTENT_SECURITY_POLICY) . "');\nheader('Content-Security-Policy: upgrade-insecure-requests', false);\nheader('X-Content-Type-Options: nosniff');\nprint 'home';\n");
        [$server, $port] = $this->startBuiltInServer($root, $root . '/router.php');
        try {
            fclose($this->connect($port));
            $answer = new UploadLiveCheck(self::config())->fetch("http://127.0.0.1:{$port}/");
        } finally {
            $this->stopBuiltInServer($server);
        }

        self::assertSame(200, $answer['status'], $answer['error']);
        self::assertSame([Response::CONTENT_SECURITY_POLICY, 'upgrade-insecure-requests'], $answer['headers']['content-security-policy'] ?? null);
        self::assertSame(['nosniff'], $answer['headers']['x-content-type-options'] ?? null);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function policiesThatPass(): iterable
    {
        yield 'the website\'s own alone' => [[Response::CONTENT_SECURITY_POLICY]];
        yield 'the host\'s upgrade after it, as Hostinger sends it' => [[Response::CONTENT_SECURITY_POLICY, 'upgrade-insecure-requests']];
        yield 'the host\'s upgrade before it' => [['upgrade-insecure-requests', Response::CONTENT_SECURITY_POLICY]];
        yield 'both in one header' => [[Response::CONTENT_SECURITY_POLICY . ', upgrade-insecure-requests']];
        yield 'its directives in another order and spacing' => [["form-action 'self';base-uri 'none' ;  frame-ancestors 'none'; img-src data: 'self'; default-src 'self';"]];
    }

    /**
     * @param list<string> $policies
     */
    #[DataProvider('policiesThatPass')]
    public function testTheWebsitesOwnPolicyPassesBesideAnUpgradeTheHostAdds(array $policies): void
    {
        $lines = $this->homePolicyLines($policies);

        self::assertContains("ok    The home page sends the website's own Content-Security-Policy, with frame-ancestors 'none'.", $lines);
        self::assertSame([], array_values(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'FAIL'))));
        self::assertSame(count($policies) > 1 || str_contains($policies[0], ','), in_array('note  The host adds a second Content-Security-Policy, upgrade-insecure-requests, which only asks the browser to fetch over HTTPS what a page names by http://.', $lines, true));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function policiesThatFail(): iterable
    {
        $own = Response::CONTENT_SECURITY_POLICY;

        yield 'none' => [[], 'sends no Content-Security-Policy'];
        yield 'only the host\'s upgrade' => [['upgrade-insecure-requests'], "it lacks frame-ancestors 'none'"];
        yield 'the website\'s without frame-ancestors' => [[str_replace(" frame-ancestors 'none';", '', $own), 'upgrade-insecure-requests'], "it lacks frame-ancestors 'none'"];
        yield 'frames allowed from anywhere' => [[str_replace("frame-ancestors 'none'", 'frame-ancestors *', $own)], "it has frame-ancestors * rather than frame-ancestors 'none'"];
        yield 'scripts allowed from anywhere' => [[$own . '; script-src *'], 'it adds script-src *'];
        yield 'a second policy that keeps out more' => [[$own, "default-src 'none'"], "a second Content-Security-Policy, default-src 'none'"];
    }

    /**
     * @param list<string> $policies
     */
    #[DataProvider('policiesThatFail')]
    public function testAPolicyThatIsMissingWeakerOrMoreFails(array $policies, string $named): void
    {
        $failed = array_values(array_filter($this->homePolicyLines($policies), static fn(string $line): bool => str_starts_with($line, 'FAIL')));

        self::assertCount(1, $failed);
        self::assertStringContainsString($named, $failed[0]);
        self::assertStringContainsString('Content-Security-Policy', $failed[0]);
    }

    /**
     * A PHP for Windows without `curl.cainfo` refuses every HTTPS request, and the answer it never got is HTTP
     * 0, which said nothing about whether the web server follows a link.
     */
    public function testALinkTestWhoseRequestFailedHereSaysWhyAndPicksNoSwitch(): void
    {
        [$config] = $this->fakeHost(UploadSite::Presets, facts: "folder: there\nfolder-owner: you\nparent-writable: yes\nweb-root: folder\n");
        $failed   = new UploadLiveCheck($config, static fn(string $url): array => ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'SSL certificate problem: unable to get local issuer certificate']);
        $run      = new UploadRun($config, self::REPOSITORY, ['link-test' => true], 1_795_000_000, $failed, static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->probe();
        ob_end_clean();

        $symlink = (string) array_find($run->out, static fn(string $line): bool => str_starts_with($line, 'Symlink:'));
        self::assertSame(0, $code);
        self::assertStringStartsWith('Symlink: not known. The request for https://example.com/tabularr-link-', $symlink);
        self::assertStringContainsString('failed on this computer: SSL certificate problem: unable to get local issuer certificate.', $symlink);
        self::assertStringContainsString('--ca-file=FILE', $symlink);
        self::assertStringContainsString('Keep the switch as it is', $symlink);
        self::assertStringNotContainsString('rename', $symlink);
        self::assertStringNotContainsString('HTTP 0', implode("\n", $run->out));
    }

    public function testALinkTestTheWebServerAnsweredStillPicksASwitch(): void
    {
        [$config] = $this->fakeHost(UploadSite::Presets, facts: "folder: there\nfolder-owner: you\nparent-writable: yes\nweb-root: folder\n");
        $refused  = new UploadLiveCheck($config, static fn(string $url): array => ['status' => 403, 'headers' => [], 'body' => '', 'error' => '']);
        $run      = new UploadRun($config, self::REPOSITORY, ['link-test' => true], 1_795_000_000, $refused, static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $run->probe();
        ob_end_clean();

        self::assertContains('Symlink: not possible. The web server answered HTTP 403 through a link, so use switch: rename.', $run->out);
    }

    /** A check that reached nothing knows nothing about the upload, so it says so and offers no rollback. */
    public function testALiveCheckThatReachedNothingSaysWhyInOneLine(): void
    {
        [$config] = $this->fakeHost(UploadSite::Site);
        $failed   = new UploadLiveCheck($config, static fn(string $url): array => ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'SSL certificate problem: unable to get local issuer certificate']);
        $run      = new UploadRun($config, self::REPOSITORY, [], 1_795_000_000, $failed, static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $code = $run->check();
        ob_end_clean();

        self::assertSame(1, $code);
        self::assertSame(['  FAIL  ' . UploadLiveCheck::UNREAD . ' ' . UploadLiveCheck::failure('https://example.com/', 'SSL certificate problem: unable to get local issuer certificate')], $run->out);
        self::assertStringContainsString('--ca-file=FILE', $run->out[0]);
        self::assertStringNotContainsString('HTTP 0', $run->out[0]);
    }

    /**
     * The website classes come through `autoload-dev`, so a checkout whose `vendor/` is older than them
     * stopped with PHP's own fatal error in the middle of a step, which said nothing of what to do.
     */
    public function testACheckoutWhoseVendorLacksTheWebsiteClassesIsToldToRunComposerInstall(): void
    {
        $checkout = $this->createTemporaryDirectory('upload-old-vendor');
        mkdir($checkout . '/tools');
        foreach (['upload-website.php', 'upload-website-core.php', 'prepare-release-core.php'] as $file) {
            copy(self::REPOSITORY . '/tools/' . $file, $checkout . '/tools/' . $file);
        }
        $settings = $checkout . '/website-upload.json';
        file_put_contents($settings, (string) json_encode(['websites' => ['presets' => self::settings()]]));
        $run = static function () use ($checkout, $settings): array {
            $process = proc_open([PHP_BINARY, $checkout . '/tools/upload-website.php', 'presets', 'status', '--dry-run', '--config=' . $settings], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), trim($out)];
        };

        [$code, $out] = $run();
        self::assertSame(1, $code, $out);
        self::assertStringStartsWith('Run composer install in ', $out);
        self::assertStringEndsWith(' and then this command again, because the checkout has no vendor/.', $out);

        // A vendor/ of 2026-11-02 loads Tabularr's own classes and none of the websites'.
        mkdir($checkout . '/vendor');
        file_put_contents($checkout . '/vendor/autoload.php', "<?php\n\$loader = require " . var_export(realpath(self::REPOSITORY . '/vendor/autoload.php'), true) . ";\n\$loader->unregister();\nspl_autoload_register(static function (string \$class) use (\$loader): void {\n    if (preg_match('/^(PresetSite|FeedbackSite|Site)\\\\\\\\/', \$class) !== 1) {\n        \$loader->loadClass(\$class);\n    }\n});\nreturn \$loader;\n");
        [$code, $out] = $run();
        self::assertSame(1, $code, $out);
        self::assertStringNotContainsString('Fatal error', $out);
        self::assertStringStartsWith('Run composer install in ', $out);
        self::assertStringEndsWith(', because its vendor/ was installed before the class PresetSite\Host\HostCheck that this command needs.', $out);
        self::assertStringNotContainsString("\n", $out, 'One sentence on one line.');
    }

    /**
     * The command takes `site runtimes`, which looks for the pinned runtimes on this PC before it sends anything,
     * and its dry run of `check` says that it reads the address of each pinned runtime.
     */
    public function testTheCommandTakesSiteRuntimesAndItsCheckReadsTheRuntimes(): void
    {
        $dir      = $this->createTemporaryDirectory('upload-runtimes-command');
        $settings = $dir . '/website-upload.json';
        file_put_contents($settings, (string) json_encode(['websites' => ['site' => ['runtimes' => [$dir]] + self::settings()]]));
        $run = static function (string ...$words) use ($settings): array {
            $process = proc_open([PHP_BINARY, self::REPOSITORY . '/tools/upload-website.php', ...array_values($words), '--dry-run', '--config=' . $settings], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), $out];
        };

        [$code, $out] = $run('site', 'runtimes');
        self::assertStringNotContainsString('Usage:', $out);
        self::assertStringContainsString('1. Find the runtimes on this PC', $out);
        if ($code === 1) {
            // A checkout whose build caches lack a pinned file stops before anything is sent.
            self::assertStringContainsString('These pinned runtime files are not on this PC, so nothing was uploaded', $out);
        } else {
            self::assertSame(0, $code, $out);
        }

        [$code, $out] = $run('site', 'check');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('/updates.json, and the address of each pinned runtime.', $out);
    }

    public function testTheCaFileOptionWinsOverTheSettingAndMustBeAFile(): void
    {
        $file = $this->createTemporaryDirectory('upload-ca') . '/website-upload.json';
        $ca   = dirname($file) . '/ca.pem';
        file_put_contents($ca, "certificates\n");
        file_put_contents($file, (string) json_encode(['websites' => ['site' => ['ca' => dirname($file) . '/missing.pem'] + self::settings()]]));

        $named = UploadConfig::load($file, UploadSite::Site);
        self::assertIsString($named);
        self::assertStringContainsString('missing.pem, which is no file here', $named);
        $given = UploadConfig::load($file, UploadSite::Site, $ca);
        self::assertInstanceOf(UploadConfig::class, $given);
        self::assertSame($ca, $given->ca);
        self::assertStringContainsString("'ca-file'", (string) file_get_contents(self::REPOSITORY . '/tools/upload-website.php'));
    }

    /**
     * @return iterable<string, array{UploadSite}>
     */
    public static function sites(): iterable
    {
        foreach (UploadSite::cases() as $site) {
            yield $site->name => [$site];
        }
    }

    public function testRollbackGoesWhereTheHostsHistorySaysAndSaysItIsOne(): void
    {
        [$config, $log] = $this->fakeHost(UploadSite::Site, "live: 20261201T000200Z-c\nbefore: 20261201T000000Z-a\nupload: 20261201T000000Z-a older\nupload: 20261201T000100Z-b older\nupload: 20261201T000200Z-c live\n");
        $run = new UploadRun($config, self::REPOSITORY, [], 1_795_000_000, $this->answers([]), static function (int $seconds): void {}, runtimes: self::noRuntimes());

        ob_start();
        $run->rollback();
        ob_end_clean();

        $sent = (string) file_get_contents($log);
        self::assertStringContainsString('sh -s -- verify domains/example.com domains/example.com.uploads public_html symlink none 20261201T000000Z-a', $sent);
        self::assertStringContainsString('sh -s -- switch domains/example.com domains/example.com.uploads public_html symlink none 20261201T000000Z-a 3 back', $sent);
    }

    public function testThePhpCheckAsksAgainWhilePhpStillLooksInTheUploadBefore(): void
    {
        [$config] = $this->fakeHost(UploadSite::Site);
        $probes = 0;
        $live   = $this->answers(['tabularr-php-' => static function () use (&$probes): array {
            return ++$probes < 3
                ? ['status' => 404, 'headers' => [], 'body' => '', 'error' => '']
                : ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['php' => '8.5.13', 'extensions' => ['mbstring' => true]]), 'error' => ''];
        }]);
        $slept = [];
        $run   = new UploadRun($config, self::REPOSITORY, ['to' => '20261201T000100Z-b'], 1_795_000_000, $live, static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        }, self::noRuntimes());

        ob_start();
        $run->switch();
        ob_end_clean();

        self::assertSame([10, 10], $slept);
        self::assertContains('  PHP 8.5.13.', $run->out);
    }

    public function testTheProbeReportsEveryExtensionPhpHasLoaded(): void
    {
        $script = (string) file_get_contents(self::REPOSITORY . '/tools/upload-website-remote.sh');
        self::assertSame(1, preg_match("~<<'PHP'[^\\n]*\\n(.*?)\\nPHP\\n~s", $script, $match));
        $probe = $this->createTemporaryDirectory('upload-probe') . '/tabularr-php-0.php';
        file_put_contents($probe, $match[1] ?? '');

        $answer = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe)), true);

        self::assertIsArray($answer);
        self::assertIsArray($answer['extensions'] ?? null);
        self::assertTrue($answer['extensions']['core'] ?? false, 'An extension outside a fixed list is never reported.');
        self::assertTrue($answer['extensions']['json'] ?? false);
    }

    /**
     * A stamped tree as a builder leaves it, with further files by their path.
     *
     * @param array<string, string> $more
     */
    private function stampedTree(array $more): string
    {
        $tree = $this->createTemporaryDirectory('upload-stamped');
        foreach (['data/release.json' => '{"commit": "abc", "preview": false}', 'public_html/.htaccess' => '', ...$more] as $path => $content) {
            @mkdir(dirname($tree . '/' . $path), 0o777, true);
            file_put_contents($tree . '/' . $path, $content);
        }

        return $tree;
    }

    /**
     * Settings whose ssh is a PHP script that answers like the host and logs each remote command.
     *
     * @param array<string, mixed> $settings What differs from `settings()`.
     * @param string               $facts    What the host's facts answer.
     * @param string               $check    What a host check prints. A line with FAIL makes it exit 1.
     * @param string               $verify   What the host's check of an upload before a switch prints.
     * @return array{UploadConfig, string}
     */
    private function fakeHost(UploadSite $site, string $status = "live: 20261201T000000Z-a\n", array $settings = [], string $facts = "folder: there\n", string $check = "ok    Everything is in place.\n", string $verify = "verified: x\n", string $runtimes = '', string $runtime = "runtime: x kept\n"): array
    {
        $folder = $this->createTemporaryDirectory('upload-fake');
        $log    = $folder . '/sent.log';
        file_put_contents($folder . '/runtimes.txt', $runtimes);
        file_put_contents($folder . '/runtime.txt', $runtime);
        file_put_contents($folder . '/status.txt', $status);
        file_put_contents($folder . '/verify.txt', $verify);
        file_put_contents($folder . '/facts.txt', $facts);
        file_put_contents($folder . '/check.txt', $check);
        file_put_contents($folder . '/ssh.php', <<<'PHP'
            <?php
            $remote = (string) end($argv);
            file_put_contents(__DIR__ . '/sent.log', $remote . "\n", FILE_APPEND);
            if (str_starts_with($remote, 'php ')) {
                $check = (string) file_get_contents(__DIR__ . '/check.txt');
                print $check;
                exit(str_contains($check, 'FAIL') ? 1 : 0);
            }
            if (str_starts_with($remote, 'sh -s -- runtime ')) {
                $answer = (string) file_get_contents(__DIR__ . '/runtime.txt');
                print $answer;
                exit(str_contains($answer, 'refused') ? 1 : 0);
            }
            if (str_contains($remote, 'cat > ') && str_contains($remote, '/.incoming/runtime-')) {
                exit(0);
            }
            $answers = ['sh -s -- runtimes' => (string) file_get_contents(__DIR__ . '/runtimes.txt'), 'sh -s -- status' => (string) file_get_contents(__DIR__ . '/status.txt'), 'sh -s -- verify' => (string) file_get_contents(__DIR__ . '/verify.txt'), 'sh -s -- facts' => (string) file_get_contents(__DIR__ . '/facts.txt'), 'sh -s -- probe' => "probe: x\n", 'sh -s -- switch' => "switched: a to b\n"];
            foreach ($answers as $start => $answer) {
                if (str_starts_with($remote, $start)) {
                    print $answer;
                    exit(0);
                }
            }
            if (str_contains($remote, 'cat >')) {
                print "cat: write error: No space left on device\n";
                exit(1);
            }
            exit(0);
            PHP);
        $config = UploadConfig::fromArray($site, ['ssh' => PHP_BINARY] + $settings + self::settings(), ['ssh_options' => [$folder . '/ssh.php']]);
        self::assertInstanceOf(UploadConfig::class, $config);

        return [$config, $log];
    }

    /**
     * A live check whose answers come from closures by the start of the path, and 404 for the rest.
     *
     * @param array<string, Closure(): array{status: int, headers: array<string, list<string>>, body: string, error: string}> $answers
     */
    private function answers(array $answers): UploadLiveCheck
    {
        return new UploadLiveCheck(self::config(), static function (string $url) use ($answers): array {
            $path = substr((string) parse_url($url, PHP_URL_PATH), 1);
            foreach ($answers as $start => $answer) {
                if (str_starts_with($path, $start)) {
                    return $answer();
                }
            }

            return ['status' => 404, 'headers' => [], 'body' => '', 'error' => ''];
        });
    }

    /**
     * Runs `switch` with these options on a preset host that holds the preview build `$preview` and says so.
     *
     * @param array<string, string|true> $options
     * @return array{int, string, string} The exit code, what the command printed, and what it sent the host.
     */
    private function switchToPreview(string $preview, array $options): array
    {
        $php = ['tabularr-php-' => static fn(): array => ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['php' => '8.5.13', 'extensions' => array_fill_keys(HostCheck::EXTENSIONS, true)]), 'error' => '']];
        [$config, $log] = $this->fakeHost(UploadSite::Presets, "live: 20261201T000000Z-a\nupload: {$preview} newer preview\n", facts: "folder: there\naccounts: config there\n", verify: "verified: x\npreview: yes\n");
        $run = new UploadRun($config, self::REPOSITORY, $options, 1_795_000_000, $this->answers($php), static function (int $seconds): void {}, runtimes: self::noRuntimes());
        ob_start();
        $code = $run->switch();
        ob_end_clean();

        return [$code, implode("\n", $run->out), is_file($log) ? (string) file_get_contents($log) : ''];
    }

    /**
     * The live check's lines about the policy, when the home page carries these copies of the header.
     *
     * @param list<string> $policies
     * @return list<string>
     */
    private function homePolicyLines(array $policies): array
    {
        $lines = $this->answers(['' => static fn(): array => ['status' => 200, 'headers' => $policies === [] ? [] : ['content-security-policy' => $policies], 'body' => '', 'error' => '']])->check('');

        return array_values(array_filter($lines, static fn(string $line): bool => str_contains($line, 'Content-Security-Policy')));
    }

    /** No pinned runtime, for the runs whose test is about something else. */
    private static function noRuntimes(): UploadRuntimes
    {
        return new UploadRuntimes([], []);
    }

    /**
     * Two pins of a FrankenPHP 9.9.9, a Windows zip and a macOS runtime, as `UploadRuntimes::fromRepository` reads them.
     *
     * @return list<array{name: string, asset: string, sha256: string}>
     */
    private static function pins(): array
    {
        return [
            ['name' => 'frankenphp-9.9.9-windows-x86_64.zip', 'asset' => 'frankenphp-windows-x86_64.zip', 'sha256' => hash('sha256', 'the windows zip')],
            ['name' => 'frankenphp-9.9.9-tabularr-mac-arm64', 'asset' => 'frankenphp-mac-arm64', 'sha256' => hash('sha256', 'the mac runtime')],
        ];
    }

    /** A folder that holds both pinned files of `pins()`. */
    private function runtimeFolder(): string
    {
        $folder = $this->createTemporaryDirectory('upload-runtimes');
        file_put_contents($folder . '/frankenphp-9.9.9-windows-x86_64.zip', 'the windows zip');
        file_put_contents($folder . '/frankenphp-9.9.9-tabularr-mac-arm64', 'the mac runtime');

        return $folder;
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(): array
    {
        return ['host' => 'example.com', 'port' => 65002, 'user' => 'u123456789', 'folder' => 'domains/example.com', 'web_root' => 'public_html', 'switch' => 'symlink', 'url' => 'https://example.com', 'keep' => 3];
    }

    private static function config(): UploadConfig
    {
        $config = UploadConfig::fromArray(UploadSite::Site, self::settings(), []);
        self::assertInstanceOf(UploadConfig::class, $config);

        return $config;
    }

    /**
     * Each entry of a tar by its path, with its mode and content, reading pax path records.
     *
     * @return array<string, array{int, string}>
     */
    private static function entries(string $tar): array
    {
        $entries = [];
        $next    = null;
        for ($at = 0; $at + 512 <= strlen($tar) && $tar[$at] !== "\0";) {
            $header = substr($tar, $at, 512);
            $size   = (int) octdec(trim(substr($header, 124, 12), " \0"));
            $body   = substr($tar, $at + 512, $size);
            $sum    = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)) ?: []);
            self::assertSame($sum, (int) octdec(trim(substr($header, 148, 8), " \0")), 'A header has a wrong checksum.');
            $at += 512 + (int) ceil($size / 512) * 512;
            if ($header[156] === 'x') {
                self::assertSame(1, preg_match('/^(\d+) path=(.*)\n$/sD', $body, $record));
                self::assertSame(strlen($body), (int) ($record[1] ?? 0));
                $next = $record[2] ?? '';
                continue;
            }
            $prefix = rtrim(substr($header, 345, 155), "\0");
            $name   = rtrim(substr($header, 0, 100), "\0");
            $path   = $next ?? ($prefix === '' ? $name : $prefix . '/' . $name);
            $next   = null;
            $entries[$path] = [(int) octdec(trim(substr($header, 100, 8), " \0")), $body];
        }

        return $entries;
    }
}

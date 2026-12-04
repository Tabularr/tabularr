<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Adblock\AdblockRuleSet;
use Tests\Support\Web\RegisteredRoutes;

/**
 * No file the app serves and no route it registers is blocked by a common ad-block list.
 *
 * A blocked ES module fails every module that imports it, so one blocked file stops all of
 * the app's JavaScript in a browser running uBlock Origin or Brave Shields. The rules are
 * `tests/Fixtures/adblock-request-rules.txt`, which `tools/record-adblock-rules.php` writes.
 * A failure names the rule, and the fix is a file or route name the rule does not match.
 */
final class AdblockRequestCoverageTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';
    private const string FIXTURE = self::REPO_ROOT . '/tests/Fixtures/adblock-request-rules.txt';
    private const string ORIGIN = 'http://127.0.0.1:7676';

    /** Request types by file extension, in the names `AdblockRule::appliesTo()` takes. */
    private const array TYPES = [
        'js'    => 'script',
        'mjs'   => 'script',
        'css'   => 'stylesheet',
        'png'   => 'image',
        'jpg'   => 'image',
        'jpeg'  => 'image',
        'gif'   => 'image',
        'svg'   => 'image',
        'webp'  => 'image',
        'avif'  => 'image',
        'ico'   => 'image',
        'woff'  => 'font',
        'woff2' => 'font',
        'ttf'   => 'font',
        'otf'   => 'font',
        'eot'   => 'font',
        'wasm'  => 'xmlhttprequest',
        'json'  => 'xmlhttprequest',
    ];

    private static ?AdblockRuleSet $rules = null;

    public function testTheFixtureStillBlocksTheModuleNameThatBrokeTheApp(): void
    {
        $rule = self::rules()->blockingRule(self::ORIGIN . '/assets/js/app/log-view.js?v=1', 'script');

        self::assertNotNull($rule, 'The fixture must keep the EasyPrivacy rule that blocked log-view.js, or it checks nothing.');
    }

    public function testNoServedFileIsBlocked(): void
    {
        $webRoot = realpath(self::REPO_ROOT . '/web');
        self::assertIsString($webRoot);

        $blocked = [];
        $checked = 0;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webRoot, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || strtolower($file->getExtension()) === 'php') {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($webRoot)));
            $checked++;
            $rule = self::rules()->blockingRule(self::ORIGIN . $path . '?v=1792184471', self::typeOf($path));
            if ($rule !== null) {
                $blocked[] = $path . '  blocked by  ' . $rule->text;
            }
        }

        self::assertGreaterThan(500, $checked, 'The walk of web/ found too few files to be the real asset tree.');
        self::assertSame([], $blocked, "Rename these files so the ad-block rule no longer matches them:\n" . implode("\n", $blocked));
    }

    public function testNoRegisteredRouteIsBlocked(): void
    {
        $blocked = [];
        $routes = RegisteredRoutes::all();
        foreach ($routes as $route) {
            $path = (string) preg_replace('/\{[^}]+}/', '1', $route['path']);
            $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'xmlhttprequest';
            $rule = self::rules()->blockingRule(self::ORIGIN . $path, $type);
            if ($rule !== null) {
                $blocked[] = $route['method'] . ' ' . $route['path'] . '  blocked by  ' . $rule->text;
            }
        }

        self::assertGreaterThan(100, count($routes), 'The route table read back too few routes to be the real one.');
        self::assertSame([], $blocked, "Rename these routes so the ad-block rule no longer matches them:\n" . implode("\n", $blocked));
    }

    private static function typeOf(string $path): string
    {
        return self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'other';
    }

    private static function rules(): AdblockRuleSet
    {
        if (self::$rules === null) {
            $lines = file(self::FIXTURE, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($lines, 'Run php tools/record-adblock-rules.php to write ' . self::FIXTURE . '.');
            $recorded = array_filter($lines, static fn(string $line): bool => $line !== '' && $line[0] !== '!');
            self::$rules = AdblockRuleSet::fromLines($lines);
            self::assertGreaterThan(1000, count($recorded), 'The fixture holds too few rules to be a recorded list.');
            self::assertCount(count($recorded), self::$rules->rules(), 'Every recorded fixture line must parse as a rule.');
        }

        return self::$rules;
    }
}

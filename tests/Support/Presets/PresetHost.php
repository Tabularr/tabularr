<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use PHPUnit\Framework\Assert;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Preset;
use PresetSite\Host\AccountSite;
use PresetSite\Host\HostConfig;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\View\Pages;
use Site\Http\Request;
use Site\Http\Response;
use Site\View\SiteUrls;

/**
 * The preset website with an operator's config, over a catalog of one preset for each kind, with a stub of GitHub
 * beside it. It acts as one browser, which keeps the cookies it is given.
 *
 * @phpstan-import-type PresetArray from Preset
 * @phpstan-import-type CatalogArray from Catalog
 */
final class PresetHost
{
    public const string URL = 'https://presets.tabularr.com';

    /** 2026-12-01 19:00 UTC. */
    public const int NOW = 1_796_151_600;

    public readonly GitHubStub $github;

    public readonly StubTransport $http;

    public readonly DoorTransport $draws;

    public Switches $switches;

    public bool $open = false;

    public int $now = self::NOW;

    public string $address = '203.0.113.7';

    /** What the browser says it is, and where a page it opens was asked from. */
    public string $agent = 'Mozilla/5.0';
    public string $from = 'same-origin';

    /** The release of the upload. */
    public string $version = '0.1.0-beta';

    /** @var array<string, string> The browser's cookies. */
    public array $cookies = [];

    /** @var array<string, array<string, string>> The cookies of the people whose browser it is not at the moment. */
    private array $browsers = [];
    private string $login = '';

    /** @var array<string, string> The secret the site is configured with, when a test changes it. */
    public array $githubConfig = [];

    /**
     * @param string                $root     A folder for the log, which holds the operator's `private` folder.
     * @param array<string, string> $database The config's section `database`.
     */
    public function __construct(
        private readonly string $root,
        private readonly array $database,
    ) {
        $this->github   = new GitHubStub(self::URL . '/sign-in/callback');
        $this->http     = new StubTransport($this->github, self::NOW);
        $this->draws    = new DoorTransport($root, self::NOW);
        $this->switches = new Switches();
    }

    public function config(): HostConfig
    {
        $config = HostConfig::fromJson(json_encode([
            'url'             => self::URL,
            'open'            => $this->open,
            'operator_github_id' => GitHubStub::USERS['operator-example']['id'],
            'database'        => $this->database,
            'github'          => $this->githubConfig + ['client_id' => GitHubStub::CLIENT_ID, 'client_secret' => GitHubStub::CLIENT_SECRET, 'webhook_secret' => GitHubStub::WEBHOOK_SECRET],
        ], JSON_THROW_ON_ERROR));

        return $config instanceof HostConfig ? $config : Assert::fail($config);
    }

    /** The presets that come with the app, as the build prepared them. */
    public function catalog(): Catalog
    {
        return Catalog::fromArray($this->root, $this->catalogData());
    }

    /**
     * @return CatalogArray
     */
    public function catalogData(): array
    {
        return ['version' => $this->version, 'files' => 40, 'assets' => '/preview-assets/0123456789', 'sections' => ['guides'], 'presets' => self::presets()];
    }

    /** Takes the browser of a person, who signs in there the first time. Each person keeps a browser of their own. */
    public function be(string $login): void
    {
        $this->browsers[$this->login] = $this->cookies;
        $this->login                  = $login;
        $this->cookies                = $this->browsers[$login] ?? [];
        if ($login !== '' && $this->cookies === []) {
            $this->signIn($login);
        }
    }

    /** Has a preset checked. */
    public function check(string $json): Response
    {
        return $this->post('/submit', ['form' => $this->formToken(), 'preset' => $json]);
    }

    /**
     * Sends the draft.
     *
     * @param array<string, string> $fields The fields that differ from a form that is taken.
     */
    public function sendDraft(array $fields = []): Response
    {
        preg_match('/name="draft" value="([0-9a-f]{64})"/', $this->get('/submit')->body, $mark);

        return $this->post('/submit/send', $fields + ['draft' => $mark[1] ?? '', 'form' => $this->formToken(), 'name' => 'Quiet Quality', 'category' => 'Video', 'description' => 'Outlines each source.', 'words' => '', 'license' => 'CC0-1.0', 'own' => '1']);
    }

    /**
     * Opens a page.
     *
     * @phpstan-impure
     */
    public function get(string $path): Response
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $values);
        $query = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $query[$key] = $value;
            }
        }

        return $this->send(new WebRequest(new Request('GET', (string) parse_url($path, PHP_URL_PATH), $query), [], $this->cookies, ['user-agent' => $this->agent, 'sec-fetch-site' => $this->from], $this->address));
    }

    /**
     * Sends a form.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $headers The headers that differ from what a browser sends for a form of this site.
     */
    public function post(string $path, array $fields = [], array $headers = [], string $body = ''): Response
    {
        $headers += ['content-type' => 'application/x-www-form-urlencoded', 'origin' => self::URL, 'sec-fetch-site' => 'same-origin', 'user-agent' => $this->agent];

        return $this->send(new WebRequest(new Request('POST', $path), $fields, $this->cookies, $headers, $this->address, strlen(http_build_query($fields)) + strlen($body), $body));
    }

    /** Starts a sign-in and answers GitHub's address. */
    public function startSignIn(string $leadsTo = ''): string
    {
        $response = $this->post('/sign-in', $leadsTo === '' ? [] : ['to' => $leadsTo]);

        return $response->headers['Location'] ?? Assert::fail('The sign-in did not start: ' . $response->status);
    }

    /** Signs in and answers the site's last answer. */
    public function signIn(string $login, bool $isAllowed = true): Response
    {
        return $this->get($this->allow($this->startSignIn(), $login, $isAllowed));
    }

    /** Allows or refuses a sign-in at GitHub, and answers where GitHub leads back to. */
    public function allow(string $url, string $login, bool $isAllowed = true): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return substr($this->github->authorize($query, $login, $this->now, $isAllowed), strlen(self::URL));
    }

    /** The value every form of a page carries. */
    public function formToken(string $path = '/account'): string
    {
        return preg_match('/name="form" value="([0-9a-f]{64})"/', $this->get($path)->body, $match) === 1 ? $match[1] : Assert::fail("{$path} holds no form.");
    }

    /** What the site wrote down. */
    public function log(): string
    {
        return implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob($this->root . '/' . SiteLog::FOLDER . '/*') ?: []));
    }

    /** Moves the time on, for the site and for GitHub. */
    public function wait(int $seconds): void
    {
        $this->now      += $seconds;
        $this->http->now = $this->now;
        $this->draws->now = $this->now;
    }

    /**
     * @return list<PresetArray>
     */
    private static function presets(): array
    {
        return array_map(static fn(string $kind, string $id): array => [
            'id' => $id, 'slug' => 'a-template', 'kind' => $kind, 'name' => 'A Template', 'category' => 'Video', 'description' => 'It shows.', 'file' => $kind . '-preset-a-template.json', 'json' => '{}',
            'made_with' => 'Tabularr 0.1.0-beta', 'search' => 'a template', 'matches' => null, 'marks' => 0, 'rules' => [], 'columns' => [], 'empty' => [],
        ], ['column', 'filter', 'style'], ['00000001', '00000002', '00000003']);
    }

    private function send(WebRequest $request): Response
    {
        $repository = dirname(__DIR__, 3);
        $pages      = new Pages($repository . '/site/templates', $repository . '/presets/templates', $this->catalog(), new SiteUrls(SiteUrls::PRESETS));
        $response   = AccountSite::of($this->root, $this->config(), $this->switches, $this->http, $this->draws, new SiteLog($this->root, $this->now), $pages, $this->now)->handle($request);
        foreach ($response->cookies as $cookie) {
            if (preg_match('/^([^=]+)=([^;]*);.*Max-Age=(\d+)/', $cookie, $m) === 1) {
                $this->cookies[$m[1]] = $m[2];
                if ($m[3] === '0') {
                    unset($this->cookies[$m[1]]);
                }
            }
        }

        return $response;
    }
}

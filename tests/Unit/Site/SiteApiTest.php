<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Auth\ApiTokenService;
use App\Web\Api\V1\Http\ErrorCode;
use PHPUnit\Framework\TestCase;
use Site\Api\ApiBuilder;
use Site\Api\ApiReference;
use Site\Api\RequestSamples;
use Site\Content\PlaceholderMarks;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Http\Response;
use Site\SiteApp;
use Site\View\Html;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds the API reference to the description: a page per operation, its samples and examples,
 * and the lists the Start here pages place.
 */
final class SiteApiTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    private const string SPEC = __DIR__ . '/../../../api/openapi.json';

    private ?SiteApp $app = null;

    /** @var array<string, Response> */
    private array $responses = [];

    public function testEveryOperationHasOneMenuEntry(): void
    {
        $data  = SiteData::load(self::SITE);
        $pages = array_values(array_filter($data->menu()->pages('api'), static fn($page): bool => $page->method !== ''));

        $ids = [];
        foreach (self::specOperations() as $id => $operation) {
            $ids[] = ApiReference::file($id);
        }
        self::assertSame($ids, array_map(static fn($page): string => $page->file, $pages));
        self::assertGreaterThan(50, count($pages), 'The reference holds too few operations to have read the description.');

        $urls = array_map(static fn($page): string => $page->url(), $data->menu()->pages('api'));
        self::assertSame(array_values(array_unique($urls)), $urls, 'Two API pages share a URL.');
    }

    /** The written Start here group comes first, then one group per tag in the description's order. */
    public function testTheApiMenuStartsWithStartHereAndFollowsTheTags(): void
    {
        $spec = self::spec();
        $tags = array_map(static fn(array $tag): string => ApiBuilder::slug($tag['name']), $spec['tags']);

        $groups = array_map(static fn($group): string => $group->slug, SiteData::load(self::SITE)->menu()->groups('api'));

        self::assertSame(['start-here', ...$tags], $groups);
    }

    public function testASectionLinkOpensTheOverview(): void
    {
        $response = $this->get('/api');

        self::assertSame(302, $response->status);
        self::assertSame('/api/start-here/overview', $response->headers['Location']);
    }

    /**
     * Every operation renders with both samples and an example of each success, and only an
     * answer with no JSON body, a deletion or a download, goes without one.
     */
    public function testEveryOperationRendersWithItsSamplesAndExamples(): void
    {
        $data = SiteData::load(self::SITE);
        foreach (self::specOperations() as $id => $operation) {
            $page = $data->menu()->findFile(ApiReference::file($id));
            self::assertNotNull($page, $id . ' has no page.');
            $built = $data->api()->operation($page);
            self::assertNotNull($built);

            $response = $this->get($page->url());
            self::assertSame(200, $response->status, $id . ' does not render.');
            self::assertStringContainsString('<h1>' . Html::e($built['summary']) . '</h1>', $response->body);
            self::assertStringContainsString('data-pane="curl"', $response->body, $id . ' has no curl sample.');
            self::assertStringContainsString('data-pane="python"', $response->body, $id . ' has no Python sample.');

            $hasJson = self::successHasJson($operation);
            self::assertSame($hasJson, $built['examples'] !== [], $id . ($hasJson ? ' answers JSON and shows no example.' : ' shows an example of no body.'));
            foreach ($built['examples'] as $example) {
                self::assertStringContainsString(Html::e($example['summary']), $response->body, $id . ' leaves out the example ' . $example['name'] . '.');
            }
        }
    }

    public function testTheErrorsPageListsEveryCodeWithItsStatus(): void
    {
        $body = $this->get(ApiReference::ERRORS_URL)->body;

        foreach (ErrorCode::cases() as $code) {
            self::assertMatchesRegularExpression('~<tr id="' . $code->value . '">.*?' . $code->status() . '~s', $body, $code->value . ' has no row.');
        }
        self::assertStringContainsString('Task #799 has no failed files to retry.', $body, 'The shared refusals are not shown.');
    }

    public function testTheTokensPageListsEveryScopeWithItsOperations(): void
    {
        $body = $this->get('/api/start-here/tokens-and-scopes')->body;

        foreach (ApiTokenService::SCOPES as $scope) {
            self::assertStringContainsString('<tr id="' . str_replace(':', '-', $scope) . '">', $body, $scope . ' has no row.');
        }
        self::assertStringContainsString('href="/api/jobs/launch-job"', $body);
    }

    public function testAnUnknownListIsAProblem(): void
    {
        $root = $this->writeSite([
            'api/g/_group.md' => self::group('G', 1),
            'api/g/a.md'      => self::page('A', 1, "<!-- api:everything -->\n"),
        ]);

        $problems = $this->contentChecker($root)->check();

        self::assertSame(['api/g/a.md places the list api:everything, and the site has description, errors, error-examples, scopes, envelope, notifications'], $problems);
    }

    public function testAnUnreadableDescriptionBuildsNoOperation(): void
    {
        self::assertSame([], ApiBuilder::build('not json')['groups']);
        self::assertSame([], ApiBuilder::build('[1, 2]')['groups']);
    }

    /**
     * Every notification the description's `webhooks` lists is prepared with the envelope's
     * fields, its `data` fields read through the `allOf` and the `$ref`, and its example.
     */
    public function testEveryNotificationIsPreparedWithItsFieldsAndExample(): void
    {
        $webhooks = ApiBuilder::build((string) file_get_contents(self::SPEC))['webhooks'];
        $spec     = json_decode((string) file_get_contents(self::SPEC), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['webhooks'] ?? null);

        self::assertSame(array_keys($spec['webhooks']), array_column($webhooks, 'type'));
        foreach ($webhooks as $webhook) {
            self::assertSame(['id', 'type', 'apiVersion', 'occurredAt', 'message', 'app', 'data'], array_column($webhook['fields'], 'name'), $webhook['type']);
            self::assertNotSame([], $webhook['dataFields'], $webhook['type']);
            self::assertNotSame([], $webhook['examples'], $webhook['type']);
            self::assertStringContainsString('"type": "' . $webhook['type'] . '"', $webhook['examples'][0]['json']);
        }

        $failed = array_values(array_filter($webhooks, static fn(array $webhook): bool => $webhook['type'] === 'task.failed'))[0] ?? null;
        self::assertNotNull($failed);
        self::assertSame(['task-failed', 'Task Failed'], [$failed['slug'], $failed['summary']]);
        self::assertSame(['string', true], [$failed['fields'][1]['type'], $failed['fields'][1]['required']]);
        self::assertContains('task.failed', $failed['fields'][1]['values']);
        self::assertSame([['job', 'Job'], ['targetPathsAfterRun', 'array of string'], ['stagedCopyVideos', 'object']], array_map(static fn(array $f): array => [$f['name'], $f['type']], $failed['dataFields']));
    }

    /** The Notifications group's page prints the envelope once and every type with its example. */
    public function testTheEventsPageListsEveryNotificationWithItsExample(): void
    {
        $body     = $this->get('/api/notifications/events')->body;
        $webhooks = SiteData::load(self::SITE)->api()->data['webhooks'];

        self::assertStringContainsString('<td><code><span class="code-keep">apiVersion</span></code></td>', $body, 'The envelope is not shown.');
        self::assertStringContainsString('<td><code><span class="code-keep">data</span></code></td><td>object</td>', $body, 'The envelope shows the first type\'s data as every type\'s.');
        foreach ($webhooks as $webhook) {
            self::assertStringContainsString('<h3 id="' . $webhook['slug'] . '">', $body, $webhook['type'] . ' has no heading.');
            self::assertStringContainsString(Html::e($webhook['examples'][0]['summary']), $body, $webhook['type'] . ' leaves out its example.');
        }
    }

    public function testTheCurlSampleQuotesAQueryAndSendsTheBody(): void
    {
        self::assertSame(
            "curl \"http://[[tabularr]]:7676/api/v1/titles?kind=movie\" \\\n  -H \"Authorization: Bearer \$TABULARR_TOKEN\"",
            RequestSamples::curl('GET', '/titles?kind=movie', true, false, null, null, RequestSamples::ANSWER_PAGE),
        );
        self::assertSame(
            "curl -X POST http://[[tabularr]]:7676/api/v1/jobs \\\n"
            . "  -H \"Authorization: Bearer \$TABULARR_TOKEN\" \\\n"
            . "  -H \"Idempotency-Key: 6f1c2a9e\" \\\n"
            . "  -H \"Content-Type: application/json\" \\\n"
            . "  -d '{\n    \"name\": \"It'\\''s\",\n    \"ids\": [1, 2]\n  }'",
            RequestSamples::curl('POST', '/jobs', true, true, 'application/json', (object) ['name' => "It's", 'ids' => [1, 2]], RequestSamples::ANSWER_DATA),
        );
    }

    public function testThePythonSampleReadsTheAnswerItGets(): void
    {
        self::assertSame(
            "import requests\n\npage = requests.get(\n    \"http://[[tabularr]]:7676/api/v1/titles\",\n    params={\"kind\": \"movie\"},\n).json()",
            RequestSamples::python('GET', '/titles?kind=movie', false, false, null, RequestSamples::ANSWER_PAGE),
        );
        self::assertSame(
            "import os, requests\n\nrequests.delete(\n    \"http://[[tabularr]]:7676/api/v1/tags/3\",\n    headers={\n        \"Authorization\": \"Bearer \" + os.environ[\"TABULARR_TOKEN\"],\n    },\n).raise_for_status()",
            RequestSamples::python('DELETE', '/tags/3', true, false, null, RequestSamples::ANSWER_NONE),
        );
        self::assertStringContainsString('stream=True', RequestSamples::python('GET', '/files/1/content', true, false, null, RequestSamples::ANSWER_FILE));
        self::assertStringContainsString("json={\n        \"dryRun\": True,\n        \"paths\": None,\n    },", RequestSamples::python('POST', '/jobs', true, false, (object) ['dryRun' => true, 'paths' => null], RequestSamples::ANSWER_DATA));
    }

    /**
     * A sample's mark that reads two ways names the line of the description's source that holds
     * its value, and a sample whose value no line holds names the sample alone.
     */
    public function testAnAmbiguousPlaceholderMarkInASampleNamesTheSourceLine(): void
    {
        $spec = [
            'tags'  => [['name' => 'Titles']],
            'paths' => ['/titles/{id}' => ['post' => [
                'operationId'    => 'renameTitle',
                'tags'           => ['Titles'],
                'x-example-path' => '/titles/[[id]]',
                'requestBody'    => ['content' => ['application/json' => ['examples' => ['one' => ['value' => ['command' => '[[ -f x ]] && run']]]]]],
                'responses'      => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['examples' => [
                    'ok' => ['summary' => 'Done', 'value' => ['data' => ['path' => 'a[b[0]]']]],
                ]]]]],
            ]]],
        ];
        $source = "paths:\n  /titles/{id}:\n    post:\n      operationId: renameTitle\n"
            . "      x-example-path: /titles/[[id]]\n            command: '[[ -f x ]] && run'\n";

        $problems = PlaceholderMarks::apiProblems(new ApiReference(ApiBuilder::build((string) json_encode($spec))), $source);

        self::assertCount(3, $problems, implode("\n", $problems));
        self::assertStringStartsWith('api/openapi.yaml line 6, line 5 of the curl sample of renameTitle, follows [[ with a space', $problems[0]);
        self::assertStringStartsWith('api/openapi.yaml line 6, line 9 of the Python sample of renameTitle, follows [[ with a space', $problems[1]);
        self::assertStringStartsWith('api/openapi.yaml, line 3 of the example ok of renameTitle, closes ]] with no [[ before it', $problems[2]);
        self::assertSame([], PlaceholderMarks::apiProblems(SiteData::load(self::SITE)->api(), ''));
    }

    private function get(string $path): Response
    {
        $this->app ??= new SiteApp(self::SITE, SiteData::load(self::SITE));

        return $this->responses[$path] ??= $this->app->handle(new Request('GET', $path));
    }

    /**
     * @param array<string, mixed> $operation
     */
    private static function successHasJson(array $operation): bool
    {
        foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $status => $response) {
            if ((int) $status >= 200 && (int) $status < 300 && is_array($response)) {
                return is_array($response['content'] ?? null) && isset($response['content']['application/json']);
            }
        }

        return false;
    }

    /**
     * @return array<string, array<string, mixed>> Each operation by its id, in the description's order.
     */
    private static function specOperations(): array
    {
        $spec   = self::spec();
        $byTag  = [];
        foreach ($spec['tags'] as $tag) {
            $byTag[$tag['name']] = [];
        }
        foreach ($spec['paths'] as $item) {
            foreach ($item as $method => $operation) {
                if (in_array($method, ['get', 'post', 'patch', 'delete'], true)) {
                    $byTag[$operation['tags'][0]][$operation['operationId']] = $operation;
                }
            }
        }

        return array_merge(...array_values($byTag));
    }

    /**
     * @return array{tags: list<array{name: string}>, paths: array<string, array<string, array{operationId: string, tags: list<string>, responses?: array<mixed>}>>}
     */
    private static function spec(): array
    {
        /** @var array{tags: list<array{name: string}>, paths: array<string, array<string, array{operationId: string, tags: list<string>, responses?: array<mixed>}>>} */
        return json_decode((string) file_get_contents(self::SPEC), true, flags: JSON_THROW_ON_ERROR);
    }
}

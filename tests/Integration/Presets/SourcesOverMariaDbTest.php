<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use Tests\Support\Presets\DrawingTree;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\Presets\SamplePresets;

/**
 * Holds over MariaDB who is named as a preset's author in the files that are given, and what is done with the
 * author a sent file names.
 */
final class SourcesOverMariaDbTest extends MariaDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DrawingTree::write($this->tree);
        $this->host->open = true;
        $this->host->be('stranger');
    }

    protected function tearDown(): void
    {
        // Windows deletes no file that is open, and the library is open until its last holder is gone.
        gc_collect_cycles();
    }

    public function testAFileNamesItsAuthorAndItsOwnVersionsLicense(): void
    {
        $id = $this->published(SamplePresets::filter(), ['license' => 'CC-BY-4.0']);
        self::assertSame(['id' => $id, 'author' => 'stranger on GitHub', 'license' => 'CC BY 4.0', 'number' => 1, 'changed' => false], $this->source("/p/{$id}/filter-preset-quiet-quality.json"));

        $this->host->be('stranger');
        $this->host->check(SamplePresets::filter('Only Remuxes', ['web']));
        self::assertSame(303, $this->host->sendDraft(['replaces' => $id])->status);
        $this->approve($id, 2);
        self::assertSame(['CC0 1.0', 2], [$this->source("/p/{$id}/filter-preset-quiet-quality.json")['license'], $this->source("/p/{$id}/filter-preset-quiet-quality.json")['number']]);
        self::assertSame(['CC BY 4.0', 1], [$this->source("/p/{$id}/1.json")['license'], $this->source("/p/{$id}/1.json")['number']], 'An older version’s file names another license.');

        // Copy gives the same text as Download.
        $page = $this->host->get("/p/{$id}/quiet-quality")->body;
        self::assertStringContainsString('&quot;author&quot;: &quot;stranger on GitHub&quot;', $page);
        self::assertSame(['id' => '00000002', 'author' => 'Tabularr', 'license' => 'AGPL-3.0-or-later', 'number' => 1, 'changed' => false], $this->source('/p/00000002/filter-preset-a-template.json'));
        $online = json_decode($this->host->get("/api/2/presets/{$id}.json")->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($online);
        self::assertIsArray($online['preset'] ?? null);
        self::assertIsString($online['preset']['file'] ?? null);
        $file = json_decode($online['preset']['file'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($file);
        self::assertArrayNotHasKey('source', $file, 'What Online asks for changed.');
    }

    public function testNoNameIsKeptInAFileSoADeletedAccountIsInNone(): void
    {
        $id = $this->published(SamplePresets::filter());
        self::assertStringNotContainsString('stranger', implode('', $this->column('SELECT json FROM versions')));
        $this->host->be('stranger');
        $this->host->post('/account/delete', ['form' => $this->host->formToken(), 'presets' => 'leave', 'sure' => '1']);
        $this->host->be('');

        self::assertSame(0, (int) ($this->column("SELECT COUNT(*) FROM people WHERE login = 'stranger'")[0] ?? 1), 'The account is still there.');
        self::assertSame('a former user', $this->source("/p/{$id}/filter-preset-quiet-quality.json")['author']);
        self::assertSame('a former user', $this->source("/p/{$id}/1.json")['author']);
        self::assertStringNotContainsString('stranger', $this->host->get("/p/{$id}/quiet-quality")->body);
    }

    public function testASentFilesSourceIsShownToItsSenderAndTheReviewerAlone(): void
    {
        $id = $this->submitted(SamplePresets::filter(), ['author' => 'mar<b>lowe', 'license' => 'CC BY 4.0', 'id' => 'ffffffff', 'number' => 7], function (): void {
            self::assertStringContainsString('This file says it is by “mar&lt;b&gt;lowe”. Name them in the description if it is based on theirs.', $this->host->get('/submit')->body);
        });
        self::assertStringNotContainsString('lowe', implode('', $this->column('SELECT json FROM versions')), 'The kept file names them.');

        $this->host->be('operator-example');
        $review = $this->host->get("/review/{$id}/1")->body;
        self::assertStringContainsString('The file says it is by “mar&lt;b&gt;lowe”, “CC BY 4.0”. Nobody checked that', $review);
        self::assertStringContainsString('<b>stranger</b>', $review);

        $this->approve($id, 1);
        self::assertSame('stranger on GitHub', $this->source("/p/{$id}/filter-preset-quiet-quality.json")['author'], 'The file’s word replaced its sender.');
        foreach (["/p/{$id}/quiet-quality", '/', "/p/{$id}/filter-preset-quiet-quality.json", "/api/2/presets/{$id}.json", '/api/2/index.json'] as $path) {
            self::assertStringNotContainsString('lowe', $this->host->get($path)->body, $path);
        }
    }

    public function testAFileWithoutASourceSaysNothing(): void
    {
        foreach ([null, 'x', 7, [], ['author' => "\u{200B}"], ['author' => ['x']]] as $none) {
            $this->host->check($this->with(SamplePresets::filter(), $none));
            self::assertStringNotContainsString('This file says it is by', $this->host->get('/submit')->body);
        }
        $this->host->check($this->with(SamplePresets::filter(), ['author' => str_repeat('long ', 2_000)]));
        self::assertMatchesRegularExpression('/This file says it is by “(?:long ?){1,12}”\. Name/', $this->host->get('/submit')->body);
    }

    /**
     * @param array<string, string> $fields
     */
    private function published(string $json, array $fields = []): string
    {
        $this->host->check($json);
        $id = basename($this->host->sendDraft($fields)->headers['Location'] ?? '');
        $this->approve($id, 1);

        return $id;
    }

    /**
     * @param array<string, mixed> $source
     * @param \Closure(): void $seen
     */
    private function submitted(string $json, array $source, \Closure $seen): string
    {
        $this->host->check($this->with($json, $source));
        $seen();

        return basename($this->host->sendDraft()->headers['Location'] ?? '');
    }

    private function approve(string $id, int $number): void
    {
        $this->host->be('operator-example');
        preg_match('~name="mark" value="([0-9a-f]+)"~', $this->host->get("/review/{$id}/{$number}")->body, $mark);
        $said = $this->column("SELECT CONCAT_WS('\t', name, category, description, words) FROM versions WHERE preset = '{$id}' AND number = {$number}")[0] ?? '';
        [$name, $category, $description, $words] = explode("\t", $said) + ['', '', '', ''];
        $answer = $this->host->post("/review/{$id}/{$number}/approve", ['form' => $this->host->formToken(), 'mark' => $mark[1] ?? '', 'name' => $name, 'category' => $category, 'description' => $description, 'words' => $words]);
        self::assertSame('/review', $answer->headers['Location'] ?? $answer->body);
        $this->host->be('');
    }

    private function with(string $json, mixed $source): string
    {
        return json_encode([...(array) json_decode($json, true), 'source' => $source], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private function source(string $path): array
    {
        $file = $this->host->get($path);
        self::assertSame(200, $file->status, $path);
        $data = json_decode($file->body, true, flags: JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> */
        return is_array($data) ? $data['source'] : [];
    }
}

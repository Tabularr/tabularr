<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\FixtureRedactor;
use Tests\Support\Contracts\FixtureSampler;
use Tests\Support\Contracts\FixtureWriter;
use Tests\Support\Contracts\RecordedExchange;

/**
 * {@see FixtureWriter} decides the ORDER of redact-then-sample, and writes the file.
 *
 * Recordings for a throwaway product name are written into the real fixture tree and
 * removed again: the writer's path resolution is part of what is being tested, and a seam
 * added purely to redirect it in a test would be a seam production never uses.
 */
final class FixtureWriterTest extends TestCase
{
    private const string SCRATCH_PRODUCT = 'writer-scratch';

    protected function tearDown(): void
    {
        $directory = ContractFixtureLibrary::directory(self::SCRATCH_PRODUCT);
        $files = glob($directory . '/*.json');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }

        parent::tearDown();
    }

    /**
     *  Redaction runs BEFORE sampling, and the two are not interchangeable.
     *
     * Sampling truncates long free text. Run it first and a secret that straddles the cut
     * is chopped in half, after which the redactor's exact-string match finds nothing and
     * the leading half of the credential is written to the file. Redacting the whole
     * payload first makes the guarantee independent of what the sampler happened to keep.
     */
    public function testASecretThatStraddlesATruncationPointIsRemovedBeforeTheCutIsMade(): void
    {
        $writer = new FixtureWriter(
            new FixtureRedactor(FixtureRedactor::secrets(['s3cret-api-key-that-is-long'])),
            new FixtureSampler(maxListItems: 3, maxStringLength: 20),
        );

        $fixture = self::build($writer, '{"echo":"prefix s3cret-api-key-that-is-long tail"}');

        $body = $fixture->body;
        self::assertIsArray($body);
        self::assertSame('prefix [redacted] ta…', $body['echo']);
        self::assertStringNotContainsString('s3cret', (string) json_encode($body));
    }

    /**
     * The sampler still does its job on the redacted payload: lists are cut and the cut is
     * reported.
     */
    public function testSamplingRunsOnTheRedactedPayloadAndStillReportsItsTrims(): void
    {
        $writer = new FixtureWriter(new FixtureRedactor(), new FixtureSampler(maxListItems: 2));

        $fixture = self::build($writer, '[{"id":1},{"id":2},{"id":3},{"id":4}]');

        self::assertSame([['id' => 1], ['id' => 2]], $fixture->body);
        self::assertSame(['/' => 4], $fixture->trimmed);
    }

    /**
     * A salvaged body declares itself, and does NOT report a root list length: the
     * transfer was abandoned, so the true count is unknown and the sampler's cap would be
     * committed as the endpoint's answer.
     */
    public function testASalvagedBodyIsFlaggedAndReportsNoRootListLength(): void
    {
        $writer = new FixtureWriter(new FixtureRedactor(), new FixtureSampler(maxListItems: 2));

        $fixture = self::build($writer, '[{"id":1},{"id":2},{"id":3},{"id":4},{"id":5},{"id":');

        self::assertTrue($fixture->truncated);
        self::assertSame([], $fixture->trimmed, 'A count nobody can know must not be written.');
        self::assertSame([['id' => 1], ['id' => 2]], $fixture->body);
    }

    /**
     * A body that arrived whole still reports its lengths, and never claims a salvage.
     */
    public function testAWholeBodyKeepsItsTrimReportAndIsNotFlagged(): void
    {
        $writer = new FixtureWriter(new FixtureRedactor(), new FixtureSampler(maxListItems: 2));

        $fixture = self::build($writer, '[{"id":1},{"id":2},{"id":3},{"id":4}]');

        self::assertFalse($fixture->truncated);
        self::assertSame(['/' => 4], $fixture->trimmed);
    }

    /**
     * A nested trim inside a salvaged body is still reported: only the ROOT count is
     * unknowable, and dropping the rest would throw away good information.
     */
    public function testANestedTrimSurvivesASalvagedBody(): void
    {
        $writer = new FixtureWriter(new FixtureRedactor(), new FixtureSampler(maxListItems: 2));

        $fixture = self::build($writer, '[{"tags":["a","b","c"]},{"tags":[]},{"tags":[]},{"tag');

        self::assertTrue($fixture->truncated);
        self::assertSame(['/0/tags' => 3], $fixture->trimmed);
    }

    /**
     * A repeated query parameter reaches the envelope as a list, and each entry is
     * redacted. A title used as a filter value is still a title.
     */
    public function testARepeatedQueryParameterIsRedactedEntryByEntry(): void
    {
        $writer = new FixtureWriter(
            new FixtureRedactor(['Quarry Lights' => 'Xykzabcde']),
            new FixtureSampler(),
        );

        $fixture = $writer->build(
            'jellyfin',
            'find-artists-by-name',
            '12.0.0',
            'why',
            new RecordedExchange('GET', 'http://jellyfin.fixture/Items?a=Quarry Lights&a=Quarry Lights', 200, [], '{}'),
            '2026-09-02T00:00:00+00:00',
        );

        self::assertSame(['Xykzabcde', 'Xykzabcde'], $fixture->queryList('a'));
    }

    /**
     * The request URL and the recorded query are redacted too. They are not part of the
     * payload tree, so they would otherwise be missed entirely.
     */
    public function testTheRequestUrlAndQueryAreRedactedAlongsideTheBody(): void
    {
        $writer = new FixtureWriter(
            new FixtureRedactor(['http://box.example:8989' => 'http://sonarr.fixture']),
            new FixtureSampler(),
        );

        $fixture = $writer->build(
            'sonarr',
            'lookup',
            '4.0.19.3007',
            'why',
            new RecordedExchange('GET', 'http://box.example:8989/api/v3/series/lookup?host=http://box.example:8989', 200, [], '[]'),
            '2026-09-02T00:00:00+00:00',
        );

        self::assertSame(
            'http://sonarr.fixture/api/v3/series/lookup?host=http://sonarr.fixture',
            $fixture->url,
        );
        self::assertSame(['host' => 'http://sonarr.fixture'], $fixture->requestedQuery);
    }

    /**
     * A written fixture reads back as the same fixture. The round trip the whole suite
     * depends on.
     */
    public function testAWrittenFixtureReadsBackIdentically(): void
    {
        $writer = new FixtureWriter(new FixtureRedactor(), new FixtureSampler());
        $fixture = self::build($writer, '{"id":1}', self::SCRATCH_PRODUCT);

        self::assertNull($writer->write($fixture));

        $reloaded = ContractFixtureLibrary::load(self::SCRATCH_PRODUCT, 'case');
        self::assertInstanceOf(ContractFixture::class, $reloaded, is_string($reloaded) ? $reloaded : '');
        // assertEquals, not assertSame: an empty map is a stdClass, and two separately
        // built envelopes hold different objects with identical contents.
        self::assertEquals($fixture->toArray(), $reloaded->toArray());
    }

    /**
     * Written with `\n` endings and a trailing newline, per the repository's rule and so a
     * re-recording diffs as content rather than as line endings.
     */
    public function testTheFileIsWrittenWithUnixLineEndingsAndATrailingNewline(): void
    {
        $writer = new FixtureWriter(new FixtureRedactor(), new FixtureSampler());
        $writer->write(self::build($writer, '{"id":1}', self::SCRATCH_PRODUCT));

        $raw = file_get_contents(ContractFixtureLibrary::path(self::SCRATCH_PRODUCT, 'case'));

        self::assertIsString($raw);
        self::assertStringNotContainsString("\r\n", $raw);
        self::assertStringEndsWith("\n", $raw);
        self::assertStringContainsString("\n    \"product\": \"writer-scratch\",", $raw, 'Pretty-printed for review.');
    }

    /**
     * The redactor a recording run uses: secrets erased, hosts rewritten, both in one
     * longest-first pass so a short secret cannot cut a long host in half.
     */
    public function testTheRunRedactorErasesSecretsAndRewritesHostsInOnePass(): void
    {
        $redactor = FixtureWriter::redactorFor(
            ['s3cret-api-key'],
            ['http://box.example:8989/' => 'http://sonarr.fixture'],
            ['/mnt/user/Media' => '/fixtures/media'],
        );

        self::assertSame('[redacted]', $redactor->redactString('s3cret-api-key'));
        self::assertSame('http://sonarr.fixture/api/v3/tag', $redactor->redactString('http://box.example:8989/api/v3/tag'));
        self::assertSame('/fixtures/media/Movies/a.mkv', $redactor->redactString('/mnt/user/Media/Movies/a.mkv'));
    }

    private static function build(FixtureWriter $writer, string $body, string $product = 'sonarr'): ContractFixture
    {
        return $writer->build(
            $product,
            'case',
            '4.0.19.3007',
            'why this case exists',
            new RecordedExchange('GET', 'http://sonarr.fixture/api/v3/tag', 200, ['date' => 'Wed, 02 Sep 2026 00:07:25 GMT'], $body),
            '2026-09-02T00:00:00+00:00',
        );
    }
}

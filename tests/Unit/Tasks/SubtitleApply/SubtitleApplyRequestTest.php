<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplySelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleApplyRequestTest extends TestCase
{
    public function testARequestCarriesItsSelectionsOptionsAndLaunchBoxes(): void
    {
        $parsed = SubtitleApplyRequest::fromArray([
            'sources' => [
                ['key' => 'external:12:D:/TV/Show/S01E04.en.srt', 'fingerprint' => ['size' => 10, 'mtime' => 1_790_000_000], 'line_overrides' => ['1000:abc' => 'keep']],
                ['key' => 'embedded:13:uid:333'],
                ['key' => 'embedded:12:order:4'],
            ],
            'options' => ['purge_threshold' => 4],
            'ask_connections_to_rescan' => '1',
            'rename_in_media_manager' => '1',
        ]);

        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $request = $parsed->getValue();
        self::assertSame(
            ['external:12:D:/TV/Show/S01E04.en.srt', 'embedded:13:uid:333', 'embedded:12:order:4'],
            array_map(static fn(SubtitleApplySelection $selection): string => $selection->key, $request->selections),
        );
        self::assertSame(12, $request->selections[0]->videoId);
        self::assertSame(10, $request->selections[0]->fingerprintSize);
        self::assertSame(['1000:abc' => 'keep'], $request->selections[0]->lineOverrides);
        self::assertNull($request->selections[1]->fingerprint());
        self::assertSame([12, 13], $request->videoIds());
        self::assertSame(['purge_threshold' => 4], $request->options);
        self::assertTrue($request->askConnections);
        self::assertTrue($request->renameInMediaManager);
        self::assertNull($request->checkFileUse, 'An absent checkbox leaves the task default in charge.');
    }

    public function testOptionsMayBeAbsent(): void
    {
        $parsed = SubtitleApplyRequest::fromArray(['sources' => [['key' => 'embedded:1:uid:2']], 'check_file_use' => null]);

        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        self::assertSame([], $parsed->getValue()->options);
        self::assertNull($parsed->getValue()->checkFileUse);
    }

    public function testVideoIdsRemainAListAfterADuplicateInTheMiddle(): void
    {
        $parsed = SubtitleApplyRequest::fromArray(['sources' => [
            ['key' => 'embedded:12:uid:1'],
            ['key' => 'embedded:13:uid:2'],
            ['key' => 'embedded:12:uid:3'],
            ['key' => 'embedded:14:uid:4'],
        ]]);

        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        self::assertSame([12, 13, 14], $parsed->getValue()->videoIds());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidRequests(): iterable
    {
        yield 'no sources' => [['sources' => []], 'at least one subtitle'];
        yield 'sources not a list' => [['sources' => ['a' => ['key' => 'embedded:1:uid:2']]], 'at least one subtitle'];
        yield 'source not an object' => [['sources' => ['embedded:1:uid:2']], 'must be an object'];
        yield 'unknown source key' => [['sources' => [['key' => 'embedded:1:uid:2', 'path' => '/etc']]], 'Unknown key "path"'];
        yield 'unknown kind' => [['sources' => [['key' => 'bitmap:1:uid:2']]], 'no valid subtitle key'];
        yield 'no video id' => [['sources' => [['key' => 'external:x:/tv/a.srt']]], 'no valid subtitle key'];
        yield 'no path' => [['sources' => [['key' => 'external:4:']]], 'no valid subtitle key'];
        yield 'bad fingerprint' => [['sources' => [['key' => 'embedded:1:uid:2', 'fingerprint' => ['size' => 1]]]], 'modification time'];
        yield 'bad override' => [['sources' => [['key' => 'embedded:1:uid:2', 'line_overrides' => ['a' => 'drop']]]], 'keep or remove'];
        yield 'same source twice' => [['sources' => [['key' => 'embedded:1:uid:2'], ['key' => 'embedded:1:uid:2']]], 'twice'];
        yield 'options a list' => [['sources' => [['key' => 'embedded:1:uid:2']], 'options' => [1, 2]], 'options must be an object'];
    }

    /** @param array<string, mixed> $raw */
    #[DataProvider('invalidRequests')]
    public function testAnInvalidRequestFailsWithItsReason(array $raw, string $reason): void
    {
        $parsed = SubtitleApplyRequest::fromArray($raw);

        self::assertTrue($parsed->isFailure());
        self::assertStringContainsString($reason, $parsed->getMessage());
    }
}

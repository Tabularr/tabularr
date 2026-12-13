<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\AppTagWrite;
use App\Library\TitleTags\Models\AppTagWriteStatus;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use PHPUnit\Framework\TestCase;

/** Pins the copies of one app tag write and its plain values. */
final class AppTagWriteTest extends TestCase
{
    public function testEachCopyChangesOnlyWhatItNames(): void
    {
        $write = new AppTagWrite(1, 'Sonarr', '', 'keep-forever', RemoteTagOperation::Add, AppTagWriteStatus::Failed, '', [], true, 'Keep Forever', 8);

        $resolved = $write->withTag('55', 'keep-forever');
        $kept = $resolved->withStatus(AppTagWriteStatus::Kept);
        $reverted = $resolved->reverted(['Anime only']);
        $failed = $reverted->failed('Sonarr could not be reached.');

        self::assertSame(
            [
                ['55', 'keep-forever', 'kept', '', [], true, 'Keep Forever', 8],
                ['55', 'keep-forever', 'reverted', '', ['Anime only'], true, 'Keep Forever', 8],
                ['55', 'keep-forever', 'failed', 'Sonarr could not be reached.', [], true, 'Keep Forever', 8],
            ],
            array_map(
                static fn(AppTagWrite $copy): array => [$copy->tagKey, $copy->tagLabel, $copy->status->value, $copy->message, $copy->ruleNames, $copy->created, $copy->typedName, $copy->sentTagId],
                [$kept, $reverted, $failed],
            ),
        );
    }

    public function testOnlyAFailedWriteDidNotReachTheApp(): void
    {
        $write = new AppTagWrite(1, 'Sonarr', '5', 'anime', RemoteTagOperation::Remove, AppTagWriteStatus::Kept);

        self::assertSame(
            [true, true, true, false],
            array_map(
                static fn(AppTagWriteStatus $status): bool => $write->withStatus($status)->reachedApp(),
                [AppTagWriteStatus::Kept, AppTagWriteStatus::Reverted, AppTagWriteStatus::UndoneByLink, AppTagWriteStatus::Failed],
            ),
        );
    }

    public function testThePlainValuesNameEveryField(): void
    {
        $write = new AppTagWrite(2, 'Plex', 'Kids', 'Kids', RemoteTagOperation::Remove, AppTagWriteStatus::Reverted, '', ['Rule'], false);

        self::assertSame([
            'connection_id' => 2,
            'connection_name' => 'Plex',
            'tag_key' => 'Kids',
            'tag_label' => 'Kids',
            'operation' => 'remove',
            'status' => 'reverted',
            'message' => '',
            'rule_names' => ['Rule'],
            'created' => false,
            'typed_name' => '',
            'sent_tag_id' => 0,
        ], $write->toArray());
    }
}

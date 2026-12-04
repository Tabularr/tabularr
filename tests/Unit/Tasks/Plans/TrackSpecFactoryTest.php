<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackSpecFactory;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use PHPUnit\Framework\TestCase;

final class TrackSpecFactoryTest extends TestCase
{
    public function testCreateReturnsTrackSpecWithAllFieldsThreaded(): void
    {
        $titleEdit = new TrackTitleEdit(operation: 'set', value: 'Commentary');
        $flags = [
            'default' => TrackFlagEdit::On,
            'forced' => TrackFlagEdit::Off,
        ];

        $spec = TrackSpecFactory::create(
            sourceStreamOrder: 3,
            uid: 'abc-123',
            streamKind: StreamKind::Audio,
            languageEdit: 'eng',
            titleEdit: $titleEdit,
            flags: $flags,
        );

        self::assertInstanceOf(TrackSpec::class, $spec);
        self::assertSame(3, $spec->sourceStreamOrder);
        self::assertSame('abc-123', $spec->uid);
        self::assertSame(StreamKind::Audio, $spec->streamKind);
        self::assertSame('eng', $spec->languageEdit);
        self::assertSame($titleEdit, $spec->titleEdit);
        self::assertSame($flags, $spec->flags);
    }

    public function testCreateAcceptsNullOptionalIdentityFields(): void
    {
        $spec = TrackSpecFactory::create(
            sourceStreamOrder: 0,
            uid: null,
            streamKind: StreamKind::Video,
            languageEdit: null,
            titleEdit: new TrackTitleEdit(),
            flags: [],
        );

        self::assertNull($spec->uid);
        self::assertNull($spec->languageEdit);
        self::assertSame(StreamKind::Video, $spec->streamKind);
        self::assertSame([], $spec->flags);
        self::assertSame('leave', $spec->titleEdit->operation);
    }
}

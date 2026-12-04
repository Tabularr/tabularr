<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\HeaderLabelResolver;
use PHPUnit\Framework\TestCase;

/** Header labels trim metadata and detect Unicode collisions without renaming custom labels. */
final class HeaderLabelResolverMutationTest extends TestCase
{
    /** Header collisions include normalized Unicode labels. */
    public function testWhitespaceAndUnicodeCaseParticipateInCollisions(): void
    {
        $result = (new HeaderLabelResolver())->resolve(['video.x', 'audio.x'], ['audio.x' => ['label' => ' éTAT ']], [
            'video.x' => ['label' => ' État ', 'group' => 'video', 'group_label' => 'Video'],
            'audio.x' => ['label' => 'Other', 'group' => 'audio', 'group_label' => 'Audio'],
        ]);
        self::assertSame(['label' => 'V:État', 'tooltip' => 'Video: État'], $result['video.x']);
        self::assertSame(['label' => 'éTAT', 'tooltip' => 'Audio: Other'], $result['audio.x']);
    }

    /** Synthetic headers accept normalized labels and skip invalid metadata. */
    public function testSyntheticMetadataTrimsTheDeclaredLabelAndRejectsNonArrays(): void
    {
        $result = (new HeaderLabelResolver())->resolve(['synthetic.one', 'synthetic.two'], [
            'synthetic.one' => ['meta' => ['label' => ' Declared ', 'source' => 'custom']],
            'synthetic.two' => ['meta' => 'invalid'],
        ], []);
        self::assertSame(['label' => 'Declared', 'tooltip' => 'Declared'], $result['synthetic.one']);
        self::assertSame(['label' => 'synthetic.two', 'tooltip' => 'synthetic.two'], $result['synthetic.two']);
    }
}

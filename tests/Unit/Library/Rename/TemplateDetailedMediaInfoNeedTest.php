<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\TemplateDetailedMediaInfoNeed;
use App\MediaInfo\DetailedMediaInfoField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A template names the MediaInfo fields a fast read can get wrong only through the tokens that
 * read them, so a template of titles and numbers needs nothing.
 */
final class TemplateDetailedMediaInfoNeedTest extends TestCase
{
    /** @return iterable<string, array{string, list<DetailedMediaInfoField>, bool}> */
    public static function templates(): iterable
    {
        yield 'titles and numbers' => ['{Series Title} - S{season:00}E{episode:00} - {Episode Title}', [], false];
        yield 'the audio codec' => ['{Movie Title} ({Release Year}) [{MediaInfo AudioCodec}]', [DetailedMediaInfoField::AudioFormat], true];
        yield 'the audio channels' => ['{Movie Title} {MediaInfo AudioChannels}', [DetailedMediaInfoField::AudioChannelLayout], true];
        yield 'the dynamic range' => ['{Movie Title} {MediaInfo VideoDynamicRangeType}', [DetailedMediaInfoField::VideoHdrFormat], true];
        yield 'the video codec alone' => ['{Movie Title} {MediaInfo VideoCodec}', [], false];
        yield 'MediaInfo Simple holds the audio codec' => ['{Movie Title} {MediaInfo Simple}', [DetailedMediaInfoField::AudioFormat], true];
        yield 'a library column' => ['{Movie Title} {audio.format_commercial_if_any}', [DetailedMediaInfoField::AudioFormat], false];
        yield 'a library column that reads the same either way' => ['{Movie Title} {video.width}', [], false];
        yield 'both kinds' => ['{MediaInfo AudioCodec} {video.hdr_format}', [DetailedMediaInfoField::AudioFormat, DetailedMediaInfoField::VideoHdrFormat], false];
    }

    /** @param list<DetailedMediaInfoField> $fields */
    #[DataProvider('templates')]
    public function testATemplateNeedsTheFieldsItsTokensRead(string $template, array $fields, bool $firstTracksOnly): void
    {
        $need = TemplateDetailedMediaInfoNeed::of(FilenameTemplate::parse($template));

        self::assertSame($fields, $need->fields);
        self::assertSame($firstTracksOnly, $need->firstTracksOnly);
    }
}

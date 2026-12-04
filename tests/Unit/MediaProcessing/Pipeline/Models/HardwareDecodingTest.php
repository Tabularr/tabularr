<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\HardwareDecoding;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Check\CheckVideoIntegrity;
use PHPUnit\Framework\TestCase;

/** The ffmpeg input options each hardware decoder choice turns into. */
final class HardwareDecodingTest extends TestCase
{
    public function testSoftwareAddsNoHardwareOptions(): void
    {
        self::assertSame([], HardwareDecoding::Software->ffmpegArgs());
    }

    public function testCudaKeepsFramesOnTheGpu(): void
    {
        self::assertSame(['-hwaccel', 'cuda', '-hwaccel_output_format', 'cuda'], HardwareDecoding::Cuda->ffmpegArgs());
    }

    public function testEveryOtherDecoderNamesItselfToHwaccel(): void
    {
        self::assertSame(['-hwaccel', 'auto'], HardwareDecoding::Auto->ffmpegArgs());
        self::assertSame(['-hwaccel', 'qsv'], HardwareDecoding::QuickSync->ffmpegArgs());
        self::assertSame(['-hwaccel', 'd3d11va'], HardwareDecoding::Direct3d11->ffmpegArgs());
    }

    public function testTheIntegrityCheckOffersEveryDecoderAndNothingElse(): void
    {
        $task = (new \ReflectionClass(CheckVideoIntegrity::class))->getAttributes(Task::class)[0]->newInstance();
        $offered = [];
        foreach ($task->optionsSchema as $field) {
            if (is_array($field) && ($field['key'] ?? null) === 'hardware_decoding' && is_array($field['options'] ?? null)) {
                $offered = array_column($field['options'], 'value');
            }
        }

        sort($offered);
        $cases = array_map(static fn(HardwareDecoding $d): string => $d->value, HardwareDecoding::cases());
        sort($cases);
        self::assertSame($cases, $offered);
    }
}

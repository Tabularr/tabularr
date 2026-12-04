<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseState;
use App\Library\FileUse\Probes\DotSiblingProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The encoder temp-file probe, and the path-construction bug it was extracted to
 * fix: the sibling used to be derived with
 * `str_replace(basename($p), '.' . basename($p), $p)`, which rewrites EVERY
 * occurrence of the basename in the path. Whenever a directory happened to be
 * named like the file, the probe tested a path that could never exist and so
 * reported "free" for a file an encoder was actively writing next to.
 */
final class DotSiblingProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('fuse-dot');
    }

    public function testADotPrefixedSiblingMarksTheFileInUse(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'Film.mkv';
        touch($file);
        touch($this->dir . DIRECTORY_SEPARATOR . '.Film.mkv');

        $verdict = $this->probe()->probe($file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame(FileUseCause::EncoderSibling, $verdict->cause);
        self::assertStringContainsString('.Film.mkv', $verdict->reason);
    }

    public function testNoSiblingReadsAsFree(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'Film.mkv';
        touch($file);

        self::assertSame(FileUseState::Free, $this->probe()->probe($file)->state);
    }

    /**
     * The regression the rewrite exists for: a parent directory whose name equals
     * the basename. `str_replace` produced `/…/.Film.mkv/.Film.mkv`. A path that
     * does not exist. So the real sibling went unnoticed. Building from
     * dirname() + basename() only ever touches the last segment.
     */
    public function testFindsTheSiblingWhenTheParentDirectoryIsNamedLikeTheFile(): void
    {
        $nested = $this->dir . DIRECTORY_SEPARATOR . 'Film.mkv';
        mkdir($nested, 0777, true);

        $file = $nested . DIRECTORY_SEPARATOR . 'Film.mkv';
        touch($file);
        touch($nested . DIRECTORY_SEPARATOR . '.Film.mkv');

        try {
            self::assertSame(
                FileUseState::InUse,
                $this->probe()->probe($file)->state,
                'the sibling sits beside the FILE; only the last path segment may be rewritten',
            );
        } finally {
            @unlink($file);
            @unlink($nested . DIRECTORY_SEPARATOR . '.Film.mkv');
            @rmdir($nested);
        }
    }

    public function testTheProbeIsDisabledByDefault(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'Film.mkv';
        touch($file);
        touch($this->dir . DIRECTORY_SEPARATOR . '.Film.mkv');

        self::assertSame(FileUseState::Free, (new DotSiblingProbe())->probe($file)->state);
    }

    public function testTheConfiguredPrefixFindsAnotherEncoderConvention(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'Film.mkv';
        touch($file);
        touch($this->dir . DIRECTORY_SEPARATOR . '_Film.mkv');

        $verdict = $this->probe('_')->probe($file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('_Film.mkv', $verdict->reason);
    }

    public function testOnlyOnePortableFilenameCharacterIsAccepted(): void
    {
        self::assertTrue(DotSiblingProbe::validPrefix('.'));
        self::assertTrue(DotSiblingProbe::validPrefix('é'));
        foreach (['', 'ab', '/', '\\', ':', '?', "\n"] as $invalid) {
            self::assertFalse(DotSiblingProbe::validPrefix($invalid));
        }
    }

    private function probe(string $prefix = '.'): DotSiblingProbe
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'tasks.file_use.encoder_sibling_prefix'
                ? $prefix
                : SettingsRegistry::defaultFor($key),
        );

        return new DotSiblingProbe($config);
    }
}

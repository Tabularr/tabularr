<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Every package ships `api/`, because `GET /api/v1/openapi.json` reads the description from
 * the program root. A package without it answers that route with `unavailable`.
 */
final class ApiDescriptionShipsTest extends TestCase
{
    public function testTheDebianPayloadStagesTheDescription(): void
    {
        $matched = preg_match('/^for item in ([^;]+); do$/m', $this->read('deploy/linux/stage-payload.sh'), $match);
        self::assertSame(1, $matched, 'stage-payload.sh no longer declares its payload as one `for item in` line.');

        self::assertContains('api', preg_split('/\s+/', trim($match[1])) ?: []);
    }

    public function testTheWindowsInstallerStagesTheDescription(): void
    {
        $matched = preg_match('/^\$payload = @\(([^)]+)\)$/m', $this->read('deploy/windows/installer/build-installer.ps1'), $match);
        self::assertSame(1, $matched, 'build-installer.ps1 no longer declares its payload as one `$payload = @(...)` line.');

        self::assertStringContainsString("'api'", $match[1]);
    }

    public function testTheContainerImageCopiesTheDescription(): void
    {
        self::assertMatchesRegularExpression('/^COPY (?:--chmod=755 )?api \.\/api$/m', $this->read('deploy/docker/Dockerfile'));
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents, $path . ' is unreadable.');

        return $contents;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DriveLetterResolver;
use PHPUnit\Framework\TestCase;

/** Pins registry transport results without depending on the host's drive mappings. */
final class DriveLetterResolverCoverageTest extends TestCase
{
    public function testUncPathsNeedNoDriveMappingInTheNativeEntryPoint(): void
    {
        self::assertNull(DriveLetterResolver::forPath('//nas/media/Title/movie.mkv'));
    }

    public function testNativeRegistryQueryReturnsItsOutputAndRejectsAMissingKey(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The registry transport requires Windows.');
        }
        $query = new \ReflectionMethod(DriveLetterResolver::class, 'queryRegistry');
        $output = $query->invoke(null, 'HKCU');
        self::assertTrue(is_string($output) && str_contains($output, 'HKEY_CURRENT_USER'));
        self::assertNull($query->invoke(null, 'HKCU\\Software\\wo97-' . bin2hex(random_bytes(8))));
    }

    public function testASubstLetterWithoutARegistryMappingHasNoUncRewrite(): void
    {
        self::assertNull(DriveLetterResolver::describe('Q:/Title/movie.mkv', static fn(string $key): ?string => null, true));
    }

    public function testAnEmptyOwnMappingFallsBackToAnEntraUserMapping(): void
    {
        $registry = [
            'HKCU\\Network\\Q' => "    ProviderName    REG_SZ    Microsoft Windows Network\n",
            'HKU' => "HKEY_USERS\\S-1-12-1-100-200-300-400\n",
            'HKU\\S-1-12-1-100-200-300-400\\Network\\Q' => "    RemotePath    REG_SZ    \\\\nas\\Film Library\n"
                . "    ProviderName    REG_SZ    Microsoft Windows Network\n",
        ];
        $mapping = DriveLetterResolver::describe('q:\\Title\\movie.mkv', static fn(string $key): ?string => $registry[$key] ?? null, true);
        self::assertSame(['Q:', '\\\\nas\\Film Library', 'Microsoft Windows Network'], [
            $mapping?->letter, $mapping?->remotePath, $mapping?->provider,
        ]);
    }
}

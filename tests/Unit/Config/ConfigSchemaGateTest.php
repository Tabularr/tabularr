<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\ConfigSchema;
use App\Config\ConfigSchemaGate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies schema refusal without opening an installed config file. */
final class ConfigSchemaGateTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    use CreatesTemporaryDirectories;

    public function testFileGateKeepsFutureDocumentsAndIgnoresUnreadableOrInvalidDocuments(): void
    {
        $path = $this->createTemporaryDirectory('wo146-schema') . '/config.json';
        $gate = new ConfigSchemaGate($path);
        self::assertNull($gate->refusal());
        foreach (['{', '42', '{"schema_version":"future"}', '{"schema_version":"2.1"}'] as $source) {
            file_put_contents($path, $source);
            self::assertNull($gate->refusal());
        }
        $source = json_encode(['schema_version' => (string) (ConfigSchema::VERSION + 1)], JSON_THROW_ON_ERROR);
        file_put_contents($path, $source);
        self::assertNotNull($gate->refusal());
        self::assertSame($source, file_get_contents($path));
    }

    /** An editor that writes a UTF-8 BOM must not hide a newer schema from the gate. */
    public function testFileGateRefusesAFutureDocumentSavedWithAByteOrderMark(): void
    {
        $path = $this->createTemporaryDirectory('config-gate-bom') . '/config.json';
        $source = "\xEF\xBB\xBF" . json_encode(['schema_version' => ConfigSchema::VERSION + 1], JSON_THROW_ON_ERROR);
        file_put_contents($path, $source);

        self::assertNotNull((new ConfigSchemaGate($path))->refusal());
        self::assertSame($source, file_get_contents($path));
    }
}

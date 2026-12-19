<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use TabularrSettingsPutBack;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/deploy/put-back-settings.php';

/**
 * `deploy/put-back-settings.php`, which a newer Linux package runs when an older one replaces it.
 *
 * An older version stops at a config.json a newer one wrote, because it cannot read the newer
 * schema, so the script sets that file aside and puts back the copy that the update to the newer
 * version kept beside its backup, before the older package's own setup reads config.json. Each
 * case builds a data root, a backup folder, and a program folder whose ConfigSchema.php names the
 * schema the older version reads.
 */
final class PutBackSettingsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $data;

    private string $program;

    protected function setUp(): void
    {
        $this->data = $this->createTemporaryDirectory('put-back-settings');
        $this->program = $this->data . '/program';
        mkdir($this->program . '/src/Config', 0o777, true);
        mkdir($this->data . '/backups');
        file_put_contents($this->program . '/src/Config/ConfigSchema.php', "<?php\nfinal class ConfigSchema\n{\n    public const int VERSION = 4;\n}\n");
        $this->config('config.json', 5, 'newer');
    }

    /** The newer config.json is set aside under the name Settings, Backups lists, and the newest copy the older version reads is put back. */
    public function testTheNewerSettingsAreSetAsideAndTheCopyFromBeforeTheUpdatePutBack(): void
    {
        $this->config('backups/pre_update_v0.2.0.25000-beta_from_v322_20261201_100000.config.json', 4, 'older');
        $this->config('backups/pre_update_v0.2.0.25500-beta_from_v322_20261210_100000.config.json', 4, 'before the last update');
        $this->config('backups/pre_update_v0.3.0.26000-beta_from_v360_20261215_100000.config.json', 5, 'a copy the older version cannot read either');

        $said = $this->putBack();

        self::assertSame('before the last update', $this->marker('config.json'));
        $aside = glob($this->data . '/config.json.set-aside-*') ?: [];
        self::assertCount(1, $aside);
        self::assertMatchesRegularExpression('/config\.json\.set-aside-\d{8}-\d{6}$/', $aside[0]);
        self::assertSame('newer', $this->marker(basename($aside[0])));
        self::assertStringContainsString('pre_update_v0.2.0.25500-beta_from_v322_20261210_100000.config.json', $said);
        self::assertStringContainsString(basename($aside[0]), $said);
    }

    /** Settings the older version reads are left as they are, as is everything when no copy it reads is kept. */
    public function testNothingChangesWhenThereIsNothingToPutBack(): void
    {
        $this->config('config.json', 4, 'readable');
        self::assertSame('', $this->putBack());
        self::assertSame('readable', $this->marker('config.json'));

        $this->config('config.json', 5, 'newer');
        $said = $this->putBack();
        self::assertSame('newer', $this->marker('config.json'));
        self::assertSame([], glob($this->data . '/config.json.set-aside-*') ?: []);
        self::assertStringContainsString('no copy of config.json from before the update', $said);
    }

    /** A backup folder that config.json names is where the copies are looked for. */
    public function testTheBackupFolderConfigJsonNamesIsRead(): void
    {
        mkdir($this->data . '/elsewhere');
        file_put_contents($this->data . '/config.json', (string) json_encode(['schema_version' => 5, 'marker' => 'newer', 'global_config' => ['db_backup_dir' => $this->data . '/elsewhere']]));
        $this->config('elsewhere/pre_update_v0.2.0.25500-beta_from_v322_20261210_100000.config.json', 4, 'kept elsewhere');

        $this->putBack();

        self::assertSame('kept elsewhere', $this->marker('config.json'));
    }

    /** A name already taken by an earlier set-aside file gets a number, so nothing set aside is replaced. */
    public function testAnEarlierSetAsideFileIsNeverReplaced(): void
    {
        $this->config('backups/pre_update_v0.2.0.25500-beta_from_v322_20261210_100000.config.json', 4, 'before the last update');
        $stamp = gmdate('Ymd-His');
        file_put_contents($this->data . '/config.json.set-aside-' . $stamp, 'an earlier one');

        $this->putBack(static fn(): int => (int) \DateTimeImmutable::createFromFormat('!Ymd-His', $stamp, new \DateTimeZone('UTC'))?->getTimestamp());

        self::assertSame('an earlier one', file_get_contents($this->data . '/config.json.set-aside-' . $stamp));
        self::assertSame('newer', $this->marker('config.json.set-aside-' . $stamp . '-2'));
    }

    /** @param (\Closure(): int)|null $clock */
    private function putBack(?\Closure $clock = null): string
    {
        ob_start();
        new TabularrSettingsPutBack($this->data, $this->program, $clock)->run();

        return (string) ob_get_clean();
    }

    private function config(string $name, int $schema, string $marker): void
    {
        file_put_contents($this->data . '/' . $name, (string) json_encode(['schema_version' => $schema, 'marker' => $marker]));
    }

    private function marker(string $name): string
    {
        $document = json_decode((string) file_get_contents($this->data . '/' . $name), true);

        return is_array($document) && is_string($document['marker'] ?? null) ? $document['marker'] : '';
    }

    /** The copy the .deb's prerm leaves for its postrm is gone after an install, and after one whose unpack failed. */
    public function testTheDebPostinstRemovesTheCopyAfterAnInstallAndAfterAFailedOne(): void
    {
        $postinst = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/debian/postinst');

        self::assertStringContainsString("configure | abort-upgrade) rm -rf /run/tabularr-put-back ;;", $postinst);
    }
}

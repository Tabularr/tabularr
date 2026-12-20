<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\AppSettingsRepository;
use App\Core\Health\HealthSeverity;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Health\LibrariesKeptAsideHealthCheck;
use App\Library\Services\LibrariesKeptAside;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * The row on Settings, Status that names an update which kept the libraries the database held,
 * because importing those of config.json would have taken more files out of the Media Table than
 * the bulk deletion guard allows. The update cannot wait for a person, so this row is how the
 * person learns of it.
 */
final class LibrariesKeptAsideHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testNothingIsReportedWhenNoUpdateKeptTheLibraries(): void
    {
        self::assertSame([], $this->check([])->issues());
    }

    public function testTheRowNamesTheFilesTheShareAndWhereConfigJsonIsKept(): void
    {
        $issues = $this->check([
            LibrariesKeptAside::KEY_AFFECTED   => 136787,
            LibrariesKeptAside::KEY_LIVE_TOTAL => 136994,
            LibrariesKeptAside::KEY_KEPT_FILE       => '/var/lib/tabularr/config.before-one-store.json',
            LibrariesKeptAside::KEY_AT         => '2026-12-18T10:00:00+00:00',
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame(LibrariesKeptAsideHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('The update kept the libraries the database held', $issues[0]->title);
        self::assertSame(
            NameMark::fromStars('The libraries in config.json would have taken 136,787 indexed files of 136,994 (99.8%) out of the *Media Table*, so Tabularr kept the libraries its database held. ')
            . 'Check them on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page. config.json as it was before the update is kept in /var/lib/tabularr/config.before-one-store.json.',
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
        self::assertTrue($issues[0]->dismissable, 'Nothing is wrong once the person has read it.');
        self::assertSame('2026-12-18T10:00:00+00:00', $issues[0]->fingerprint, 'A later update that keeps them again shows the row again.');
    }

    public function testAnUnreadableRecordIsNotChecked(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKeys')->willReturn(Result::databaseFailure('locked'));

        self::assertNotChecked($this->checkOver($settings)->issues(), LibrariesKeptAsideHealthCheck::KEY);
    }

    /** @param array<string, mixed> $stored */
    private function check(array $stored): LibrariesKeptAsideHealthCheck
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKeys')->willReturn(Result::successWithArray($stored, '', LogLevel::Debug));

        return $this->checkOver($settings);
    }

    private function checkOver(AppSettingsRepository $settings): LibrariesKeptAsideHealthCheck
    {
        return new LibrariesKeptAsideHealthCheck(new LibrariesKeptAside($settings, self::createStub(ResultHandler::class)));
    }
}

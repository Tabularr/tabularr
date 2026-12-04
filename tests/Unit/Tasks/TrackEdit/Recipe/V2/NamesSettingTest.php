<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\NamesException;
use App\Tasks\TrackEdit\Recipe\V2\NamesMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\Recipe\V2\NamesSetting;
use PHPUnit\Framework\TestCase;

final class NamesSettingTest extends TestCase
{
    public function testOnlyTheTemplateModeStoresATemplate(): void
    {
        self::assertTrue((new NamesSetting())->isLeave());
        self::assertSame(['mode' => 'leave'], (new NamesSetting())->toArray());
        self::assertSame(['mode' => 'clear'], (new NamesSetting(NamesMode::Clear, '{codec}'))->toArray());
        self::assertSame(['mode' => 'language_name'], (new NamesSetting(NamesMode::LanguageName))->toArray());
        self::assertSame(
            ['mode' => 'template', 'template' => '{language_name} {channels}'],
            (new NamesSetting(NamesMode::Template, '{language_name} {channels}'))->toArray(),
        );
    }

    public function testOnlyTheTemplateModeStoresItsExceptions(): void
    {
        $exceptions = [new NamesException(NamesRole::Forced, 'Signs')];

        self::assertSame(
            ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => [['role' => 'forced', 'template' => 'Signs']]],
            (new NamesSetting(NamesMode::Template, 'Dialogue', $exceptions))->toArray(),
        );
        self::assertSame(['mode' => 'clear'], (new NamesSetting(NamesMode::Clear, null, $exceptions))->toArray());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MediaDetailCastPanel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cast links preserve actor names and clear saved browser scopes. */
final class MediaDetailCastPanelTest extends TestCase
{
    /** Actor initials preserve Unicode and select the two outer names. */
    #[DataProvider('names')]
    public function testInitialsUseTheFirstAndLastNames(string $name, string $expected): void
    {
        self::assertSame($expected, MediaDetailCastPanel::initials($name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'blank' => [" \t\n ", '?'];
        yield 'single name' => ['  Élodie  ', 'É'];
        yield 'multiple names' => ["  José\tMaría\nÁlvarez  ", 'JÁ'];
        yield 'non-Latin names' => ['李 小龍', '李小'];
    }

    /** Actor links preserve filter values and clear saved scopes. */
    public function testTheActorFilterEncodesNamesAndResetsScopes(): void
    {
        $name = 'Renée <A> & "B" / C';
        $url = MediaDetailCastPanel::filterUrl($name);
        self::assertStringStartsWith('/media?', $url);
        self::assertStringNotContainsString('<A>', $url);
        parse_str(substr($url, 7), $query);
        self::assertSame('__none__', $query['filter_preset_id']);
        self::assertSame('__all__', $query['library_ids']);
        self::assertIsString($query['temp_filters']);
        self::assertSame([[
            'source' => 'title', 'field' => 'actors', 'operator' => 'eq',
            'values' => [$name], 'connector' => 'and', 'enabled' => true,
        ]], json_decode($query['temp_filters'], true));
    }
}

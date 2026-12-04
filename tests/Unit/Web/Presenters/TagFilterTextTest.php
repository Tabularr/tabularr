<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TagFilterText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;

/** {@see TagFilterText} words the saved filter rows of a sync or a group's join filters. */
final class TagFilterTextTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function filters(): iterable
    {
        yield 'is' => [['field' => 'name', 'operator' => 'is', 'value' => 'kids'], 'name is <code class="code-token">kids</code>'];
        yield 'contains' => [['field' => 'name', 'operator' => 'contains', 'value' => 'pmm'], 'name contains <code class="code-token">pmm</code>'];
        yield 'starts with' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-'], 'name starts with <code class="code-token">-</code>'];
        yield 'ends with' => [['field' => 'name', 'operator' => 'ends_with', 'value' => '-user'], 'name ends with <code class="code-token">-user</code>'];
        yield 'matches' => [['field' => 'name', 'operator' => 'matches', 'value' => '^\d+-'], 'name matches <code class="code-token">^\d+-</code>'];
        yield 'less than' => [['field' => 'titles', 'operator' => 'less_than', 'value' => 5], 'titles less than 5'];
        yield 'more than, stored as text' => [['field' => 'titles', 'operator' => 'more_than', 'value' => '1200'], 'titles more than 1,200'];
    }

    /** @param array<string, mixed> $filter */
    #[DataProvider('filters')]
    public function testEachFieldAndOperatorIsWorded(array $filter, string $expected): void
    {
        self::assertSame($expected, TagFilterText::html($filter));
    }

    public function testAValueIsEscaped(): void
    {
        self::assertSame(
            'name is <code class="code-token">&lt;b&gt;&quot;x&quot;</code>',
            TagFilterText::html(['field' => 'name', 'operator' => 'is', 'value' => '<b>"x"']),
        );
    }

    public function testARowItCannotWordIsLeftOut(): void
    {
        self::assertSame('', TagFilterText::html('name starts with -'));
        self::assertSame('', TagFilterText::html(['field' => 'label', 'operator' => 'is', 'value' => 'x']));
        self::assertSame('', TagFilterText::html(['field' => 'name', 'operator' => 'less_than', 'value' => 'x']));
        self::assertSame('', TagFilterText::html(['field' => 'name', 'operator' => 'is', 'value' => '']));
        self::assertSame('', TagFilterText::html(['field' => 'titles', 'operator' => 'more_than', 'value' => 'many']));
    }

    public function testSeveralRowsAreJoinedByOrBecauseAnyOneMatches(): void
    {
        $json = '[{"field":"name","operator":"starts_with","value":"-"},{"field":"bogus"},{"field":"titles","operator":"less_than","value":3}]';

        self::assertSame(
            'name starts with <code class="code-token">-</code> or titles less than 3',
            $this->joinStoredFilters($json),
        );
        self::assertSame('', $this->joinStoredFilters('[]'));
        self::assertSame('', $this->joinStoredFilters('not json'));
    }

    private function joinStoredFilters(string $json): string
    {
        $group = \App\Library\TitleTags\Models\TagGroup::fromRow(['id' => 812, 'join_filters_json' => $json]);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = \App\Library\TitleTags\TagGroupService::joinFilters($group)->log(new \App\Core\Utils\ResultHandler($logger), __METHOD__);
        self::assertTrue($result->isSuccess());
        if ($json === 'not json') {
            self::assertSame(['tag_groups.join_filters_json of row 812 is not valid JSON (' . JsonErrorText::of('not json') . '); read as no join filters.'], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        }
        return TagFilterText::anyHtml($result->getValue());
    }

    public function testPublicJoiningAcceptsMixedSavedRowsAndEscapesValues(): void
    {
        self::assertSame('name is <code class="code-token">&lt;x&gt;</code> or titles more than 2', \App\Web\Presenters\TagFilterText::anyHtml([null, ['field' => 'name', 'operator' => 'is', 'value' => '<x>'], ['field' => 'titles', 'operator' => 'more_than', 'value' => 2]]));
        self::assertSame('', \App\Web\Presenters\TagFilterText::html(['field' => [], 'operator' => 'is', 'value' => 'x']));
    }
}

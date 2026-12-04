<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\RowMenu;
use PHPUnit\Framework\TestCase;

/** The attributes of a row's right-click menu escape everything they are given. */
final class RowMenuTest extends TestCase
{
    public function testARowNamesItsListAndItselfEscaped(): void
    {
        self::assertSame(
            ' data-row-menu="task-run" data-row-name="Write &lt;files&gt; &quot;#7&quot;"',
            RowMenu::row('task-run', 'Write <files> "#7"'),
        );
    }

    public function testPathsAreJsonInAnEscapedAttribute(): void
    {
        $html = RowMenu::paths([['path' => '/library/"A" <b>.mkv', 'folder' => false], ['path' => '', 'folder' => true]]);

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringStartsWith(' data-row-paths="', $html);
        self::assertSame(
            [['path' => '/library/"A" <b>.mkv', 'folder' => false]],
            json_decode(html_entity_decode(substr($html, strlen(' data-row-paths="'), -1), ENT_QUOTES), true),
        );
    }

    public function testNoPathWritesNoAttribute(): void
    {
        self::assertSame('', RowMenu::paths([['path' => '', 'folder' => true]]));
    }

    public function testTheUrlIsEscaped(): void
    {
        self::assertSame(' data-row-paths-url="/ui/tasks/7/paths?a=1&amp;b=&quot;"', RowMenu::pathsUrl('/ui/tasks/7/paths?a=1&b="'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * The website's script task guide prints the example task byte for byte.
 *
 * `examples/` ships in no package, so the guide is where a user reads the example, and an
 * edit to the example fails here until the guide follows it.
 */
final class ScriptTaskGuideTest extends TestCase
{
    private const string GUIDE = __DIR__ . '/../../../site/content/guides/scripts/writing-a-script-task.md';
    private const string EXAMPLE = __DIR__ . '/../../../examples/script-tasks/FindSampleFiles.php';

    public function testTheGuidePrintsTheExampleInFull(): void
    {
        $guide = (string) file_get_contents(self::GUIDE);
        $found = preg_match('/^```php title="FindSampleFiles\.php"\n(.*?)^```$/ms', $guide, $match);

        self::assertSame(1, $found, 'The guide holds the example in a php block titled FindSampleFiles.php.');
        self::assertSame((string) file_get_contents(self::EXAMPLE), $match[1]);
    }
}

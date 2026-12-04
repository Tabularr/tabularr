<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Tasks\Triggers\TriggerHookPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A trigger's hook path, with the name segment trigger-wizard.js builds. The cases are the
 * ones tests/js/trigger-wizard-builders.test.js gives `triggerUrlName()`, so the import report
 * and the wizard show the same URL.
 */
final class TriggerHookPathTest extends TestCase
{
    public function testTheBarePathIsThePrefixAndTheUid(): void
    {
        self::assertSame('/hooks/triggers/0123456789abcdef0123456789abcdef', TriggerHookPath::of('0123456789abcdef0123456789abcdef'));
    }

    #[DataProvider('names')]
    public function testTheNamedPathEndsWithTheWizardsNameSegment(string $name, string $path): void
    {
        self::assertSame($path, TriggerHookPath::named('0123456789abcdef0123456789abcdef', $name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'punctuation joins words' => ['Radarr: Clean Subtitle Files', '/hooks/triggers/0123456789abcdef0123456789abcdef/radarr-clean-subtitle-files'];
        yield 'accents dropped' => ['  Édition spéciale ', '/hooks/triggers/0123456789abcdef0123456789abcdef/edition-speciale'];
        yield 'symbols collapse' => ['4K -> 1080p (HDR)', '/hooks/triggers/0123456789abcdef0123456789abcdef/4k-1080p-hdr'];
        yield 'no letter or digit' => ['--', '/hooks/triggers/0123456789abcdef0123456789abcdef'];
        yield 'cut to a whole word' => [
            'Radarr: Clean Subtitle Files then Edit Tracks with the English preset for the cinema',
            '/hooks/triggers/0123456789abcdef0123456789abcdef/radarr-clean-subtitle-files-then-edit-tracks-with-the',
        ];
        yield 'a word ending at the limit stays' => [str_repeat('a', 55) . ' bbbb cc', '/hooks/triggers/0123456789abcdef0123456789abcdef/' . str_repeat('a', 55) . '-bbbb'];
    }
}

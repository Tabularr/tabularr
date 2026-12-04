<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The settings `metadata.required_series_providers` and `metadata.required_movie_providers` are
 * named Series Matching and Movie Matching wherever a person reads them, because Series
 * Providers and Movie Providers read as the place Tabularr gets its information from, and Both
 * then read as two providers in first place. The stored keys keep their names, because no
 * person reads them.
 */
final class MatchingSettingsAreNotCalledProvidersTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        foreach ([
            'src/Web/Views/partials/setup/connections.php',
            'src/Web/Views/partials/settings/metadata/section-metadata-providers.php',
            'src/Web/Views/partials/settings/metadata/section-title-matching.php',
            'src/Web/Views/partials/review-matches-content.php',
            'src/Web/Setup/SetupConnections.php',
            'src/Web/Services/ProviderMatchReview.php',
            'src/MetadataProvider/RequiredProviderChoices.php',
            'site/data/app-names.json',
            'docs/SETTINGS.md',
        ] as $file) {
            yield $file => [$file];
        }
    }

    #[Test]
    #[DataProvider('files')]
    public function theOldNamesAreGone(string $file): void
    {
        $text = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $file);

        self::assertDoesNotMatchRegularExpression('/\b(Series|Movie) Providers\b/', $text, $file);
    }

    #[Test]
    public function theSiteNamesTheSettingsForMatching(): void
    {
        $names = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/site/data/app-names.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($names);
        $settings = $names['settings'] ?? [];
        self::assertIsArray($settings);

        self::assertSame('Series Matching', self::label($settings, 'metadata.required_series_providers'));
        self::assertSame('Movie Matching', self::label($settings, 'metadata.required_movie_providers'));
    }

    /** @param array<mixed> $settings */
    private static function label(array $settings, string $key): ?string
    {
        $entry = $settings[$key] ?? null;
        self::assertIsArray($entry, $key . ' is in the site names.');
        $label = $entry['label'] ?? null;

        return is_string($label) ? $label : null;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderDeclines;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/** The providers a person marked a title as not on, by the id scheme each stands on. */
final class MetadataProviderDeclinesTest extends TestCase
{
    public function testEachDeclinedProviderIsNamedByItsIdScheme(): void
    {
        $choices = self::createStub(MetadataProviderTitleChoiceRepository::class);
        $choices->method('notOnProvider')->willReturnCallback(static fn(string $service, array $titleIds): Result => Result::successWithArray(
            $service === 'themoviedb' ? [33278 => 'The Office (AU) (2024)'] : [],
            'read',
        ));

        self::assertSame(['tmdb' => 'TMDB'], self::declines($choices)->forTitle(33278, '/tv/The Office (AU) (2024)'));
    }

    /**
     * A decision holds only under the folder name it was made under, as every pass reads it, so
     * a title whose folder was renamed since has no declined provider, and its header shows the
     * provider's own ID chip again.
     */
    public function testADecisionMadeUnderAnotherFolderNameDeclinesNothing(): void
    {
        $choices = self::createStub(MetadataProviderTitleChoiceRepository::class);
        $choices->method('notOnProvider')->willReturnCallback(static fn(string $service, array $titleIds): Result => Result::successWithArray(
            $service === 'themoviedb' ? [33278 => 'The Office (AU) (2024)'] : [],
            'read',
        ));

        self::assertSame([], self::declines($choices)->forTitle(33278, '/tv/The Office (AU)'));
        self::assertSame(['tmdb' => 'TMDB'], self::declines($choices)->forTitle(33278, 'C:\tv\The Office (AU) (2024)'), 'A Windows path names the same folder.');
    }

    public function testAFailedReadAnswersNone(): void
    {
        $choices = self::createStub(MetadataProviderTitleChoiceRepository::class);
        $choices->method('notOnProvider')->willReturn(Result::databaseFailure('locked'));

        self::assertSame([], self::declines($choices)->forTitle(33278, '/tv/The Office (AU) (2024)'));
    }

    private static function declines(MetadataProviderTitleChoiceRepository $choices): MetadataProviderDeclines
    {
        $tmdb = new FakeMetadataProviderTitles();
        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;

        return new MetadataProviderDeclines(
            new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb, 'thetvdb' => $tvdb]),
            $choices,
            new ResultHandler(new SpyLogger()),
        );
    }
}

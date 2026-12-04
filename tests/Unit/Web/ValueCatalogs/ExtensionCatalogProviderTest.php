<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Library\Extensions\ExtensionGroupService;
use App\Web\Repositories\FileExtensionCountRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\ExtensionCatalogProvider;
use PHPUnit\Framework\TestCase;

final class ExtensionCatalogProviderTest extends TestCase
{
    public function testTheExtensionCatalogOffersEachGroupMemberOnceWithItsGroupsAsAliases(): void
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(['video' => ['mkv', 'mp4'], 'audio' => ['mka'], 'matroska' => ['mkv', 'mka']]);
        $files = self::createStub(FileExtensionCountRepository::class);
        $files->method('extensions')->willReturn(Result::successWithArray([['extension' => 'mkv', 'files' => 9], ['extension' => 'jpg', 'files' => 2]]));
        $provider = new ExtensionCatalogProvider($groups, $files);
        $byValue = self::byValue($provider->supplied());

        self::assertSame(ValueCatalog::Extension, $provider->catalog());
        self::assertSame(['@audio', '@matroska', '@video', 'mkv', 'mp4', 'mka'], array_keys($byValue));
        self::assertSame(['video', 'matroska'], $byValue['mkv']->aliases);
        self::assertSame(['mkv', 'jpg'], $provider->library()->getValue());
    }

    public function testAGroupEntryCarriesItsMembersAndCountsThem(): void
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(['video' => ['mkv', 'mp4'], 'audio' => ['mka']]);
        $byValue = self::byValue((new ExtensionCatalogProvider($groups, self::createStub(FileExtensionCountRepository::class)))->supplied());

        self::assertSame('@video', $byValue['@video']->label);
        self::assertSame(['mkv', 'mp4'], $byValue['@video']->members);
        self::assertSame('2 extensions', $byValue['@video']->detail);
        self::assertSame('1 extension', $byValue['@audio']->detail);
        self::assertSame([], $byValue['@audio']->aliases);
        self::assertSame([], $byValue['mkv']->members);
    }

    public function testAMemberSavedWithADotOrCapitalsReadsAsTheParserExpandsIt(): void
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(['subtitle' => ['ass'], 'custom' => [' .MKV', 'Ass', '.ass', '.', 'srt'], '2160' => ['mkv']]);
        $byValue = self::byValue((new ExtensionCatalogProvider($groups, self::createStub(FileExtensionCountRepository::class)))->supplied());

        self::assertSame(['@2160', '@custom', '@subtitle', 'ass', 'mkv', 'srt'], array_keys($byValue));
        self::assertSame(['mkv', 'ass', 'srt'], $byValue['@custom']->members);
        self::assertSame('3 extensions', $byValue['@custom']->detail);
        self::assertSame(['subtitle', 'custom'], $byValue['ass']->aliases);
        self::assertSame(['custom', '2160'], $byValue['mkv']->aliases, 'a numeric group name stays a string alias');
    }

    public function testAFailedExtensionReadIsTheLibraryResult(): void
    {
        $files = self::createStub(FileExtensionCountRepository::class);
        $files->method('extensions')->willReturn(Result::databaseFailure('locked'));

        self::assertTrue((new ExtensionCatalogProvider(self::createStub(ExtensionGroupService::class), $files))->library()->isFailure());
    }

    /**
     * @param list<CatalogEntry> $entries
     * @return array<string, CatalogEntry>
     */
    private static function byValue(array $entries): array
    {
        $byValue = [];
        foreach ($entries as $entry) {
            self::assertArrayNotHasKey($entry->value, $byValue, $entry->value . ' is offered twice.');
            $byValue[$entry->value] = $entry;
        }

        return $byValue;
    }
}

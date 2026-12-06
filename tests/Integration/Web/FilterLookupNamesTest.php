<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\Cast;
use App\Web\Services\FilterVocabularyProvider;

use function DI\autowire;

use Tests\Support\Web\ControllerDatabaseTest;

/** The page hands the browser a name for every id a filter on a field of ids can hold. */
final class FilterLookupNamesTest extends ControllerDatabaseTest
{
    protected function definitionOverrides(): array
    {
        return [LibraryRegistry::class => autowire()];
    }

    /** A rule and a link may hold an archived tag, which no menu offers. */
    public function testAnArchivedTagIsNamedApartFromTheTagsAMenuOffers(): void
    {
        foreach ([1 => ['kids', 0], 2 => ['old', 1]] as $id => [$key, $archived]) {
            $this->insert('tags', ['id' => $id, 'tag_key' => $key, 'label' => ucfirst($key), 'label_normalized' => $key, 'is_archived' => $archived, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }

        $lookup = $this->service(FilterVocabularyProvider::class)->lookupData();

        self::assertSame(['kids'], array_column($lookup['title_tags'], 'id'));
        self::assertSame([['id' => 'old', 'name' => 'Old']], $lookup['archived_title_tags']);
        self::assertSame(['Small library'], array_column($lookup['libraries'], 'name'));
    }

    /** Every field whose values are ids says where their names are and how a gone one reads. */
    public function testEveryFieldOfIdsHasItsNamesOnThePage(): void
    {
        $provider = $this->service(FilterVocabularyProvider::class);
        $labels = [];
        foreach ($provider->conditionLabels() as $group) {
            self::assertIsArray($group['fields']);
            foreach ($group['fields'] as $field) {
                self::assertIsArray($field);
                $labels[Cast::toString($group['group']) . '.' . Cast::toString($field['field'])] = $field;
            }
        }
        $ids = [];
        foreach ($provider->catalog() as $group) {
            self::assertIsArray($group['fields']);
            foreach ($group['fields'] as $field) {
                self::assertIsArray($field);
                if (($field['value_type'] ?? '') === 'id_map') {
                    $ids[] = $key = Cast::toString($group['group']) . '.' . Cast::toString($field['field']);
                    self::assertNotSame('', Cast::toString($labels[$key]['gone_label'] ?? ''), $key);
                    self::assertArrayHasKey(Cast::toString($labels[$key]['lookup_type'] ?? ''), $provider->lookupData(), $key);
                }
            }
        }

        self::assertSame(['file.library_id', 'file.library_folder', 'title.title_tags'], $ids);
    }
}

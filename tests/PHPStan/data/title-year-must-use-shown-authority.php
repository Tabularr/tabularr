<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TitleYear {

    final class TitleYearDisplay
    {
        public function reads(string $more): array
        {
            return [
                'SELECT mt.id, mt.release_year FROM media_titles mt',
                'SELECT t."release_year" FROM media_titles t',
                "SELECT mt.id, mt.release_year, {$more} FROM media_titles mt",
                <<<SQL
                    SELECT x.release_year FROM media_titles x
                    SQL,
            ];
        }

        public function doesNotRead(string $alias): array
        {
            return [
                'release_year',
                'SELECT id, release_year FROM media_titles',
                $alias . '.release_year',
                'title.release_year',
                'SELECT mt.release_date FROM media_titles mt',
            ];
        }
    }

    final class AllowedTitleYearReader
    {
        public function reads(): string
        {
            return 'SELECT mt.release_year FROM media_titles mt';
        }
    }
}

namespace Tests\PHPStan\data\TitleYear\Schema {

    final class TitleYearColumn
    {
        public function defines(): string
        {
            return 'CREATE INDEX x ON media_titles(release_year); UPDATE media_titles SET release_year = o.release_year';
        }
    }
}

namespace Tests\PHPStan\data\Elsewhere {

    final class OutsideTheCheckedNamespace
    {
        public function reads(): string
        {
            return 'SELECT mt.release_year FROM media_titles mt';
        }
    }
}

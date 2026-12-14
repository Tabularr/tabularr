<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TitleReleaseDate {

    final class TitleReleaseDateDisplay
    {
        public function reads(string $more, string $alias): array
        {
            return [
                'SELECT mt.id, mtd.release_date FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id',
                'SELECT _smtd."release_date" FROM media_title_details _smtd',
                "SELECT mtd.release_date, {$more} FROM media_title_details mtd",
                'SELECT "media_title_details"."release_date" FROM media_title_details',
                "SELECT {$alias}d.release_date FROM media_titles {$alias}",
            ];
        }

        public function doesNotRead(): array
        {
            return [
                'release_date',
                'SELECT mme.release_date, mmt.release_date, p.release_date FROM mediamanager_titles mmt',
                'title.release_date',
                'SELECT mtd.release_year FROM media_titles mtd',
            ];
        }
    }

    final class TitleReleaseDateAuthority
    {
        public function reads(): string
        {
            return 'mtd.release_date';
        }
    }

    final class AllowedTitleReleaseDateReader
    {
        public function reads(): string
        {
            return 'SELECT mtd.release_date FROM media_title_details mtd';
        }
    }
}

namespace Tests\PHPStan\data\TitleReleaseDate\Schema {

    final class TitleReleaseDateColumn
    {
        public function defines(): string
        {
            return 'UPDATE media_title_details SET release_date = NULL WHERE mtd.release_date IS NULL';
        }
    }
}

namespace Tests\PHPStan\data\Elsewhere {

    final class OutsideTheDateCheckedNamespace
    {
        public function reads(): string
        {
            return 'SELECT mtd.release_date FROM media_title_details mtd';
        }
    }
}

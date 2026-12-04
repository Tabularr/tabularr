<?php

declare(strict_types=1);

namespace App\Web\Controllers {
    use App\Config\AppSettingsRepository;

    function readWebSettings(AppSettingsRepository $settings): void
    {
        $settings->getByKey('ui.table_grid_lines');
        $key = 'task_dashboard.page_size';
        $settings->getByKey($key);
        $settings->upsertRaw('ui.table_grid_lines', '0');
        $settings->getByKey('unregistered.operational.key');
        $settings->getByKey('task_picker.pinned_tasks');
    }

    class MediaDetailController
    {
        public function read(AppSettingsRepository $settings): void
        {
            $settings->getByKey('ui.table_grid_lines');
        }
    }

    class LibraryStatsController
    {
        public function read(AppSettingsRepository $settings): void
        {
            $settings->getByKey('ui.show_banner_in_detail');
        }
    }
}

namespace App\Web\Services {
    use App\Config\AppSettingsRepository;

    class WebRuntimeBootstrapper
    {
        public function read(AppSettingsRepository $settings): void
        {
            $settings->getByKey('app.last_seen_version');
        }
    }
}

namespace App\Backup {
    use App\Config\AppSettingsRepository;

    function readBackgroundSettings(AppSettingsRepository $settings): void
    {
        $settings->getByKey('ui.table_grid_lines');
    }
}

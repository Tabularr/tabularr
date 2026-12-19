<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\NameMark;

/**
 * An option of a media server's Sync task beyond its time limit, which a descriptor declares
 * when its adapter reads the matching `MediaServerSyncRequest` field.
 *
 * The case value is the task option key, and the declaration order is the order the task
 * lists the options and its opening progress line names them.
 */
enum MediaServerSyncOption: string
{
    /** The server checks each file on disk, filling `MediaServerSyncRequest::$checkFiles`. */
    case CheckFiles = 'check_files';

    /** The full details of each episode or track are asked for, filling `MediaServerSyncRequest::$enrichLeaves`. */
    case EnrichLeaves = 'enrich_leaves';

    /**
     * The option's row in the task's options schema, worded for the media server it syncs.
     *
     * @return array{key: string, type: string, label: string, description: string}
     */
    public function schemaRow(string $serverLabel): array
    {
        return match ($this) {
            self::CheckFiles => [
                'key' => $this->value,
                'type' => 'checkbox',
                'label' => 'Check Files on Disk',
                'description' => $serverLabel . NameMark::fromStars(' checks the file of each item on disk, which fills the File Exists and File Accessible columns of its *File* group. This takes longer.'),
            ],
            self::EnrichLeaves => [
                'key' => $this->value,
                'type' => 'checkbox',
                'label' => 'Fetch Episode Details',
                'description' => 'Tabularr asks for the full details of every matched episode or track, which fills the Has Intro Marker and Has Credits Marker columns and checks the file of each. This takes much longer, with one request for every 50 episodes.',
            ],
        };
    }

    /** The phrase the task's opening progress line adds when the option is on. */
    public function progressPhrase(): string
    {
        return match ($this) {
            self::CheckFiles => 'file checks',
            self::EnrichLeaves => 'per-episode detail',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Backup\Recovery\BackgroundRestoreSnapshot;
use App\Core\Utils\ByteFormatter;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * The progress page of a restore that the restore offer or the recovery page started in the
 * background, and the state its script reads at {@see PROGRESS_PATH}.
 *
 * Both gates draw it for every page request while the restore runs, so a second browser, or the
 * first one after closing the page, sees the same progress and starts nothing. The state is read
 * from the record in the runtime directory and never from the database, which the restore is
 * replacing.
 */
final readonly class BackgroundRestorePage
{
    /** Where the page's script reads how far the restore is. */
    public const string PROGRESS_PATH = '/restore-progress';

    /** The reload under the page's script, for a browser that runs none. */
    private const int REFRESH_SECONDS = 10;

    public function __construct(private ViewRenderer $viewRenderer) {}

    public function response(BackgroundRestoreSnapshot $restore, string $cspNonce): Response
    {
        $content = $this->viewRenderer->render('pages/background-restore.php', [
            'kind'         => $restore->kind,
            'backupName'   => $restore->backup,
            'step'         => $restore->step,
            'percent'      => $restore->copiedPercent(),
            'copied'       => self::copiedLine($restore),
            'progressPath' => self::PROGRESS_PATH,
            'cspNonce'     => $cspNonce,
        ]);
        $html = $this->viewRenderer->render('layout-gate.php', [
            'pageTitle'      => 'Restoring the backup',
            'contentHtml'    => $content,
            'refreshSeconds' => self::REFRESH_SECONDS,
            'cspNonce'       => $cspNonce,
            'wideShell'      => true,
        ]);

        return Response::html($html, 503)->withHeader('Cache-Control', 'no-store')->withHeader('Retry-After', '5');
    }

    /** How far the restore is, or that none runs, which the page's script reloads on. */
    public static function state(?BackgroundRestoreSnapshot $running): Response
    {
        $state = $running === null
            ? ['restore' => 'none']
            : [
                'restore' => 'running',
                'step'    => $running->step->value,
                'label'   => $running->step->label($running->kind),
                'percent' => $running->copiedPercent(),
                'copied'  => self::copiedLine($running),
            ];

        return Response::json($state)->withHeader('Cache-Control', 'no-store');
    }

    /** How much of the backup is copied, such as "1.2 GB of 3.6 GB", or '' outside the copy. */
    private static function copiedLine(BackgroundRestoreSnapshot $restore): string
    {
        $percent = $restore->copiedPercent();
        if ($percent === null) {
            return '';
        }
        $bytes = new ByteFormatter();

        return $bytes->format((int) round($restore->bytes * $percent / 100)) . ' of ' . $bytes->format($restore->bytes);
    }
}

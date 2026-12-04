<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Web\Config\VideoTranscodePrompt;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The preview player's "remember this" writes. The answers worth keeping are whether the
 * server may re-encode a video the browser cannot decode, and the resolution it converts to.
 *
 * This is not a call to `/settings/save`. That route persists whatever key it is handed,
 * with the type and category supplied by the caller. Reaching it from the player means
 * shipping `value_type=string, category=ui` in JavaScript, a second copy of metadata whose
 * purpose is to live in {@see SettingsRegistry} once and which nothing notices going stale.
 * Here the key is fixed, the value is checked against the enum that owns it, and the
 * registry supplies the rest.
 *
 * The endpoint therefore writes two fixed keys and cannot be steered onto a third.
 */
class PlayerPreferencesController
{
    /** The only keys this endpoint may write. */
    private const string TRANSCODE_KEY = 'ui.player_video_transcode';
    private const string RESOLUTION_KEY = 'ui.player_transcode_resolution';

    /** The resolution caps the conversion prompt offers, and the only accepted values. */
    private const array RESOLUTIONS = ['source', '1080p', '720p', '480p'];

    public function __construct(
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
    ) {}

    /**
     * POST /ui/player/video-transcode remembers the answers to the conversion prompt.
     *
     * The fields are `mode`, which is ask, always or never, and optionally `resolution`,
     * the cap the prompt's picker was left on. The picker is offered in the same dialog, so
     * checking remember keeps both. Remembering "always convert" while forgetting that they
     * chose 480p starts doing the expensive thing they had just declined.
     *
     * An unrecognized value is rejected rather than coerced. {@see VideoTranscodePrompt}
     * coerces on the way out, because a drifted stored value still has to read as ask, and
     * a write is someone pressing a button. Storing something they did not choose is how a
     * preference starts disagreeing with the UI that set it.
     */
    public function saveVideoTranscode(Request $request): Response
    {
        $mode = VideoTranscodePrompt::tryFrom(strtolower(trim($request->getStringInput('mode'))));
        if ($mode === null) {
            $this->logger->notice('Refused a video transcode preference: unknown mode', LogCategory::forClass(self::class));

            return ApiResponder::error('Unknown mode', 400, 'validation_error', ['field' => 'mode']);
        }

        $resolution = strtolower(trim($request->getStringInput('resolution')));
        if ($resolution !== '' && !in_array($resolution, self::RESOLUTIONS, true)) {
            $this->logger->notice(
                'Refused a video transcode preference: unknown resolution',
                LogCategory::forClass(self::class),
            );

            return ApiResponder::error('Unknown resolution', 400, 'validation_error', ['field' => 'resolution']);
        }

        $writes = [self::TRANSCODE_KEY => $mode->value];
        if ($resolution !== '') {
            $writes[self::RESOLUTION_KEY] = $resolution;
        }

        foreach ($writes as $key => $value) {
            $saveResult = $this->appSettingsRepository
                ->upsertRaw($key, $value)
                ->log($this->resultHandler, __METHOD__);

            if ($saveResult->isFailure()) {
                return ApiResponder::error(ReaderMessage::of($saveResult), 500, 'settings_save_failed');
            }
        }

        return ApiResponder::ok(['mode' => $mode->value, 'resolution' => $resolution]);
    }
}

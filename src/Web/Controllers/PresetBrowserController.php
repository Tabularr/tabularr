<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\MediaTable\OnlinePresets\OnlinePresetProblem;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PresetBrowser\LibraryDrawTurn;
use App\Web\PresetBrowser\PresetBrowser;
use App\Web\PresetBrowser\PresetYours;
use App\Web\Services\ActiveStylePresets;

/**
 * The preset browser of the column, filter, and style builders: the presets that come with the app
 * with their cards, and the details of one. A person's preset is drawn from the kept list, and the website
 * is asked only for one whose file an older list does not carry.
 */
final readonly class PresetBrowserController
{
    public function __construct(
        private PresetBrowser $browser,
        private PresetYours $yours,
        private LibraryDrawTurn $turn,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /** GET /ui/media/presets/browse, with the builder's `type`. */
    public function included(Request $request): Response
    {
        $type = trim($request->getStringQuery('type', ''));
        if (!in_array($type, PresetBrowser::BROWSED_KINDS, true)) {
            return $this->badType($type);
        }

        return $this->answer($this->browser->included($type)->log($this->resultHandler, __METHOD__));
    }

    /** POST /ui/media/presets/browse/details, with the builder's `type`, the preset's `origin`, and its `id`. */
    public function details(Request $request): Response
    {
        $type = trim($request->getStringInput('type'));
        if (!in_array($type, PresetBrowser::BROWSED_KINDS, true)) {
            return $this->badType($type);
        }
        $origin = trim($request->getStringInput('origin'));
        $id = trim($request->getStringInput('id'));
        if ($origin === 'online') {
            self::releaseSession();

            return $this->answer($this->browser->onlineDetails($type, $id, time())->asAnswer()->log($this->resultHandler, __METHOD__));
        }
        if ($origin !== 'included') {
            $this->logger->notice('Preset details were asked for from origin ' . $origin . '.', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => NameMark::fromStars('Choose *Included* or *Online*.')], 400);
        }
        $details = $this->browser->includedDetails($type, $id)->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($details->isFailure()) {
            return $this->answer($details);
        }

        return Response::json(['ok' => true, 'data' => ['details' => $details->getValue(), 'preview' => null]]);
    }

    /**
     * POST /ui/media/presets/browse/yours, with the builder's `type`, the preset's `origin`, its `id`, and
     * the page's `draw_id` of the drawing. It reads the person's own library and sends nothing anywhere.
     */
    public function yours(Request $request): Response
    {
        $type = trim($request->getStringInput('type'));
        if (!in_array($type, PresetBrowser::BROWSED_KINDS, true)) {
            return $this->badType($type);
        }
        self::releaseSession();
        $origin = trim($request->getStringInput('origin')) === 'online' ? 'online' : 'included';
        if ($type === TagSetFile::KIND) {
            return $this->answer($this->yours->tagSet($origin, trim($request->getStringInput('id')), time(), trim($request->getStringInput('draw_id')))->asAnswer()->log($this->resultHandler, __METHOD__));
        }

        $styleIds = ActiveStylePresets::idsOf($request->getStringInput('style_preset_ids'));

        return $this->answer($this->yours->yours($type, $origin, trim($request->getStringInput('id')), time(), trim($request->getStringInput('draw_id')), $styleIds)->asAnswer()->log($this->resultHandler, __METHOD__));
    }

    /**
     * POST /ui/media/presets/browse/yours/drop, with the `draw_id` of a drawing its page no longer waits for,
     * because the person stepped to another preset or closed the dialog. The drawing stops at its next step.
     */
    public function dropYours(Request $request): Response
    {
        $this->turn->drop(trim($request->getStringInput('draw_id')));

        return Response::json(['ok' => true, 'data' => []]);
    }

    /** Lets the browser's other requests go on while the website takes its time. Nothing after this writes the session. */
    private static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function badType(string $type): Response
    {
        $this->logger->notice('The preset browser was asked for type ' . $type . '.', LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => 'Choose column, filter, style, or tag set.'], 400);
    }

    /** @param Result<array<mixed>> $result */
    private function answer(Result $result): Response
    {
        if ($result->isSuccess()) {
            return Response::json(['ok' => true, 'data' => $result->getValue()]);
        }
        $problem = $result->getFailureReason();
        $this->logger->notice('The preset browser answered a failure: ' . $result->getMessage(), LogCategory::forClass(self::class));
        if ($problem instanceof OnlinePresetProblem) {
            return Response::json(['ok' => false, 'error' => $problem->sentence(), 'problem' => $problem->value, 'passing' => $problem->isPassing()], $problem === OnlinePresetProblem::Off ? 409 : 502);
        }

        return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 404);
    }
}

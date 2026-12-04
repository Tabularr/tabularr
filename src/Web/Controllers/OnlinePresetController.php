<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\MediaTable\OnlinePresets\OnlinePresetEntry;
use App\MediaTable\OnlinePresets\OnlinePresetLink;
use App\MediaTable\OnlinePresets\OnlinePresetProblem;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\OnlinePresetBrowser;

/**
 * The builders' Online Presets: the list, one preset to preview, one a person named by its link, and that one
 * was saved. All are posted, so no other website's page makes the app ask. Send to My Tabularr opens a page
 * here, {@see received()}, which asks nothing and saves nothing until the person's own review.
 */
final readonly class OnlinePresetController
{
    /** The key of the media table's address that opens the review of a preset Send to My Tabularr sent. */
    public const string RECEIVED = 'preset-review';

    /** The key of the media table's address that opens the review of a collection Send All sent. */
    public const string RECEIVED_COLLECTION = 'collection-review';

    /** The media table's address, which opens on a new install too, where the home page leads to Setup's Welcome. */
    private const string TABLE = '/media';

    public function __construct(
        private OnlinePresetBrowser $browser,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * POST /ui/media/presets/online/list, with the builder's `type`. A problem also says in `retry_in` how many
     * seconds are left before Tabularr asks the website again.
     */
    public function list(Request $request): Response
    {
        $type = self::type($request);
        self::releaseSession();
        if ($type === null) {
            return $this->badType();
        }
        $listed = $this->browser->list($type, time())->log($this->resultHandler, __METHOD__);

        // The wait begins when the read failed, which can be many seconds after this request began, so what is left
        // of it is counted from now.
        return $this->answer($listed, $listed->isFailure() ? ['retry_in' => $this->browser->retryIn(time())] : []);
    }

    /** POST /ui/media/presets/online/preview, with the builder's `type` and the preset's `id`. */
    public function preview(Request $request): Response
    {
        $type = self::type($request);
        self::releaseSession();

        return $type === null ? $this->badType() : $this->answer($this->browser->preview($type, trim($request->getStringInput('id')), time())->log($this->resultHandler, __METHOD__));
    }

    /**
     * POST /ui/media/presets/online/link, with the text a person pasted as `link` and the builder's `type`, or
     * none for Send to My Tabularr, which opens the builder of the preset's own kind. It asks for that one
     * preset whether Online Presets is on or off, after the page of an address that opened by itself has posted {@see arrival()}.
     */
    public function link(Request $request): Response
    {
        $wanted = trim($request->getStringInput('type'));
        $type = $wanted === '' ? null : self::type($request);
        if ($wanted !== '' && $type === null) {
            return $this->badType();
        }
        $id = OnlinePresetLink::presetId($request->getStringInput('link'));
        if ($id === null) {
            $this->logger->notice('A pasted text was asked for as a preset\'s link and is none.', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'This is not a link to a preset on ' . OnlinePresetClient::HOST . '. A preset\'s link starts with https://' . OnlinePresetClient::HOST . '/p/.'], 422);
        }
        $arrival = $this->arrival($request);
        if ($arrival !== null) {
            return $arrival;
        }
        self::releaseSession();

        $named = $this->browser->named($type, $id, time())->log($this->resultHandler, __METHOD__);
        if ($named->isFailure() && !$named->getFailureReason() instanceof OnlinePresetProblem) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($named)], 422);
        }

        return $this->answer($named);
    }

    /** POST /ui/media/presets/online/newer, with the builder's `type`: the latest version of each preset the daily list holds. */
    public function newer(Request $request): Response
    {
        $type = self::type($request);
        self::releaseSession();

        return $type === null ? $this->badType() : $this->answer($this->browser->newer($type, time())->log($this->resultHandler, __METHOD__));
    }

    /** POST /ui/media/presets/online/update, with the builder's `type` and the saved preset's `preset_id`: See What Changed. */
    public function update(Request $request): Response
    {
        $type = self::type($request);
        self::releaseSession();
        if ($type === null) {
            return $this->badType();
        }
        $result = $this->browser->update($type, trim($request->getStringInput('preset_id')), time())->log($this->resultHandler, __METHOD__);
        if ($result->isFailure() && !$result->getFailureReason() instanceof OnlinePresetProblem) {
            $this->logger->notice('A newer version was asked for of a preset that has none: ' . $result->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 404);
        }

        return $this->answer($result);
    }

    /**
     * GET /presets/import/{id}, which Send to My Tabularr opens in the person's own browser. It saves nothing
     * and asks nothing: it opens the media table, whose page asks for the preset and opens its review. It leads to
     * /media rather than the home page, because a new install sends its home page to Setup's Welcome, which opens
     * no review, and /media always opens the table.
     */
    public function received(Request $request): Response
    {
        $id = Cast::toString($request->getRouteParam('id', ''));
        if (!OnlinePresetEntry::isId($id)) {
            $this->logger->notice('Send to My Tabularr opened a page with no preset\'s ID.', LogCategory::forClass(self::class));

            return Response::redirect('/');
        }

        return Response::redirect(self::TABLE . '#' . self::RECEIVED . '=' . $id);
    }

    /**
     * POST /ui/media/presets/online/collection, with a collection's link as `link`: one review of every preset
     * of it, whether Online Presets is on or off, after the page of an address that opened by itself has posted {@see arrival()}.
     */
    public function collection(Request $request): Response
    {
        $id = OnlinePresetLink::collectionId($request->getStringInput('link'));
        if ($id === null) {
            $this->logger->notice('A pasted text was asked for as a collection\'s link and is none.', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'This is not a link to a collection on ' . OnlinePresetClient::HOST . '.'], 422);
        }
        $arrival = $this->arrival($request);
        if ($arrival !== null) {
            return $arrival;
        }
        self::releaseSession();

        return $this->answer($this->browser->collection($id, time())->log($this->resultHandler, __METHOD__));
    }

    /**
     * GET /presets/import/collection/{id}, which Send All to My Tabularr opens. Like {@see received()}, it
     * asks nothing and saves nothing, and leads to the media table at /media.
     */
    public function receivedCollection(Request $request): Response
    {
        $id = Cast::toString($request->getRouteParam('id', ''));
        if (!OnlinePresetEntry::isId($id)) {
            $this->logger->notice('Send All to My Tabularr opened a page with no collection\'s ID.', LogCategory::forClass(self::class));

            return Response::redirect('/');
        }

        return Response::redirect(self::TABLE . '#' . self::RECEIVED_COLLECTION . '=' . $id);
    }

    /**
     * POST /ui/media/presets/online/saved, with the preset's `id`, after it was saved, and `named` when the
     * person named it by its link or sent it. Whatever the website answers is fine.
     */
    public function saved(Request $request): Response
    {
        self::releaseSession();
        $told = $this->browser->saved(trim($request->getStringInput('id')), $request->getStringInput('named') === '1')->log($this->resultHandler, __METHOD__);

        return Response::json(['ok' => true, 'data' => ['told' => $told->isSuccess()]]);
    }

    /**
     * The answer to the page an address opened by itself, which posts `arrival` before it asks for anything:
     * `ask_first` says whether Online Presets is off, and the website is asked nothing. Any page can open that
     * address, so while Online Presets is off the page asks the person first, and it posts again without
     * `arrival` once they agree. With Online Presets on the person already agreed to requests.
     */
    private function arrival(Request $request): ?Response
    {
        return $request->getStringInput('arrival') === '1' ? Response::json(['ok' => true, 'data' => ['ask_first' => !$this->browser->isOn()]]) : null;
    }

    /** Lets the browser's other requests go on while the website takes its time. Nothing after this writes the session. */
    private static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private static function type(Request $request): ?string
    {
        $type = trim($request->getStringInput('type'));

        return in_array($type, OnlinePresetEntry::KINDS, true) ? $type : null;
    }

    private function badType(): Response
    {
        $this->logger->notice('Online presets were asked for with no builder\'s type.', LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => 'Choose column, filter, or style.'], 400);
    }

    /**
     * An answer the builder shows. A problem carries its name, so the builder can offer what helps, and what
     * `$more` adds.
     *
     * @param Result<array<mixed>> $result
     * @param array<string, int> $more
     */
    private function answer(Result $result, array $more = []): Response
    {
        if ($result->isSuccess()) {
            return Response::json(['ok' => true, 'data' => $result->getValue()]);
        }
        $problem = $result->getFailureReason();
        if (!$problem instanceof OnlinePresetProblem) {
            $this->logger->warning('Online presets were not answered: ' . $result->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }
        $this->logger->notice('Online presets were not answered: ' . $problem->value, LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => $problem->sentence(), 'problem' => $problem->value, 'passing' => $problem->isPassing()] + $more, $problem === OnlinePresetProblem::Off ? 409 : 502);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagReads;
use App\Library\TitleTags\State\TitleTagRemoteClear;
use App\Library\TitleTags\State\TitleTagSender;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\State\TitleTagSendStatus;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagPinStore;
use App\Library\TitleTags\TitleTagReferenceStore;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;

/**
 * The three authorities of the tag state and the sender over one test database, built the way
 * the container builds them, so a test that needs one of them to satisfy a constructor gets real
 * ones that share their database.
 *
 * The default gateway records rather than sends and the default registry of connections serves
 * none, so a send is postponed as unavailable in the many tests that are not about sending. The
 * history the changes write lives in the runtime database, which the test database attaches.
 */
final class TitleTagStackFactory
{
    public readonly TitleTagSends $sends;
    public readonly TitleTagChanges $changes;
    public readonly TitleTagReads $reads;
    public readonly TitleTagSendStatus $status;
    public readonly TitleTagSatelliteMirror $mirror;
    public readonly RemoteTagGatewayRegistry $registry;
    public readonly RemoteTagConnectionResolver $resolver;
    public readonly TitleTagSender $sender;
    public readonly TitleTagRemoteClear $remoteClear;
    public readonly RecordingRemoteTagGateway $gateway;
    private readonly ResultHandler $resultHandler;
    private readonly MediaWriteTransaction $transaction;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $factory,
        MediaWriteTransaction $transaction,
        ?RecordingRemoteTagGateway $gateway = null,
        ?StubConnectionRegistry $connections = null,
        ?RemoteTagGatewayRegistry $registry = null,
        ?StubMediaServerPause $pause = null,
    ) {
        RuntimeAttachment::ensure($mainDatabase->getDb());
        $this->gateway = $gateway ?? new RecordingRemoteTagGateway();
        $resultHandler = new ResultHandler($logger);
        $this->resultHandler = $resultHandler;
        $this->transaction = $transaction;
        $this->sends = new TitleTagSends($mainDatabase, $logger, $factory);
        $this->changes = new TitleTagChanges($mainDatabase, $logger, $factory, $transaction, $this->sends);
        $this->reads = new TitleTagReads($mainDatabase, $logger, $factory, $transaction, $this->changes, $this->sends);
        $this->status = new TitleTagSendStatus($mainDatabase, $logger, $factory);
        $this->mirror = new TitleTagSatelliteMirror($mainDatabase, $logger, $factory);
        $this->registry = $registry ?? RemoteTagPushFixture::registry($this->gateway);
        $this->resolver = new RemoteTagConnectionResolver($mainDatabase, $logger, $factory, $connections ?? StubConnectionRegistry::empty());
        $this->sender = new TitleTagSender(
            $mainDatabase,
            $logger,
            $factory,
            $this->sends,
            $this->reads,
            $this->registry,
            $this->resolver,
            $this->mirror,
            $transaction,
            $resultHandler,
            $pause ?? new StubMediaServerPause(),
            RemoteTagPushFixture::satellites($mainDatabase, $logger),
        );
        $this->remoteClear = new TitleTagRemoteClear($mainDatabase, $logger, $factory, $transaction, $this->sends, $this->sender, $this->status, $resultHandler);
    }

    /** A stack over a test database with its own transaction runner. */
    public static function over(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $factory): self
    {
        return new self($mainDatabase, $logger, $factory, new MediaWriteTransaction($mainDatabase, $logger, $factory));
    }

    /** The tag service over this stack's changes, sends, and sender. */
    public function tagService(
        TitleTagRepository $tags,
        TitleTagAssignmentRepository $assignments,
        TitleTagReferenceStore $references,
        TitleTagPinStore $pins,
    ): TitleTagService {
        return new TitleTagService($tags, $assignments, $references, $pins, $this->transaction, $this->sender, $this->changes, $this->sends, $this->resultHandler);
    }
}

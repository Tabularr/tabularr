<?php

declare(strict_types=1);

namespace App\Core\Models;

use App\Core\ScriptTaskApi;
use App\Core\Utils\ResultHandler;

/**
 * Carries the outcome of an operation as a value.
 *
 * A Success means the task ran and completed, having performed work or satisfied a gate. A
 * NoOp means it was skipped because no work was needed. A Failure means it failed.
 *
 * Success and NoOp are both non-error paths, and a caller continues on either. Only a
 * Failure triggers error handling and stops a batch or pipeline.
 *
 * @template-covariant T
 */
#[ScriptTaskApi('Every answer is a Result.')]
final class Result
{
    // The covariant T is sound despite this property being mutable, because $value is
    // written only inside the static factories, before the instance escapes to a caller.
    // No external code can write a T.
    /** @var T */
    private mixed $value = null;

    private bool $handled = false;

    /**
     * The key {@see ResultHandler} gave the Events row its log line made, or null when its line
     * made none. An outer Result that carries this one as a cause folds that row into its own.
     */
    private ?string $eventKey = null;

    /** @var self<mixed>|null */
    private ?self $cause = null;

    private ?string $category = null;

    /** A domain's typed refusal reason, independent of the displayed message. */
    private ?\UnitEnum $failureReason = null;

    /** The message with the paths it names kept apart, for an answer that spells them itself. */
    private ?PathMessage $pathMessage = null;

    private function __construct(
        private readonly ResultStatus   $resultStatus,
        private readonly ?ResultSubtype $resultSubtype,
        private readonly string         $message,
        private LogLevel       $logLevel,
    ) {}

    /** @return $this */
    public function log(ResultHandler $handler, ?string $origin = null): self
    {
        $handler->log($this, $origin);
        return $this;
    }

    /**
     * Attaches the Result this one was translated from at a boundary.
     *
     * ResultHandler appends the cause chain to the logged line and marks each cause handled,
     * so the lineage lands in one correlated log entry. A failure whose cause chain holds a
     * {@see SkipReason} is a file skipped on purpose, so it is logged at Info when its own level
     * is higher, and a failure for any other reason keeps its level.
     *
     * @param self<mixed> $cause
     * @return $this
     */
    public function withCause(self $cause): self
    {
        $this->cause = $cause;
        if ($this->isFailure() && in_array($this->logLevel, [LogLevel::Notice, LogLevel::Warning, LogLevel::Error], true) && self::skipsOnPurpose($cause)) {
            $this->logLevel = LogLevel::Info;
        }

        return $this;
    }

    /**
     * Whether the chain from `$result` holds a failure for a {@see SkipReason}. Each result is read
     * once, so a chain that leads back to itself ends.
     *
     * @param self<mixed> $result
     */
    private static function skipsOnPurpose(self $result): bool
    {
        $seen = [];
        for ($at = $result; $at !== null && !isset($seen[spl_object_id($at)]); $at = $at->cause) {
            $seen[spl_object_id($at)] = true;
            if ($at->isFailure() && $at->failureReason instanceof SkipReason) {
                return true;
            }
        }

        return false;
    }

    /** @return self<mixed>|null */
    public function getCause(): ?self
    {
        return $this->cause;
    }

    /**
     * Attaches a short category name such as `MetadataMergeService`, which the logger renders
     * as a structured field rather than a prefix in the message string.
     *
     * @return $this
     */
    public function withCategory(string $category): self
    {
        $this->category = $category;
        return $this;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    /**
     * Attaches a domain's typed reason for this failure, such as {@see FailureCause}, which a
     * caller reads without parsing the message.
     *
     * @return $this
     */
    public function withFailureReason(\UnitEnum $reason): self
    {
        $this->failureReason = $reason;
        return $this;
    }

    /**
     * Attaches the message with the paths it names kept apart from its words, so an answer can
     * spell each path as the person's own computer names it, through
     * {@see ReaderMessage::of()}. The Result's own message is `$message->text()`, which the
     * log reads.
     *
     * @return $this
     */
    public function withPathMessage(PathMessage $message): self
    {
        $this->pathMessage = $message;
        return $this;
    }

    public function getPathMessage(): ?PathMessage
    {
        return $this->pathMessage;
    }

    /**
     * Changes the level {@see log()} writes this Result's message at.
     *
     * @return $this
     */
    public function withLogLevel(LogLevel $logLevel): self
    {
        $this->logLevel = $logLevel;
        return $this;
    }

    /**
     * Marks a Result its caller answers a request with.
     *
     * A refused value drops to notice, because the answer tells whoever sent it. The code that
     * refused it states a higher level for the callers nobody waits for, such as a schedule.
     *
     * @return $this
     */
    public function asAnswer(): self
    {
        if ($this->isInvalidArgumentFailure() && in_array($this->logLevel, [LogLevel::Warning, LogLevel::Error], true)) {
            $this->logLevel = LogLevel::Notice;
        }
        return $this;
    }

    /**
     * A success means the task ran and completed, having performed work or satisfied a gate.
     * Execution proceeds normally.
     *
     * @return self<null>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function success(string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<null> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        return $result;
    }

    /** @return self<bool> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithBool(bool $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<bool> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /** @return self<string> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithString(string $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<string> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /** @return self<int> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithInt(int $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<int> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /** @return self<int|null> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithNullableInt(?int $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<int|null> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /** @return self<float> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithFloat(float $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<float> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /** @return self<float|null> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithNullableFloat(?float $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<float|null> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /**
     * @template TArr of array
     * @param TArr $value
     * @return self<TArr>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithArray(array $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<TArr> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /**
     * @template TObj of object
     * @param TObj $value
     * @return self<TObj>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithObject(object $value, string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        /** @var self<TObj> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /**
     * @template TObj of object
     * @param TObj|null $value
     * @param class-string<TObj> $objectClass
     * @return self<TObj|null>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function successWithNullableObject(
        ?object $value,
        string $objectClass,
        string $message = '',
        LogLevel $logLevel = LogLevel::Info,
    ): self {
        if ($value !== null && !$value instanceof $objectClass) {
            return self::invalidArgumentFailure(
                'Nullable Result value does not match its declared object class.',
                LogLevel::Error,
            );
        }
        /** @var self<TObj|null> $result */
        $result = new self(ResultStatus::Success, null, $message, $logLevel);
        $result->value = $value;
        return $result;
    }

    /**
     * Whether this Result is a Failure or a NoOp.
     *
     * @phpstan-assert-if-true =self<never> $this
     */
    public function isFailureOrNoOp(): bool
    {
        return $this->resultStatus === ResultStatus::Failure || $this->resultStatus === ResultStatus::NoOp;
    }

    /** Whether this Result is on a non-error path, which Success and NoOp both are. */
    public function isSuccessOrNoOp(): bool
    {
        return $this->resultStatus === ResultStatus::Success || $this->resultStatus === ResultStatus::NoOp;
    }

    /**
     * Creates a Result carrying the never type, so the failure and no-op factories satisfy
     * their `@return self<never>` annotation. PHPStan infers `Result<mixed>` from a bare
     * `new self()`.
     *
     * @return self<never>
     */
    private static function neverResult(ResultStatus $status, ?ResultSubtype $subtype, string $message, LogLevel $logLevel): self
    {
        /** @var self<never> $result */
        $result = new self($status, $subtype, $message, $logLevel);
        return $result;
    }

    /**
     * A no-op is an expected outcome where no work was needed, such as empty input, nothing
     * to change, or unmet preconditions. The task is handled and nothing executed.
     *
     * @return self<never>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function noOp(string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        return self::neverResult(ResultStatus::NoOp, null, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function commandFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::CommandFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function databaseFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::DatabaseFailure, $message, $logLevel);
    }

    /**
     * A write that failed because the database or its WAL and SHM sidecars are not writable
     * by this process, which is a cross-user file-ownership problem rather than a code bug.
     *
     * It is separate from {@see databaseFailure()} so a caller can log once and skip
     * best-effort work instead of treating it as a hard error. The level defaults to warning
     * for the same reason.
     *
     * @return self<never>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function databaseReadOnlyFailure(string $message, LogLevel $logLevel = LogLevel::Warning): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::DatabaseReadOnlyFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function dependencyFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::DependencyFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function fileNotFoundFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::FileNotFoundFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function fileSizeFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::FileSizeFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function fileSystemFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::FileSystemFailure, $message, $logLevel);
    }

    /**
     * A value that was refused.
     *
     * The level defaults to notice, because whoever sent the value reads the refusal in the
     * answer. A caller no person waits for, or a broken invariant, states a higher level, so
     * it keeps its row on Events.
     *
     * @return self<never>
     */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function invalidArgumentFailure(string $message, LogLevel $logLevel = LogLevel::Notice, ?\UnitEnum $reason = null): self
    {
        $result = self::neverResult(ResultStatus::Failure, ResultSubtype::InvalidArgumentFailure, $message, $logLevel);
        $result->failureReason = $reason;

        return $result;
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function invalidFileExtensionFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::InvalidFileExtensionFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function invalidJsonFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::InvalidJsonFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function invalidMetadataFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::InvalidMetadataFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function logicFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::LogicFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function parsingFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::ParsingFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function runtimeFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::RuntimeFailure, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function unexpectedValueFailure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, ResultSubtype::UnexpectedValueFailure, $message, $logLevel);
    }


    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function fileInUseNoOp(string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        return self::neverResult(ResultStatus::NoOp, ResultSubtype::FileInUseNoOp, $message, $logLevel);
    }

    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function dryRunNoOp(string $message = '', LogLevel $logLevel = LogLevel::Info): self
    {
        return self::neverResult(ResultStatus::NoOp, ResultSubtype::DryRunNoOp, $message, $logLevel);
    }


    /** @return self<never> */
    #[\NoDiscard("Result must be returned up the chain or logged via ->log(\$resultHandler).")]
    public static function failure(string $message, LogLevel $logLevel = LogLevel::Error): self
    {
        return self::neverResult(ResultStatus::Failure, null, $message, $logLevel);
    }

    /**
     * Unwraps the payload.
     *
     * The caller establishes that the Result is a success first, through isFailure() or
     * isSuccess(). On a Failure the payload is null whatever T declares.
     *
     * @return T
     */
    public function getValue(): mixed
    {
        if ($this->resultStatus === ResultStatus::Failure) {
            trigger_error(
                'Result::getValue() called on a failure Result ("' . $this->message . '"). Check isFailure() before unwrapping.',
                E_USER_WARNING,
            );
        }
        return $this->value;
    }

    public function getStatus(): ResultStatus
    {
        return $this->resultStatus;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getSubtype(): ?ResultSubtype
    {
        return $this->resultSubtype;
    }

    public function getFailureReason(): ?\UnitEnum
    {
        return $this->failureReason;
    }

    public function getLogLevel(): LogLevel
    {
        return $this->logLevel;
    }

    public function isHandled(): bool
    {
        return $this->handled;
    }

    public function markHandled(?string $eventKey = null): void
    {
        $this->handled = true;
        $this->eventKey ??= $eventKey;
    }

    /** The key of the Events row this Result's log line made, or null when it made none. */
    public function eventKey(): ?string
    {
        return $this->eventKey;
    }

    public function isSuccess(): bool
    {
        return $this->resultStatus === ResultStatus::Success;
    }

    /**
     * Whether this Result is a NoOp, which carries no value.
     *
     * The `=` narrows only the true branch, because a Result that is not a NoOp may still be a
     * Failure, which carries no value either, so the false branch says nothing about the value.
     *
     * @phpstan-assert-if-true =self<never> $this
     */
    public function isNoOp(): bool
    {
        return $this->resultStatus === ResultStatus::NoOp;
    }

    /**
     * Whether this Result is a Failure, which carries no value.
     *
     * The `=` narrows only the true branch, because a Result that is not a Failure may still be a
     * NoOp, which carries no value either, so the false branch says nothing about the value.
     *
     * @phpstan-assert-if-true =self<never> $this
     */
    public function isFailure(): bool
    {
        return $this->resultStatus === ResultStatus::Failure;
    }

    public function isSubtype(ResultSubtype $subtype): bool
    {
        return $this->resultSubtype === $subtype;
    }

    public function isCommandFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::CommandFailure);
    }

    public function isDatabaseFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::DatabaseFailure);
    }

    public function isDatabaseReadOnlyFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::DatabaseReadOnlyFailure);
    }

    public function isFileNotFoundFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::FileNotFoundFailure);
    }

    public function isFileSizeFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::FileSizeFailure);
    }

    public function isFileSystemFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::FileSystemFailure);
    }

    public function isInvalidArgumentFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::InvalidArgumentFailure);
    }

    public function isInvalidFileExtensionFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::InvalidFileExtensionFailure);
    }

    public function isInvalidJsonFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::InvalidJsonFailure);
    }

    public function isInvalidMetadataFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::InvalidMetadataFailure);
    }

    public function isLogicFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::LogicFailure);
    }

    public function isParsingFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::ParsingFailure);
    }

    public function isRuntimeFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::RuntimeFailure);
    }

    public function isUnexpectedValueFailure(): bool
    {
        return $this->isSubtype(ResultSubtype::UnexpectedValueFailure);
    }

    public function isFileInUseNoOp(): bool
    {
        return $this->isSubtype(ResultSubtype::FileInUseNoOp);
    }

    public function isDryRunNoOp(): bool
    {
        return $this->isSubtype(ResultSubtype::DryRunNoOp);
    }
}

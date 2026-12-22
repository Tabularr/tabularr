---
covers:
  - src/Core/Models/Result.php
  - src/Core/Models/ResultStatus.php
  - src/Core/Models/ResultSubtype.php
  - src/Core/Models/LogLevel.php
  - src/Core/Utils/ResultHandler.php
---

# Result Flow

`Result` is a pure return object, and `ResultHandler` owns the logging and output policy.
The binding rules live in
[`CODING_STANDARDS.md`](./CODING_STANDARDS.md#result-class-no-exceptions), and this
document is the full pattern reference for anyone writing or reading a `Result`.

## Rule of Thumb (3 Choices)

A received `Result` is handled, propagated, or translated.

1. Handle it with `ResultHandler` at an output boundary, meaning a task, a workflow, a
   command, or a controller.
2. Propagate it by returning the same `Result` unchanged when there is no extra context to
   add.
3. Translate it by returning a new `Result` when crossing an abstraction boundary or
   improving the domain meaning. Attach the inner result with `->withCause($inner)`, which
   folds the inner message into the outer log line as `… | cause: …`, so the lineage lands
   in one correlated entry. The Events row of a warning or an error shows the cause as its own
   sentence instead, as [LOGGING.md](./LOGGING.md#events) says. Pre-logging the inner result separately stays safe, because
   logging is idempotent, and it is not required at a translation site. A cause logged first as a
   warning or an error keeps its own log line, and its Events row gives way to the outer line's, so
   one cause chain is one row.

Two questions decide it. Is there meaningful context to add? If not, propagate, and if so,
translate. Is this an output boundary? If so, handle it with `ResultHandler`.

## Generics — annotate the payload

`Result` is a PHPStan generic (`@template T`) unwrapped via `getValue(): T`. Always annotate:

```php
/** @return Result<array<int, array{id: int, name: string}>> */
public function listRules(): Result { … }

/** @return Result<MediaInfoRecord> */
public function read(string $path): Result { … }

/** @return Result<null> */   // No payload: the caller checks success or failure.
public function delete(int $id): Result { … }
```

- A producer builds its payload with a typed factory, such as `Result::successWithArray(...)`,
  `::successWithInt(...)` or `::successWithObject($record)`. A bare `success()` is
  `Result<null>`. Every `*Failure()` and `*NoOp()` factory is `Result<never>`, so a failure
  fits any producer's declared `Result<X>`. A method that returns a payload or a failure is
  annotated with the payload type, and the failure branch fits automatically.
- A consumer checks `isFailure()` or `isSuccess()` before `getValue()`, and does not use a
  `Result` in a boolean context, because an object is always truthy. `getValue()` on a
  failure fires an `E_USER_WARNING` tripwire, and the payload is always `null` there. It is a
  `trigger_error` rather than a `throw`, and it never touches the `Logger`, because a
  `Result` is a pure value object. A no-op unwrap does not trip it.
- There is exactly one unwrap method, `getValue()`. There are no per-type getters such as
  `getArrayData()`, and `@return Result` is always written with its type argument.

## The logging contract

Every `Result` is logged before it dies. An unlogged `Result` means its message, which may
be a failure, vanishes.

- Log it at the point where it is inspected, meaning where its status is checked or its
  payload unwrapped. Returning it up the chain instead passes the duty to the caller, and
  whoever finally consumes it logs before discarding it.
- Logging where it is inspected and then propagating is safe and normal, because
  `ResultHandler::log()` is idempotent and `isHandled()` makes a second upstream `log()` a
  no-op. The forbidden state is a `Result` that is never logged, rather than one that passes
  two log points.
- A `Result` is not dropped on the floor, as `$service->doThing();` with the return ignored
  does, and a failure is not swallowed into a default such as `return [];` or
  `return null;` without being logged first. Best-effort side work, such as a cache write or
  a Mercure publish, follows the same rule: log once, then carry on.
- `$result->log($handler, __METHOD__)` is a fluent alias for `$handler->log($result, …)`.
  Pick one form per file.
- The log levels are the `App\Core\Models\LogLevel` enum. The factory defaults cover almost
  every call: `Info` for a success or a no-op, `Error` for a failure, `Warning` for
  `databaseReadOnlyFailure`, and `Notice` for `invalidArgumentFailure`, a refused value.
  `ResultHandler` maps the enum in one exhaustive `match`, so a new level is a PHPStan error and
  a mistyped level is impossible.
- A failure reason that is a `SkipReason`, such as `MovLanguageRefusal`, says that a file is skipped on
  purpose, so `withCause()` logs every failure that wraps it at Info when its own level is higher, and
  a processor, a writer, or a task that wraps the refusal in its own message adds no Error line and no
  row on the Events page. A failure for any other reason keeps its level.

```php
// Bad: the return value and its message are discarded.
$this->repository->save($item);

// Bad: the failure is swallowed without logging its message.
$result = $this->repository->save($item);
if ($result->isFailure()) {
    return; // The message is lost.
}

// Good: logged at the inspection point, and propagating after logging is safe.
$result = $this->repository->save($item);
$this->resultHandler->log($result, __METHOD__);
if ($result->isFailure()) {
    return $result;
}

// Good: consumed into a default, because it was logged first.
$result = $this->repo->list();
$this->resultHandler->log($result, __METHOD__);
if ($result->isFailure()) {
    return [];
}
$rules = $result->getValue(); // PHPStan knows T from the producer's annotation
```

## Exceptions stop at the adapter boundary

PHP itself throws, from `SQLite3` with exceptions enabled, from `JSON_THROW_ON_ERROR`, from
`DateTimeImmutable`, and from vendor libraries, and that is expected. Catch those in the
adapter class that wraps the library and translate them to `Result::*Failure()` there. An
exception does not cross a layer boundary in this codebase, and a `catch` block does not
swallow. It logs, re-throws, or produces a failure `Result`.

## Text for a reader

`getMessage()` is for the log. An answer shows `ReaderMessage::of($result)`, which returns the
same text for every Result except a database failure. That failure carries SQLite's own words,
so a reader gets one shared sentence, and a full disk, a busy database, and a read-only one
each get their own.

- A database failure whose message is written for the reader says so with
  `->withFailureReason(MessageAudience::Reader)`.
- A failure built from another one puts `ReaderMessage::of($inner)` in its message and attaches
  `$inner` with `->withCause()`. The log line then holds the inner text once.
- A controller that answers a Result whose refusal is logged above notice for other callers logs
  it with `->asAnswer()->log(...)`.
- A message that names a path the reader should see as the Libraries page shows it carries the
  sentence with its paths kept apart, a `PathMessage`, through `->withPathMessage()`, and its own
  message is that sentence's `text()`. The answer passes a speller, as
  `ReaderMessage::of($result, $pathDisplay->display(...))`, and the reader reads each path through
  it. [PATHS.md](./PATHS.md) says which messages do.

## Enforcement

- `#[\NoDiscard]` sits on every `Result` factory, which PHP 8.5 supports, so creating a
  `Result` and dropping it is an engine and PHPStan warning.
- `ResultMustBeHandledRule` flags any Result-valued statement that is neither returned,
  assigned nor `->log()`'d.
- `ResultMarkHandledOutsideHandlerRule` keeps `markHandled()` public only for
  `ResultHandler`. Calling it elsewhere stamps a `Result` as handled without logging it,
  which is a swallow every other rule would then accept.
- `ResultGetValueRequiresSuccessCheckRule`, `ResultNotUnwrappedInBooleanContextRule`,
  `ResultNotCheckedAfterAssignRule`, `ResultFailureMustUseSubtypeHelperRule`, and
  `ResultHappyPathBuriedRule` are described in the rules index in `CODING_STANDARDS.md`.

A `Result` never logs itself, from `__destruct()` or at construction. Either would log at
garbage-collection time, couple a value object to the logger, lose the `__METHOD__` context,
make a destructor fatal on a throw, and log twice as results propagate. Logging stays
explicit at the boundary, and the analyzer enforces that it happens.

## Conventions

- `Result` performs no logging, and `ResultHandler` owns the log-level and output decisions.
- A subtype helper such as `commandFailure`, `databaseFailure`, or `invalidJsonFailure` is
  preferred over a generic failure.
- A message is understood on first reading and says what to do next. A severe failure surfaces to the user at an output
  boundary rather than being dropped.

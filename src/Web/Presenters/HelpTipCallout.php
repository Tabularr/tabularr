<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\ResultHandler;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Help\HelpTopics;

/**
 * A help tip as an info callout with the X every tip has, or nothing once it is dismissed, and
 * whether a tip a view writes itself shows.
 *
 * `WebRuntimeBootstrapper::beginRequest()` builds one per request as the `$helpTipCallout`
 * template global, so the dismissals it holds are never older than the request. They are
 * read on the first render, which keeps a request that shows no tip off the `notices`
 * table. A dismissal hides the tip only at the version the user saw, so raising
 * {@see HelpTip::version()} shows it again.
 *
 * A tip shortens a help page, and its Learn More link opens that page in the help panel while
 * some shipped page claims the tip's topic. Its X is {@see Callout}'s, which posts the stored key
 * to `/notices/dismiss` and removes the callout. See docs/HEALTH.md "Notices".
 */
final class HelpTipCallout
{
    /** @var array<string, string>|null the version each dismissed tip was dismissed at */
    private ?array $dismissed = null;

    /**
     * @param \Closure(): array<string, string> $readDismissed the version each dismissed tip was dismissed at
     * @param HelpTopics $topics the topics the shipped help pages claim, which draw a Learn More link
     */
    public function __construct(
        private readonly \Closure $readDismissed,
        private readonly HelpTopics $topics,
    ) {}

    /** A presenter that reads the dismissals from `notices` when it first renders a tip. */
    public static function fromNotices(NoticeRepository $notices, ResultHandler $resultHandler, HelpTopics $topics): self
    {
        return new self(static function () use ($notices, $resultHandler): array {
            $noticesResult = $notices->all(NoticeKind::Help)->log($resultHandler, __METHOD__);
            $dismissed = [];
            foreach ($noticesResult->isSuccess() ? $noticesResult->getValue() : [] as $key => $notice) {
                if ($notice->dismissedAt !== null) {
                    $dismissed[$key] = $notice->fingerprint;
                }
            }

            return $dismissed;
        }, $topics);
    }

    /**
     * The presenter a view was given as the `$helpTipCallout` global, or one that shows every tip
     * when the view was rendered without it, such as in a test.
     */
    public static function of(mixed $global): self
    {
        return $global instanceof self ? $global : new self(static fn(): array => [], HelpTopics::none());
    }

    /**
     * Whether a view draws a tip it writes itself with {@see Callout}, which is false once the
     * user hid the version the view shows.
     */
    public function shows(HelpTip $tip): bool
    {
        return !$this->isDismissed($tip);
    }

    /**
     * The callout, or an empty string when the user dismissed this version of the tip.
     *
     * It takes words, never markup, and escapes every one of them. A body given as a list
     * puts each entry in its own paragraph. Named lines follow the body as an `OptionLines`
     * list, each name in bold and its effect after it.
     *
     * @param string                $topic The help topic its Learn More link opens, such as `subject:scan-kinds`.
     * @param string                $title A noun phrase naming what the tip explains.
     * @param string|list<string>   $body  One paragraph, one entry per paragraph, or '' for none.
     * @param array<string, string> $lines Each named thing and what it does, which reads on from the name.
     */
    public function tipHtml(HelpTip $tip, string $topic, string $title, string|array $body, array $lines = []): string
    {
        if ($this->isDismissed($tip)) {
            return '';
        }

        $paragraphs = '';
        foreach (is_string($body) ? [$body] : $body as $line) {
            if (trim($line) !== '') {
                $paragraphs .= '<p>' . ViewEscape::escape(trim($line)) . '</p>';
            }
        }
        if ($lines !== []) {
            $paragraphs .= '<p>' . OptionLines::html('', $lines) . '</p>';
        }
        $learnMore = LearnMore::html($topic, $this->topics);
        if ($learnMore !== '') {
            $paragraphs .= '<p>' . $learnMore . '</p>';
        }
        return Callout::html(
            '<p><strong>' . ViewEscape::escape($title) . '</strong></p>' . $paragraphs,
            CalloutTone::Info,
            Icon::StatusInfo,
            attributes: ['aria-label' => $title],
            tag: 'aside',
            bodyTag: 'div',
            tip: $tip,
        );
    }

    private function isDismissed(HelpTip $tip): bool
    {
        $this->dismissed ??= ($this->readDismissed)();

        return ($this->dismissed[$tip->value] ?? null) === $tip->version();
    }
}

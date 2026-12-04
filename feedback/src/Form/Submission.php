<?php

declare(strict_types=1);

namespace FeedbackSite\Form;

use FeedbackSite\Http\FormRequest;

/**
 * What a person typed into the form, as text with no control character in it.
 *
 * A refused form shows these values again, so cleaning drops nothing a person can see.
 */
final readonly class Submission
{
    /** The name of the field no person sees. A program fills every field, and no autofill knows this name. */
    public const string TRAP = 'subject_line';

    public const string TOKEN = 'token';

    /**
     * Controls other than a line break and a tab, the marks that reorder text or change how it is drawn,
     * and the marks and tags no reader sees, such as the zero-width space. The joiners that emoji and
     * some scripts need stay.
     */
    public const string UNSEEN = '/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}\x{61C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u';

    public function __construct(
        public Kind $kind = Kind::Problem,
        public string $message = '',
        public string $reply = '',
        public string $app = '',
        public string $trap = '',
    ) {}

    public static function fromRequest(FormRequest $request): self
    {
        return new self(
            Kind::tryFrom($request->field('kind')) ?? Kind::Other,
            self::clean($request->field(Field::Message->value)),
            self::line($request->field(Field::Reply->value)),
            self::line($request->field(Field::App->value)),
            $request->field(self::TRAP),
        );
    }

    /** Why the fields cannot be sent as they are, or null when they can. */
    public function refusal(): ?Refusal
    {
        return match (true) {
            preg_match('/[^\p{Z}\p{C}]/u', $this->message) !== 1                    => Refusal::NoMessage,
            mb_strlen($this->message, 'UTF-8') > Field::Message->limit()            => Refusal::LongMessage,
            $this->reply !== '' && preg_match('/^[^\s@]+@[^\s@]+$/uD', $this->reply) !== 1,
            mb_strlen($this->reply, 'UTF-8') > Field::Reply->limit()                => Refusal::BadReply,
            mb_strlen($this->app, 'UTF-8') > Field::App->limit()                    => Refusal::LongApp,
            default                                                                 => null,
        };
    }

    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", mb_scrub($text, 'UTF-8'));

        return (string) preg_replace(self::UNSEEN, '', $text);
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\n\t]+/', ' ', self::clean($text)));
    }
}

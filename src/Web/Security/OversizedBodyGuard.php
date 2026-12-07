<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Http\Request;
use App\Web\Http\RequestBodyRefusal;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;

/**
 * Refuses a request whose body the app does not read. Its fields read as empty, so past this
 * point the request would act with no fields. The kernel asks {@see oversizedRefusal()} before
 * the session and sign-in, and {@see refusalFor()} once it knows who is asking.
 * docs/SECURITY.md "Request bodies" holds the rule.
 */
final readonly class OversizedBodyGuard
{
    /** The `code` of the refusal. */
    public const string REFUSED_CODE = 'content_too_large';

    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /** The 413 for a body past the limit that holds for every caller, or null. It decodes nothing. */
    public function oversizedRefusal(Request $request): ?Response
    {
        return $request->hasOversizedBody() ? $this->refuse($request, RequestBodyRefusal::TooLarge) : null;
    }

    /**
     * The 413 for a body the app does not read, in the shape the client reads, or null to go on.
     * It decodes the body up to the limit this caller has.
     */
    public function refusalFor(Request $request): ?Response
    {
        $refusal = $request->bodyRefusal();

        return $refusal === null ? null : $this->refuse($request, $refusal);
    }

    /** The problem the public API and the hooks answer for a refused body. */
    public static function problemFor(RequestBodyRefusal $refusal): Problem
    {
        return new Problem(ErrorCode::ContentTooLarge, match ($refusal) {
            RequestBodyRefusal::TooHeavy => 'The request body needs more memory to read than Tabularr has left.',
            RequestBodyRefusal::TooManyMembers => sprintf('An object in the request body has more than %s members, the most Tabularr reads in one object.', self::memberLimit()),
            RequestBodyRefusal::TooManyFields => 'The form holds as many values as the web server reads in one form, so some may have been left out. Send the values as JSON.',
            RequestBodyRefusal::TooLarge => sprintf('The request body is larger than %s, the most Tabularr reads.', self::limitOf($refusal)),
            RequestBodyRefusal::TooLargeSignedOut => sprintf('The request body is larger than %s, the most Tabularr reads before you sign in.', self::limitOf($refusal)),
        });
    }

    private function refuse(Request $request, RequestBodyRefusal $refusal): Response
    {
        // A notice, because an anonymous caller could otherwise fill the Events page.
        $this->logger->notice(sprintf(
            'Refused %s %s: %s.',
            $request->getMethod(),
            LogText::path($request->getPath()),
            match ($refusal) {
                RequestBodyRefusal::TooLarge => 'the request body is larger than ' . self::limitOf($refusal),
                RequestBodyRefusal::TooLargeSignedOut => 'the request body is larger than ' . self::limitOf($refusal) . ' and nobody is signed in',
                RequestBodyRefusal::TooHeavy => 'the request body needs more memory to read than Tabularr has left',
                RequestBodyRefusal::TooManyMembers => 'an object in the request body has more than ' . self::memberLimit() . ' members',
                RequestBodyRefusal::TooManyFields => 'the form holds as many values as max_input_vars allows, so PHP may have left some out',
            },
        ), LogCategory::forClass(self::class));

        $message = match ($refusal) {
            RequestBodyRefusal::TooLarge => sprintf('What you sent is larger than %s, the most Tabularr reads at once, so none of it was read. Send a smaller text or file.', self::limitOf($refusal)),
            RequestBodyRefusal::TooLargeSignedOut => sprintf('What you sent is larger than %s, the most Tabularr reads before you sign in, so sign in and send it again.', self::limitOf($refusal)),
            RequestBodyRefusal::TooHeavy => 'What you sent needs more memory to read than Tabularr has left, so none of it was read. Send a smaller text or file, or try again in a moment.',
            RequestBodyRefusal::TooManyMembers => sprintf('The request names more than %s values in one object, the most Tabularr reads in one object.', self::memberLimit()),
            RequestBodyRefusal::TooManyFields => 'What you sent holds as many values as the web server reads in one form, so the rest may have been left out and none of it was read. Choose fewer items and try again.',
        };
        if (CsrfGuard::isNavigation($request)) {
            return Response::html('<h1>413 Content Too Large</h1><p>' . ViewEscape::escape($message) . '</p>', 413)
                ->withHeader('Cache-Control', 'no-store');
        }

        return Response::json(['ok' => false, 'error' => $message, 'code' => self::REFUSED_CODE], 413)
            ->withHeader('Cache-Control', 'no-store');
    }

    /** The most members one object of a body may have, as a count. */
    private static function memberLimit(): string
    {
        return CountFormatter::format(SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS);
    }

    /** The limit a refused body is past, as a size. PHP's own `post_max_size` counts when it is lower. */
    private static function limitOf(RequestBodyRefusal $refusal): string
    {
        $php = Request::phpPostLimit(ini_get('post_max_size'));
        $limit = $refusal === RequestBodyRefusal::TooLargeSignedOut ? SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES : SettingsRegistry::REQUEST_BODY_MAX_BYTES;

        return (new ByteFormatter())->formatRounded($php > 0 ? min($php, $limit) : $limit);
    }
}

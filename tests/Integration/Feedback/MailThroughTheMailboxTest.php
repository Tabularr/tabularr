<?php

declare(strict_types=1);

namespace Tests\Integration\Feedback;

use FeedbackSite\Mail\Mail as FeedbackMail;
use FeedbackSite\Mail\SmtpMailSender as FeedbackSender;
use PHPUnit\Framework\TestCase;
use PresetSite\Mail\Mail as PresetMail;
use PresetSite\Mail\SmtpMailSender as PresetSender;
use Site\Mail\Mailbox;
use Tests\Support\Mail\SmtpStandIn;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds both websites to sending their mail through an SMTP server as the mailbox noreply@tabularr.com, signed
 * in, with that address as the envelope sender and in From, because Hostinger signs only such mail with
 * tabularr.com's DKIM key. PHP's mail() let the host put its own address in the envelope, so DMARC failed.
 *
 * The server is a stand-in that speaks TLS from the first byte and takes mail only after a sign-in, so the
 * tests also show that the password never leaves on a connection whose certificate is not trusted.
 */
final class MailThroughTheMailboxTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PASSWORD = 'made-up-mailbox-password-of-the-test';

    private SmtpStandIn $standIn;

    protected function setUp(): void
    {
        $this->standIn = new SmtpStandIn($this->createTemporaryDirectory('smtp-stand-in'), Mailbox::ADDRESS, self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->standIn->stop();
    }

    public function testTheFeedbackNoticeGoesSignedInAsNoreplyInTheEnvelopeAndInFrom(): void
    {
        self::assertNull((new FeedbackSender($this->mailbox(self::PASSWORD)))->send(FeedbackMail::notice(1, 1, 'https://feedback.tabularr.com/inbox')));

        [$session] = $this->standIn->sessions(1);
        self::assertSame(Mailbox::ADDRESS, $session['signed_in']);
        self::assertSame('<noreply@tabularr.com>', $session['mail_from']);
        self::assertSame(['<contact@tabularr.com>'], $session['rcpt_to']);
        self::assertSame('Tabularr feedback <noreply@tabularr.com>', self::header($session['data'], 'From'));
        self::assertSame('contact@tabularr.com', self::header($session['data'], 'To'));
        self::assertSame('Tabularr feedback: 1 new message', self::header($session['data'], 'Subject'));
        self::assertMatchesRegularExpression('/^<[0-9a-f]{32}@tabularr\.com>$/D', self::header($session['data'], 'Message-ID'));
        self::assertNotFalse(strtotime(self::header($session['data'], 'Date')));
        self::assertStringStartsWith('1 new message arrived since the last notice. Read it in the Inbox:', self::text($session['data']));
        self::assertSame(['EHLO', 'AUTH', 'MAIL', 'RCPT', 'DATA', 'QUIT'], $session['said']);
    }

    public function testThePresetMailGoesSignedInAsNoreplyInTheEnvelopeAndInFrom(): void
    {
        self::assertNull((new PresetSender($this->mailbox(self::PASSWORD)))->send(PresetMail::waiting(1, 0, 0, 1, '2026-12-04 10:00:00', 'https://presets.tabularr.com')));

        [$session] = $this->standIn->sessions(1);
        self::assertSame(Mailbox::ADDRESS, $session['signed_in']);
        self::assertSame('<noreply@tabularr.com>', $session['mail_from']);
        self::assertSame(['<presets@tabularr.com>'], $session['rcpt_to']);
        self::assertSame('Tabularr presets <noreply@tabularr.com>', self::header($session['data'], 'From'));
        self::assertStringStartsWith('1 preset waits for approval on presets.tabularr.com.', self::text($session['data']));
    }

    public function testAWrongPasswordSendsNothingAndSaysSo(): void
    {
        $problem = (new FeedbackSender($this->mailbox('a-wrong-password')))->send(FeedbackMail::notice(2, 2, 'https://feedback.tabularr.com/inbox'));

        self::assertSame('The mail server refused the sign-in of noreply@tabularr.com: 535 5.7.8 Authentication failed. Check mail.password in private/config.json.', $problem);
        [$session] = $this->standIn->sessions(1);
        self::assertTrue($session['refused_sign_in']);
        self::assertSame('', $session['mail_from']);
        self::assertStringNotContainsString('a-wrong-password', (string) $problem);
    }

    public function testAServerWhoseCertificateIsNotTrustedNeverSeesThePassword(): void
    {
        $problem = (new Mailbox(self::PASSWORD, '127.0.0.1', $this->standIn->port, $this->standIn->stranger))->signIn();

        self::assertIsString($problem);
        self::assertStringStartsWith('The mail server at 127.0.0.1 could not be reached over TLS', $problem);
        [$session] = $this->standIn->sessions(1);
        self::assertFalse($session['tls']);
        self::assertSame([], $session['said']);
    }

    public function testTheSignInAloneSendsNoMail(): void
    {
        self::assertNull($this->mailbox(self::PASSWORD)->signIn());

        [$session] = $this->standIn->sessions(1);
        self::assertSame(['EHLO', 'AUTH', 'QUIT'], $session['said']);
    }

    public function testAnEmptyPasswordReachesNoServerAndNamesTheKeyToFill(): void
    {
        self::assertSame(
            'mail.password in private/config.json is empty. Fill it with the password of the mailbox noreply@tabularr.com, which hPanel sets under Emails.',
            $this->mailbox('')->signIn(),
        );
        self::assertSame([], $this->standIn->sessions(0));
    }

    private function mailbox(string $password): Mailbox
    {
        return new Mailbox($password, '127.0.0.1', $this->standIn->port, $this->standIn->authority);
    }

    private static function header(string $data, string $name): string
    {
        if (preg_match('/^' . preg_quote($name, '/') . ': (.*)\r$/m', $data, $match) !== 1) {
            self::fail("The mail has no {$name} header.");
        }

        return $match[1];
    }

    private static function text(string $data): string
    {
        return str_replace("\r\n", "\n", (string) base64_decode(explode("\r\n\r\n", $data, 2)[1] ?? '', false));
    }
}

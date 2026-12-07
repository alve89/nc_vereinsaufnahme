<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\MailService;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;

final class MailServiceInvitationTest extends TestCase {

    private function send(
        ?string $passwordUrl,
        ?string $selfServiceUrl,
        array $failed = []
    ): object {

        $sent = (object)['to' => null, 'subject' => null, 'body' => null];

        $message = $this->createStub(IMessage::class);

        $message->method('setTo')->willReturnCallback(
            static function (array $to) use ($sent, $message) {
                $sent->to = $to;

                return $message;
            }
        );
        $message->method('setSubject')->willReturnCallback(
            static function (string $s) use ($sent, $message) {
                $sent->subject = $s;

                return $message;
            }
        );
        $message->method('setPlainBody')->willReturnCallback(
            static function (string $b) use ($sent, $message) {
                $sent->body = $b;

                return $message;
            }
        );

        $mailer = $this->createStub(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->method('send')->willReturn($failed);

        $a = new Application();
        $a->setFirstName('Peter');
        $a->setLastName('Meier');
        $a->setEmail('peter@example.org');
        $a->setMemberNumber('2026-0001');

        (new MailService($mailer))->sendInvitationMail(
            $a,
            'peter.meier',
            $passwordUrl,
            'https://cloud/login',
            $selfServiceUrl
        );

        return $sent;
    }

    public function testNewAccountInvitation(): void {

        $sent = $this->send('https://cloud/passwort?token=abc', 'https://cloud/vb');

        self::assertSame(['peter@example.org' => 'Peter Meier'], $sent->to);
        self::assertSame('Willkommen im Verein – dein Zugang', $sent->subject);

        foreach ([
            'Hallo Peter,',
            'Mitgliedsnummer: 2026-0001',
            'Benutzername: peter.meier',
            'https://cloud/passwort?token=abc',
            '7 Tage gültig',
            '„Mein Beitrag“',
            'https://cloud/vb',
        ] as $expected) {
            self::assertStringContainsString($expected, $sent->body);
        }

        self::assertStringNotContainsString('https://cloud/login', $sent->body);
    }

    public function testExistingAccountWelcome(): void {

        $sent = $this->send(null, null);

        self::assertStringContainsString('bestehenden', $sent->body);
        self::assertStringContainsString('https://cloud/login', $sent->body);
        self::assertStringNotContainsString('Passwort fest', $sent->body);
        self::assertStringContainsString(
            'meldet sich der Vorstand',
            $sent->body
        );
    }

    public function testFailedRecipientThrows(): void {

        $this->expectException(RuntimeException::class);

        $this->send(null, null, ['peter@example.org']);
    }
}

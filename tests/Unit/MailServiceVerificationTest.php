<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\MailService;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;

final class MailServiceVerificationTest extends TestCase {

    private function send(array $failedRecipients = []): object {

        $sent = (object)['to' => null, 'subject' => null, 'body' => null, 'count' => 0];

        $message = $this->createStub(IMessage::class);
        $message->method('setTo')->willReturnCallback(
            static function (array $to) use ($sent, $message) {
                $sent->to = $to;

                return $message;
            }
        );
        $message->method('setSubject')->willReturnCallback(
            static function (string $subject) use ($sent, $message) {
                $sent->subject = $subject;

                return $message;
            }
        );
        $message->method('setPlainBody')->willReturnCallback(
            static function (string $body) use ($sent, $message) {
                $sent->body = $body;

                return $message;
            }
        );

        $mailer = $this->createStub(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->method('send')->willReturnCallback(
            static function () use ($sent, $failedRecipients): array {
                $sent->count++;

                return $failedRecipients;
            }
        );

        $a = new Application();
        $a->setId(7);
        $a->setFirstName('Peter');
        $a->setLastName('Meier');
        $a->setEmail('peter.meier@example.org');

        try {
            (new MailService($mailer))->sendVerificationMail($a, 'https://cloud.example/bestaetigen/abc');
        } catch (RuntimeException $e) {
            $sent->error = $e->getMessage();
        }

        return $sent;
    }

    public function testVerificationMail(): void {

        $sent = $this->send();

        self::assertSame(['peter.meier@example.org' => 'Peter Meier'], $sent->to);
        self::assertSame('Bitte bestätige deinen Mitgliedsantrag', $sent->subject);
        self::assertStringStartsWith("Hallo Peter,\n", $sent->body);
        self::assertStringContainsString("\nhttps://cloud.example/bestaetigen/abc\n", $sent->body);
        self::assertStringContainsString('48 Stunden', $sent->body);
        self::assertSame(1, $sent->count);
        self::assertObjectNotHasProperty('error', $sent);
    }

    public function testRejectedRecipientIsAnError(): void {

        $sent = $this->send(['peter.meier@example.org']);

        self::assertSame('Die Bestätigungsmail konnte nicht versendet werden.', $sent->error);
        self::assertSame(1, $sent->count);
    }
}

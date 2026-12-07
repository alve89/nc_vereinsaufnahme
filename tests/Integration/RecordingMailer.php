<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCP\Mail\IAttachment;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;

/**
 * Records mails instead of sending them; everything else is delegated.
 */
final class RecordingMailer implements IMailer {

    /** @var list<array{to: list<string>, subject: string, body: string}> */
    public static array $sent = [];

    /** @var list<string> recipients whose delivery fails */
    public static array $failFor = [];

    public function __construct(private IMailer $inner) {
    }

    public static function reset(): void {
        self::$sent = [];
        self::$failFor = [];
    }

    /**
     * @return list<array{to: list<string>, subject: string, body: string}>
     */
    public static function to(string $address): array {
        return array_values(array_filter(
            self::$sent,
            static fn (array $mail) => in_array($address, $mail['to'], true)
        ));
    }

    public function createMessage(): IMessage {
        return $this->inner->createMessage();
    }

    public function createAttachment($data = null, $filename = null, $contentType = null): IAttachment {
        return $this->inner->createAttachment($data, $filename, $contentType);
    }

    public function createAttachmentFromPath(string $path, $contentType = null): IAttachment {
        return $this->inner->createAttachmentFromPath($path, $contentType);
    }

    public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate {
        return $this->inner->createEMailTemplate($emailId, $data);
    }

    public function send(IMessage $message): array {

        $body = '';

        if (method_exists($message, 'getSymfonyEmail')) {
            $email = $message->getSymfonyEmail();
            $body = (string)$email->getTextBody() . "\n" . (string)$email->getHtmlBody();
        }

        $to = array_map('strval', array_keys($message->getTo()));
        $failed = array_values(array_intersect($to, self::$failFor));

        if ($failed !== []) {
            return $failed;
        }

        self::$sent[] = [
            'to' => $to,
            'subject' => $message->getSubject(),
            'body' => $body,
        ];

        return [];
    }

    public function validateMailAddress(string $email): bool {
        return $this->inner->validateMailAddress($email);
    }
}

<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCA\Vereinsaufnahme\Service\InvitationService;
use OCA\Vereinsaufnahme\Service\PasswordSetupService;
use OCA\Vereinsaufnahme\Service\SubmissionService;
use OCP\IUserManager;

/**
 * Mails that cannot be delivered.
 */
final class MailFailureTest extends IntegrationTestCase {

    public function testUndeliveredVerificationMailAllowsANewApplication(): void {

        $email = self::newEmail();
        RecordingMailer::$failFor = [$email];

        try {
            self::get(SubmissionService::class)->submit(self::applicationData($email));
            self::fail('Expected the submission to report the mail problem');
        } catch (\RuntimeException $e) {
            self::assertSame('Die Bestätigungsmail konnte nicht versendet werden.', $e->getMessage());
        }

        // The undelivered link is invalid at once.
        $tokens = self::rows(
            'SELECT t.expires_at FROM *PREFIX*va_tokens t
             JOIN *PREFIX*va_applications a ON a.id = t.application_id
             WHERE a.email = ?',
            [$email]
        );
        self::assertCount(1, $tokens);
        self::assertLessThanOrEqual(time(), (int)$tokens[0]['expires_at']);

        // A new attempt works and can be confirmed.
        RecordingMailer::$failFor = [];
        self::get(SubmissionService::class)->submit(self::applicationData($email));

        $applications = self::rows('SELECT id FROM *PREFIX*va_applications WHERE email = ? ORDER BY id', [$email]);
        self::assertCount(2, $applications);

        preg_match('~/apps/vereinsaufnahme/verify\?token=([^\s"&<]+)~', RecordingMailer::to($email)[0]['body'], $m);
        $this->confirm(urldecode($m[1]));

        self::assertSame(Application::STATUS_PENDING_VOTE, self::application((int)$applications[1]['id'])->getStatus());
        self::assertSame(Application::STATUS_PENDING_VERIFICATION, self::application((int)$applications[0]['id'])->getStatus());
    }

    public function testUndeliveredInvitationStopsAndCanBeResent(): void {

        $email = self::newEmail();
        $submitted = $this->submit(Application::MEMBERSHIP_ACTIVE, $email);
        $id = $submitted['id'];
        $this->confirm($submitted['token']);

        // Everything works except the welcome mail.
        RecordingMailer::$failFor = [$email];
        $this->vote($id, 'vorstand.a', 'approve');
        $this->vote($id, 'vorstand.b', 'approve');

        $a = self::application($id);

        self::assertSame(InvitationService::STEP_PENDING, $a->getIntegrationStep());
        self::assertNotNull($a->getProcessingError());
        self::assertNotNull(self::get(IUserManager::class)->get((string)$a->getNcUserId()));

        // Never sent twice automatically.
        RecordingMailer::$failFor = [];
        self::get(AdmissionStarter::class)->start($id);
        self::assertSame(InvitationService::STEP_PENDING, self::application($id)->getIntegrationStep());
        self::assertSame([], array_values(array_filter(
            RecordingMailer::to($email),
            static fn (array $mail) => str_contains($mail['body'], '/passwort?token=')
        )));

        // As if the process had died between noting the intent and
        // sending, without a recorded stop: still no automatic second mail.
        self::db()->executeStatement(
            'UPDATE *PREFIX*va_applications SET processing_error = NULL WHERE id = ?',
            [$id]
        );
        self::get(AdmissionStarter::class)->start($id);
        self::assertSame(InvitationService::UNCLEAR_DELIVERY, self::application($id)->getProcessingError());
        self::assertSame(InvitationService::STEP_PENDING, self::application($id)->getIntegrationStep());
        self::assertSame([], array_values(array_filter(
            RecordingMailer::to($email),
            static fn (array $mail) => str_contains($mail['body'], '/passwort?token=')
        )));

        // An administrator resends; the admission then finishes.
        self::get(InvitationService::class)->resend($id, self::ADMIN);

        self::assertSame(InvitationService::STEP_SENT, self::application($id)->getIntegrationStep());
        self::assertNull(self::application($id)->getProcessingError());

        self::assertTrue(self::get(AdmissionStarter::class)->start($id));
        self::assertSame(Application::STATUS_COMPLETED, self::application($id)->getStatus());

        $invitations = array_values(array_filter(
            RecordingMailer::to($email),
            static fn (array $mail) => str_contains($mail['body'], '/passwort?token=')
        ));
        self::assertCount(1, $invitations);

        preg_match('~/apps/vereinsaufnahme/passwort\?token=([^\s"&<]+)~', $invitations[0]['body'], $m);
        $password = 'Integration-' . bin2hex(random_bytes(6));
        self::get(PasswordSetupService::class)->setPassword(urldecode($m[1]), $password);

        self::assertNotFalse(self::get(IUserManager::class)->checkPassword((string)$a->getNcUserId(), $password));
    }

    public function testResentInvitationInvalidatesTheOlderLink(): void {

        $submitted = $this->approvedApplication(true);
        $id = $submitted['id'];
        $uid = (string)self::application($id)->getNcUserId();

        self::get(InvitationService::class)->resend($id, self::ADMIN);

        $links = [];
        foreach (RecordingMailer::to($submitted['email']) as $mail) {
            if (preg_match('~/apps/vereinsaufnahme/passwort\?token=([^\s"&<]+)~', $mail['body'], $m)) {
                $links[] = urldecode($m[1]);
            }
        }
        self::assertCount(2, $links);

        try {
            self::get(PasswordSetupService::class)->setPassword($links[0], 'Integration-' . bin2hex(random_bytes(6)));
            self::fail('Expected the older link to be invalid');
        } catch (\RuntimeException|\DomainException $e) {
            self::assertNotSame('', $e->getMessage());
        }

        $password = 'Integration-' . bin2hex(random_bytes(6));
        self::get(PasswordSetupService::class)->setPassword($links[1], $password);
        self::assertNotFalse(self::get(IUserManager::class)->checkPassword($uid, $password));
        self::assertSame(Application::STATUS_COMPLETED, self::application($id)->getStatus());
    }
}

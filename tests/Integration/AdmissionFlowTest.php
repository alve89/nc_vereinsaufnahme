<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionCompletionService;
use OCA\Vereinsaufnahme\Service\PasswordSetupService;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * The whole way from the public form to a member with account.
 */
final class AdmissionFlowTest extends IntegrationTestCase {

    public function testFullAdmission(): void {

        $submitted = $this->submit();
        $id = $submitted['id'];

        self::assertSame(Application::STATUS_PENDING_VERIFICATION, self::application($id)->getStatus());
        self::assertSame(1, self::application($id)->getTestApplication());

        // Confirmation opens the vote and informs the whole board.
        $this->confirm($submitted['token']);

        self::assertSame(Application::STATUS_PENDING_VOTE, self::application($id)->getStatus());
        self::assertSame(self::BOARD, self::notifications($id, 'application_pending'));

        // A used link cannot open the vote again.
        try {
            $this->confirmDirectly($submitted['token']);
            self::fail('Expected the used link to be refused');
        } catch (\RuntimeException $e) {
            self::assertNotSame('', $e->getMessage());
        }

        $this->vote($id, 'vorstand.a', 'approve');

        self::assertSame(Application::STATUS_PENDING_VOTE, self::application($id)->getStatus());

        // The second approval is the majority: it decides and runs the
        // admission in the same request.
        $this->vote($id, 'vorstand.b', 'approve');

        $a = self::application($id);

        self::assertNull($a->getProcessingError());
        self::assertSame(Application::STATUS_COMPLETED, $a->getStatus());
        self::assertSame(AdmissionCompletionService::STEP_COMPLETED, $a->getIntegrationStep());
        self::assertSame('create_new', $a->getAccountAction());

        // Exactly one member with this number, linked to the account.
        $members = self::members((string)$a->getMemberNumber());
        self::assertCount(1, $members);
        self::assertSame($a->getMemberId(), (int)$members[0]['id']);
        self::assertSame($a->getNcUserId(), $members[0]['nc_user_id']);

        // The link counts as confirmed in vereinsbuchhaltung right away,
        // without a confirmation mail: the admission created the account.
        $link = self::rows(
            'SELECT nc_link_confirmed_at, nc_link_token_hash FROM *PREFIX*vbh_members WHERE id = ?',
            [$a->getMemberId()]
        )[0];
        self::assertNotNull($link['nc_link_confirmed_at']);
        self::assertNull($link['nc_link_token_hash']);
        self::assertSame([], array_values(array_filter(
            RecordingMailer::to($submitted['email']),
            static fn (array $mail) => str_contains($mail['body'], '/link-account/') || str_contains((string)$mail['subject'], 'Nextcloud-Konto bestätigen') || str_contains((string)$mail['subject'], 'bestätigen Sie Ihr Nextcloud-Konto')
        )));
        self::assertCount(1, self::rows(
            'SELECT id FROM *PREFIX*vbh_audit_log WHERE object_type = ? AND object_id = ? AND action = ?',
            ['member', $a->getMemberId(), 'Kontoverknüpfung ohne Bestätigung: Konto neu angelegt']
        ));

        $assignments = self::rows(
            'SELECT group_id, valid_from FROM *PREFIX*vbh_assignments WHERE member_id = ?',
            [$a->getMemberId()]
        );
        self::assertCount(1, $assignments);
        self::assertSame(
            (int)self::get(\OCP\IConfig::class)->getAppValue('vereinsaufnahme', 'contribution_group_active'),
            (int)$assignments[0]['group_id']
        );
        self::assertSame(
            (new \DateTimeImmutable('first day of next month', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d'),
            $assignments[0]['valid_from']
        );

        $uid = (string)$a->getNcUserId();
        $user = self::get(IUserManager::class)->get($uid);
        self::assertNotNull($user);
        self::assertSame($submitted['email'], $user->getEMailAddress());
        self::assertTrue(self::get(IGroupManager::class)->isInGroup($uid, self::MEMBER_GROUP));
        self::assertFalse(self::get(IGroupManager::class)->isInGroup($uid, 'Vorstand'));

        // Invitation with a working link to set the password.
        $invitation = array_values(array_filter(
            RecordingMailer::to($submitted['email']),
            static fn (array $mail) => str_contains($mail['body'], '/apps/vereinsaufnahme/passwort?token=')
        ));
        self::assertCount(1, $invitation);
        preg_match('~/apps/vereinsaufnahme/passwort\?token=([^\s"&<]+)~', $invitation[0]['body'], $m);

        $password = 'Integration-' . bin2hex(random_bytes(6));
        self::get(PasswordSetupService::class)->setPassword(urldecode($m[1]), $password);

        self::assertNotFalse(self::get(IUserManager::class)->checkPassword($uid, $password));

        // The completion is reported to the board.
        self::assertSame(self::BOARD, self::notifications($id, 'application_completed'));
        self::assertSame([], self::notifications($id, 'application_pending'));

        // The cleanup button removes everything again.
        $result = $this->cleanup();

        self::assertSame(['applications' => 1, 'members' => 1, 'accounts' => 1, 'skipped' => []], $result);
        self::assertSame([], self::members((string)$a->getMemberNumber()));
        self::assertSame([], self::rows('SELECT id FROM *PREFIX*vbh_assignments WHERE member_id = ?', [$a->getMemberId()]));
        self::assertNull(self::get(IUserManager::class)->get($uid));
        self::assertSame([], self::rows('SELECT id FROM *PREFIX*va_applications WHERE id = ?', [$id]));
        self::assertSame([], self::notifications($id, 'application_completed'));
    }

    public function testRejection(): void {

        $submitted = $this->submit(Application::MEMBERSHIP_PASSIVE);
        $id = $submitted['id'];
        $this->confirm($submitted['token']);

        $this->vote($id, 'vorstand.a', 'reject');
        $this->vote($id, 'vorstand.b', 'reject');

        $a = self::application($id);

        self::assertSame(Application::STATUS_REJECTED, $a->getStatus());
        self::assertNull($a->getIntegrationStep());
        self::assertNull($a->getMemberId());
        self::assertNull($a->getNcUserId());
        self::assertSame(self::BOARD, self::notifications($id, 'application_rejected'));

        // The vote is closed.
        try {
            $this->vote($id, 'vorstand.c', 'approve');
            self::fail('Expected the closed vote to be refused');
        } catch (\DomainException $e) {
            self::assertSame('Die Abstimmung ist nicht geöffnet.', $e->getMessage());
        }
    }

    /**
     * Unanimity (3 of 3): one no rejects at once. The number is frozen
     * when the vote opens; changing the setting later does not touch it.
     */
    public function testRequiredVotesAreFrozenPerApplication(): void {

        self::get(\OCP\IConfig::class)->setAppValue('vereinsaufnahme', 'required_votes', '3');

        $unanimous = $this->submit();
        $this->confirm($unanimous['token']);

        // Back to two for the next application.
        self::get(\OCP\IConfig::class)->setAppValue('vereinsaufnahme', 'required_votes', '2');

        $majority = $this->submit();
        $this->confirm($majority['token']);

        self::assertSame(3, self::application($unanimous['id'])->getRequiredVotes());
        self::assertSame(2, self::application($majority['id'])->getRequiredVotes());

        // 3 of 3: two yes do not decide yet, a no rejects.
        $this->vote($unanimous['id'], 'vorstand.a', 'approve');
        $this->vote($unanimous['id'], 'vorstand.b', 'approve');
        self::assertSame(Application::STATUS_PENDING_VOTE, self::application($unanimous['id'])->getStatus());
        $this->vote($unanimous['id'], 'vorstand.c', 'reject');
        self::assertSame(Application::STATUS_REJECTED, self::application($unanimous['id'])->getStatus());

        // 2 of 3, although the setting was 3 meanwhile and is 2 again.
        $this->vote($majority['id'], 'vorstand.a', 'reject');
        $this->vote($majority['id'], 'vorstand.b', 'reject');
        self::assertSame(Application::STATUS_REJECTED, self::application($majority['id'])->getStatus());
    }

    public function testOnlyBoardMembersMayVote(): void {

        $submitted = $this->submit();
        $this->confirm($submitted['token']);

        try {
            $this->vote($submitted['id'], self::ADMIN, 'approve');
            self::fail('Expected the vote to be refused');
        } catch (\DomainException $e) {
            self::assertSame('Du bist nicht stimmberechtigt.', $e->getMessage());
        }

        self::assertSame([], self::rows('SELECT id FROM *PREFIX*va_votes WHERE application_id = ?', [$submitted['id']]));
    }
}

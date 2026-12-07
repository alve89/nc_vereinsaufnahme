<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AccountProvisioningService;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * The account step: existing accounts, ambiguous ones, a taken user
 * name and a crash right after the account was created.
 */
final class AccountTest extends IntegrationTestCase {

    public function testExistingAccountIsLinked(): void {

        $email = self::newEmail();
        $uid = 'it.existing.' . bin2hex(random_bytes(3));
        $this->createAccount($uid, $email);

        $submitted = $this->approvedApplication(true, $email);
        $a = self::application($submitted['id']);

        self::assertNull($a->getProcessingError(), (string)$a->getProcessingError());
        self::assertSame(Application::STATUS_COMPLETED, $a->getStatus());
        self::assertSame('link_existing', $a->getAccountAction());
        self::assertSame($uid, $a->getNcUserId());
        self::assertCount(1, self::get(IUserManager::class)->getByEmail($email));
        self::assertSame($uid, self::members((string)$a->getMemberNumber())[0]['nc_user_id']);
        // An existing account keeps the confirmation by its owner.
        self::assertNull(self::rows(
            'SELECT nc_link_confirmed_at FROM *PREFIX*vbh_members WHERE id = ?',
            [$a->getMemberId()]
        )[0]['nc_link_confirmed_at']);
        self::assertTrue(self::get(IGroupManager::class)->isInGroup($uid, self::MEMBER_GROUP));

        // Welcome without a password link: the account keeps its password.
        $welcome = array_values(array_filter(
            RecordingMailer::to($email),
            static fn (array $mail) => !str_contains($mail['body'], '/verify?token=')
        ));
        self::assertCount(1, $welcome);
        self::assertStringNotContainsString('/apps/vereinsaufnahme/passwort', $welcome[0]['body']);

        // The cleanup keeps an account that existed before.
        $result = $this->cleanup();

        self::assertSame(['applications' => 1, 'members' => 1, 'accounts' => 0, 'skipped' => []], $result);
        self::assertNotNull(self::get(IUserManager::class)->get($uid));
    }

    public function testAmbiguousAccountsStopBeforeAnything(): void {

        $email = self::newEmail();
        $this->createAccount('it.twin.a.' . bin2hex(random_bytes(3)), $email);
        $this->createAccount('it.twin.b.' . bin2hex(random_bytes(3)), $email);

        $submitted = $this->approvedApplication(true, $email);
        $a = self::application($submitted['id']);

        self::assertStringContainsString('nicht eindeutig', (string)$a->getProcessingError());
        self::assertNull($a->getMemberId());
        self::assertNull($a->getMemberNumber());
        self::assertNull($a->getNcUserId());
        self::assertSame(['admin', self::ADMIN], self::notifications($submitted['id'], 'application_stopped_admin'));
    }

    public function testUserNameTakenMeanwhileStops(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        $this->runUpToAssignment($id);

        $planned = (string)self::application($id)->getPlannedNcUserId();
        self::assertNotSame('', $planned);

        // Someone else registers the planned name in the meantime.
        $foreignEmail = 'someone-else-' . bin2hex(random_bytes(3)) . '@example.org';
        $this->createAccount($planned, $foreignEmail);

        self::get(AdmissionStarter::class)->start($id);
        $a = self::application($id);

        self::assertStringContainsString('inzwischen vergeben', (string)$a->getProcessingError());
        self::assertSame('assignment_created', $a->getIntegrationStep());
        self::assertNull($a->getNcUserId());
        // The foreign account stays untouched.
        self::assertSame($foreignEmail, self::get(IUserManager::class)->get($planned)?->getEMailAddress());
        self::assertFalse(self::get(IGroupManager::class)->isInGroup($planned, self::MEMBER_GROUP));
        self::assertCount(0, self::get(IUserManager::class)->getByEmail($submitted['email']));
    }

    /**
     * As if the process died after creating the account but before
     * recording it: the next run adopts its own marked account.
     */
    public function testCrashAfterAccountCreationIsResumed(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        $this->runUpToAssignment($id);
        $uid = self::get(AccountProvisioningService::class)->provision($id);
        $this->forget($uid);

        self::assertSame(AccountProvisioningService::STEP_READY, self::application($id)->getIntegrationStep());

        self::db()->executeStatement(
            'UPDATE *PREFIX*va_applications SET integration_step = ?, nc_user_id = NULL WHERE id = ?',
            [AccountProvisioningService::STEP_PENDING, $id]
        );

        self::assertTrue(self::get(AdmissionStarter::class)->start($id));
        $a = self::application($id);

        self::assertNull($a->getProcessingError(), (string)$a->getProcessingError());
        self::assertSame(Application::STATUS_COMPLETED, $a->getStatus());
        self::assertSame($uid, $a->getNcUserId());
        self::assertCount(1, self::get(IUserManager::class)->getByEmail($submitted['email']));
    }

    /**
     * Same crash, but the account has been used meanwhile: it is not
     * silently adopted.
     */
    public function testUsedAccountIsNotAdopted(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        $this->runUpToAssignment($id);
        $uid = self::get(AccountProvisioningService::class)->provision($id);
        $this->forget($uid);

        self::db()->executeStatement(
            'UPDATE *PREFIX*va_applications SET integration_step = ?, nc_user_id = NULL WHERE id = ?',
            [AccountProvisioningService::STEP_PENDING, $id]
        );
        self::get(IUserManager::class)->get($uid)->updateLastLoginTimestamp();

        self::get(AdmissionStarter::class)->start($id);
        $a = self::application($id);

        // Refused by the adoption check itself, not only by the later one.
        self::assertStringContainsString('stammt nicht nachweislich aus diesem Antrag', (string)$a->getProcessingError());
        self::assertSame(AccountProvisioningService::STEP_PENDING, $a->getIntegrationStep());
        self::assertNull($a->getNcUserId());
    }
}

<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionLockService;
use OCA\Vereinsaufnahme\Service\AdmissionRunner;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCA\Vereinsaufnahme\Service\AdmissionWatchdog;
use OCA\Vereinsaufnahme\Service\MemberLinkService;
use OCA\Vereinsaufnahme\Service\MemberNumberReservationService;
use OCP\IConfig;
use OCP\IUserManager;

/**
 * An admission that stops halfway keeps what it has done, is reported
 * and continues from there after the release, without duplicates.
 */
final class StopAndResumeTest extends IntegrationTestCase {

    public function testStopHalfwayAndResume(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        $this->runUpToAssignment($id);

        // The target group is no longer allowed: the group step fails.
        self::get(IConfig::class)->setAppValue(
            'vereinsaufnahme',
            'nextcloud_allowed_groups',
            json_encode(['Andere'])
        );

        self::assertNull(self::get(AdmissionRunner::class)->run($id));

        $a = self::application($id);

        self::assertNotNull($a->getProcessingError());
        self::assertSame(MemberLinkService::STEP_LINKED, $a->getIntegrationStep());
        self::assertCount(1, self::members((string)$a->getMemberNumber()));
        self::assertNotNull(self::get(IUserManager::class)->get((string)$a->getNcUserId()));

        // Administrators with the reason, the board with a short notice.
        self::assertSame(['admin', self::ADMIN], self::notifications($id, 'application_stopped_admin'));
        self::assertSame(self::BOARD, self::notifications($id, 'application_stopped'));

        // A stopped admission does not continue by itself.
        self::assertNull(self::get(AdmissionRunner::class)->run($id));
        self::assertSame(MemberLinkService::STEP_LINKED, self::application($id)->getIntegrationStep());

        // Fixed and released: it continues where it stopped.
        self::configure();
        self::get(AdmissionFailureService::class)->clear($id, self::ADMIN);

        self::assertSame([], self::notifications($id, 'application_stopped_admin'));
        self::assertTrue(self::get(AdmissionStarter::class)->start($id));

        $done = self::application($id);

        self::assertNull($done->getProcessingError(), (string)$done->getProcessingError());
        self::assertSame(Application::STATUS_COMPLETED, $done->getStatus());
        self::assertSame($a->getMemberId(), $done->getMemberId());
        self::assertSame($a->getNcUserId(), $done->getNcUserId());
        self::assertCount(1, self::members((string)$done->getMemberNumber()));
        self::assertCount(1, self::get(IUserManager::class)->getByEmail($submitted['email']));
        self::assertTrue(self::get(\OCP\IGroupManager::class)->isInGroup((string)$done->getNcUserId(), self::MEMBER_GROUP));
    }

    public function testWatchdogStopsInterruptedAdmission(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        self::get(AdmissionLockService::class)->claim($id);
        self::get(MemberNumberReservationService::class)->reserve($id);

        // As if the process had died an hour and a half ago.
        self::db()->executeStatement(
            'UPDATE *PREFIX*va_applications SET updated_at = ? WHERE id = ?',
            [time() - 5400, $id]
        );

        $result = self::get(AdmissionWatchdog::class)->check();

        self::assertContains($id, $result['stopped']);
        self::assertSame(AdmissionWatchdog::INTERRUPTED, self::application($id)->getProcessingError());
        self::assertSame(['admin', self::ADMIN], self::notifications($id, 'application_stopped_admin'));

        // Nothing is retried automatically.
        self::assertSame('number_reserved', self::application($id)->getIntegrationStep());
        self::assertNull(self::application($id)->getMemberId());
    }

    public function testRecentRunIsNotTouchedByWatchdog(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        self::get(AdmissionLockService::class)->claim($id);

        $result = self::get(AdmissionWatchdog::class)->check();

        self::assertNotContains($id, $result['stopped']);
        self::assertNull(self::application($id)->getProcessingError());

        // Leave it finished for the cleanup.
        self::assertTrue(self::get(AdmissionStarter::class)->start($id));
        self::assertSame(Application::STATUS_COMPLETED, self::application($id)->getStatus());
    }
}

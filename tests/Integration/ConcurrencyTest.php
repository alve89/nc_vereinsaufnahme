<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionLockService;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCP\IUserManager;

/**
 * Real parallel PHP processes against the same database.
 */
final class ConcurrencyTest extends IntegrationTestCase {

    public function testSameEmailSubmittedTwiceAtOnce(): void {

        $email = self::newEmail();

        $results = self::parallel([['submit', $email], ['submit', $email], ['submit', $email]]);

        foreach ($results as $result) {
            self::assertSame(0, $result['exit'], $result['output']);
        }

        self::assertCount(
            1,
            self::rows('SELECT id FROM *PREFIX*va_applications WHERE email = ?', [$email])
        );
    }

    public function testSameAdmissionRunTwiceAtOnce(): void {

        $submitted = $this->approvedApplication(false);
        $id = $submitted['id'];

        self::assertSame(Application::STATUS_APPROVED, self::application($id)->getStatus());
        self::assertNull(self::application($id)->getIntegrationStep());

        $results = self::parallel([['run', (string)$id], ['run', (string)$id]]);

        foreach ($results as $result) {
            self::assertSame(0, $result['exit'], $result['output']);
        }

        $a = self::application($id);

        self::assertNull($a->getProcessingError(), (string)$a->getProcessingError());
        self::assertSame(Application::STATUS_COMPLETED, $a->getStatus());
        self::assertCount(1, self::members((string)$a->getMemberNumber()));
        self::assertCount(
            1,
            self::rows('SELECT id FROM *PREFIX*vbh_assignments WHERE member_id = ?', [$a->getMemberId()])
        );
        self::assertCount(
            1,
            self::get(IUserManager::class)->getByEmail($submitted['email'])
        );
    }

    public function testTwoAdmissionsAtOnce(): void {

        $first = $this->approvedApplication(false);
        $second = $this->approvedApplication(false);

        $results = self::parallel([['run', (string)$first['id']], ['run', (string)$second['id']]]);

        foreach ($results as $result) {
            self::assertSame(0, $result['exit'], $result['output']);
        }

        $a = self::application($first['id']);
        $b = self::application($second['id']);

        foreach ([$a, $b] as $application) {
            self::assertNull($application->getProcessingError(), (string)$application->getProcessingError());
            self::assertSame(Application::STATUS_COMPLETED, $application->getStatus());
            self::assertCount(1, self::members((string)$application->getMemberNumber()));
        }

        self::assertNotSame($a->getMemberNumber(), $b->getMemberNumber());
        self::assertNotSame($a->getMemberId(), $b->getMemberId());
        self::assertNotSame($a->getNcUserId(), $b->getNcUserId());
    }

    /**
     * The number step itself at the same moment in four processes (in a
     * whole admission it is too short to coincide by chance).
     */
    public function testMemberNumbersReservedAtOnce(): void {

        $ids = [];

        for ($i = 0; $i < 4; $i++) {
            $id = $this->approvedApplication(false)['id'];
            self::get(AdmissionLockService::class)->claim($id);
            $ids[] = $id;
        }

        $results = self::parallel(array_map(
            static fn (int $id) => ['reserve', (string)$id],
            $ids
        ));

        foreach ($results as $result) {
            self::assertSame(0, $result['exit'], $result['output']);
        }

        $numbers = [];

        foreach ($ids as $id) {
            $a = self::application($id);
            self::assertSame('number_reserved', $a->getIntegrationStep());
            self::assertNull($a->getProcessingError());
            $numbers[] = $a->getMemberNumber();
        }

        self::assertCount(4, array_unique($numbers), implode(', ', $numbers));

        // Finish them, so nothing is left halfway.
        foreach ($ids as $id) {
            self::assertTrue(self::get(AdmissionStarter::class)->start($id));
            self::assertSame(Application::STATUS_COMPLETED, self::application($id)->getStatus());
        }
    }
}

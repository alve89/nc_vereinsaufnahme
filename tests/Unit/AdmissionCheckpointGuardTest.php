<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AccountProvisioningService;
use OCA\Vereinsaufnahme\Service\AdmissionCheckpointGuard;
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\DB\IResult;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Direct checks of the shared guard. The services using it are covered
 * by their own tests with the real guard.
 */
final class AdmissionCheckpointGuardTest extends TestCase {

    private function createGuard(
        mixed $lockedId = 7,
        array $plan = ['approvals' => ['board1', 'board2'], 'rejections' => []],
        array $decision = ['approvals' => ['board1', 'board2'], 'rejections' => []]
    ): AdmissionCheckpointGuard {

        $result = $this->createStub(IResult::class);
        $result->method('fetchOne')->willReturn($lockedId);

        $db = $this->createStub(IDBConnection::class);
        $db->method('executeQuery')->willReturn($result);

        $applications = $this->createStub(ApplicationMapper::class);
        $applications->method('find')->willReturn($this->createApplication());

        // Real number check, stubbed application and plan checks.
        $state = new class ($plan) extends AdmissionStateValidator {
            public function __construct(private array $plan) {
            }

            public function validateApplication(
                Application $application,
                int $applicationId,
                bool $allowAssignmentId = false,
                bool $allowNcUserId = false
            ): array {
                if (!$allowAssignmentId || !$allowNcUserId) {
                    throw new \LogicException('Checkpoints allow both.');
                }

                return $this->plan;
            }
        };

        $decisions = $this->createStub(AdmissionDecisionValidator::class);
        $decisions->method('validate')->willReturn($decision);

        return new AdmissionCheckpointGuard(
            $db,
            $applications,
            $state,
            $decisions,
            $this->createStub(AdmissionConfigurationValidator::class),
            $this->createStub(AccountProvisioningService::class),
            $this->createStub(MemberService::class),
            $this->createStub(AdmissionMemberValidator::class)
        );
    }

    private function createApplication(): Application {

        $a = new Application();
        $a->setId(7);
        $a->setJoinedAt('2026-12-01');
        $a->setMemberNumber('2026-0042');
        $a->setMemberId(51);
        $a->setAssignmentId(81);
        $a->setPlannedNcUserId('peter.meier');
        $a->setNcUserId('peter.meier');

        return $a;
    }

    public function testLockLoadsApplication(): void {

        self::assertSame(7, $this->createGuard()->lock(7)->getId());
        self::assertSame(7, $this->createGuard('7')->lock(7)->getId());
    }

    #[DataProvider('wrongLocks')]
    public function testLockRejectsMissingRow(mixed $lockedId): void {

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('nicht gefunden');

        $this->createGuard($lockedId)->lock(7);
    }

    public static function wrongLocks(): array {
        return [[false], [null], [8], ['8'], ['7 '], [7.0]];
    }

    public function testValidAdmission(): void {

        $result = $this->createGuard()
            ->validateAdmission($this->createApplication(), 7);

        self::assertSame(['board1', 'board2'], $result['decision']['approvals']);
        self::assertSame([], $result['plan']['rejections']);
    }

    public function testDecisionMismatch(): void {

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Vorstandsbeschluss');

        $this->createGuard(7, ['approvals' => ['board1', 'board3'], 'rejections' => []])
            ->validateAdmission($this->createApplication(), 7);
    }

    #[DataProvider('invalidNumbers')]
    public function testInvalidMemberNumber(?string $number, string $joinedAt): void {

        $a = $this->createApplication();
        $a->setMemberNumber($number);
        $a->setJoinedAt($joinedAt);

        $this->expectException(DomainException::class);

        $this->createGuard()->validateAdmission($a, 7);
    }

    public static function invalidNumbers(): array {
        return [
            'none' => [null, '2026-12-01'],
            'other year' => ['2025-0042', '2026-12-01'],
            'too short' => ['2026-042', '2026-12-01'],
            'bad date' => ['2026-0042', '2026-13-01'],
        ];
    }

    public function testValidReferences(): void {

        $this->createGuard()->assertReferences($this->createApplication());

        $this->addToAssertionCount(1);
    }

    #[DataProvider('invalidReferences')]
    public function testInvalidReferences(callable $modify): void {

        $a = $this->createApplication();
        $modify($a);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(AdmissionCheckpointGuard::INVALID_STATE);

        $this->createGuard()->assertReferences($a);
    }

    public static function invalidReferences(): array {
        return [
            'no member' => [static fn (Application $a) => $a->setMemberId(null)],
            'member zero' => [static fn (Application $a) => $a->setMemberId(0)],
            'no assignment' => [static fn (Application $a) => $a->setAssignmentId(null)],
            'assignment zero' => [static fn (Application $a) => $a->setAssignmentId(0)],
            'assignment negative' => [static fn (Application $a) => $a->setAssignmentId(-1)],
            'no account' => [static fn (Application $a) => $a->setNcUserId(null)],
            'other account' => [static fn (Application $a) => $a->setNcUserId('someone')],
            'other plan' => [static fn (Application $a) => $a->setPlannedNcUserId('someone')],
        ];
    }
}

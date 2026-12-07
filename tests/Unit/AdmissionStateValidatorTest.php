<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionStateValidatorTest extends TestCase {

    private function createApplication(
        string $membershipType = 'active',
        string $accountAction = 'create_new'
    ): Application {

        $now = time();

        $joinedAt = (
            new \DateTimeImmutable('@' . ($now - 60))
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        $a = new Application();

        $a->setId(7);
        $a->setStatus(Application::STATUS_PROCESSING);
        $a->setCreatedAt($now - 300);
        $a->setVerifiedAt($now - 240);
        $a->setVotingStartedAt($now - 180);
        $a->setDecidedAt($now - 60);
        $a->setProcessingStartedAt($now - 30);
        $a->setProcessingAttempts(1);
        $a->setIntegrationStep('number_reserved');
        $a->setMembershipType($membershipType);
        $a->setJoinedAt($joinedAt);
        $a->setAccountAction($accountAction);
        $a->setPlannedNcUserId('peter.meier');

        $a->setAdmissionPlan(json_encode([
            'planVersion' => 1,
            'applicationId' => 7,
            'status' => 'approved',
            'automaticAdmissionEnabled' => true,
            'joinedAt' => $joinedAt,
            'plannedAt' => $now - 30,
            'membershipType' => $membershipType,
            'accountAction' => $accountAction,
            'plannedNcUserId' => 'peter.meier',
        ], JSON_THROW_ON_ERROR));

        return $a;
    }

    #[DataProvider('validConfigurations')]
    public function testValidPlan(
        string $membershipType,
        string $accountAction
    ): void {

        $a = $this->createApplication(
            $membershipType,
            $accountAction
        );

        $plan = (new AdmissionStateValidator())
            ->validateApplication($a, 7);

        self::assertSame(
            $membershipType,
            $plan['membershipType']
        );

        self::assertSame(
            $accountAction,
            $plan['accountAction']
        );

        self::assertSame(
            $a->getJoinedAt(),
            $plan['joinedAt']
        );
    }

    public static function validConfigurations(): array {
        return [
            ['active', 'create_new'],
            ['active', 'link_existing'],
            ['passive', 'create_new'],
            ['passive', 'link_existing'],
        ];
    }

    public function testExistingMemberIdIsAllowed(): void {

        $a = $this->createApplication();

        $a->setMemberId(42);
        $a->setIntegrationStep('member_created');

        $plan = (new AdmissionStateValidator())
            ->validateApplication($a, 7);

        self::assertSame(7, $plan['applicationId']);
        self::assertSame(42, $a->getMemberId());
    }

    public function testNcUserIdForbiddenByDefault(): void {

        $a = $this->createApplication();
        $a->setNcUserId('peter.meier');

        $this->expectException(DomainException::class);

        (new AdmissionStateValidator())
            ->validateApplication($a, 7, true);
    }

    public function testNcUserIdAllowedExplicitly(): void {

        $a = $this->createApplication();
        $a->setAssignmentId(81);
        $a->setNcUserId('peter.meier');

        $plan = (new AdmissionStateValidator())
            ->validateApplication($a, 7, true, true);

        self::assertSame('peter.meier', $plan['plannedNcUserId']);
    }

    public function testAssignmentIdStillForbiddenWithNcUserIdAllowed(): void {

        $a = $this->createApplication();
        $a->setAssignmentId(81);

        $this->expectException(DomainException::class);

        (new AdmissionStateValidator())
            ->validateApplication($a, 7, false, true);
    }

    #[DataProvider('invalidMembershipTypes')]
    public function testInvalidMembershipType(
        string $membershipType
    ): void {

        $a = $this->createApplication($membershipType);

        $this->expectException(DomainException::class);

        (new AdmissionStateValidator())
            ->validateApplication($a, 7);
    }

    public static function invalidMembershipTypes(): array {
        return [
            [''],
            ['unknown'],
            ['ACTIVE'],
            ['admin'],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testInvalidApplicationId(int $id): void {

        $a = $this->createApplication();
        $a->setId($id);

        $this->expectException(DomainException::class);

        (new AdmissionStateValidator())
            ->validateApplication($a, $id);
    }

    public static function invalidIds(): array {
        return [
            [0],
            [-1],
        ];
    }

    #[DataProvider('invalidDates')]
    public function testInvalidJoinedAt(string $date): void {

        $this->expectException(DomainException::class);

        (new AdmissionStateValidator())
            ->validateNumber('2026-0001', $date);
    }

    public static function invalidDates(): array {
        return [
            [''],
            ['2026'],
            ['2026-02-30'],
            ['2026-13-01'],
            ['2026-00-01'],
            ['2026-12-00'],
            ['2026-1-1'],
            ['2026-12-03 '],
            ['2026-12-03T12:00:00'],
            ['abcd-12-03'],
        ];
    }

    public function testValidLeapYearDate(): void {

        (new AdmissionStateValidator())
            ->validateNumber('2028-0001', '2028-02-29');

        $this->addToAssertionCount(1);
    }
}

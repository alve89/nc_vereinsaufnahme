<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\AdmissionLockService;
use OCA\Vereinsaufnahme\Service\AdmissionService;
use OCA\Vereinsaufnahme\Service\UsernameService;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AdmissionLockServiceTest extends TestCase {

    private function createApplication(
        int $id = 7,
        string $email = 'peter@example.org',
        string $status = Application::STATUS_APPROVED
    ): Application {

        $application = new Application();

        $application->setId($id);
        $application->setFirstName('Peter');
        $application->setLastName('Meier');
        $application->setEmail($email);
        $application->setStatus($status);
        $application->setProcessingAttempts(0);

        $application->setDecidedAt(
            strtotime('2026-12-03T12:00:00+01:00')
        );

        return $application;
    }

    private function createPlan(
        string $action = 'create_new',
        ?string $existingUid = null
    ): array {

        return [
            'applicationId' => 7,
            'status' => Application::STATUS_APPROVED,
            'approvals' => ['board1', 'board2'],
            'rejections' => [],
            'membershipType' => 'active',
            'country' => 'DE',
            'contributionGroupId' => 1,
            'contributionGroupName' => 'Aktives Mitglied',
            'monthlyAmountCents' => 2000,
            'intervalMonths' => 1,
            'nextcloudGroup' => 'Gesangstalente',
            'accountAction' => $action,
            'existingNcUserId' => $existingUid,
            'automaticAdmissionEnabled' => true,
        ];
    }

    private function createFixture(
        array $options = [],
        array $mocks = []
    ): array {

        $application = $options['application']
            ?? $this->createApplication();

        $lockedApplication = $options['lockedApplication']
            ?? $application;

        $plan = $options['plan']
            ?? $this->createPlan();

        $db = in_array('db', $mocks, true)
            ? $this->createMock(IDBConnection::class)
            : $this->createStub(IDBConnection::class);

        $config = $this->createStub(IConfig::class);

        $config->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $mapper = in_array('mapper', $mocks, true)
            ? $this->createMock(ApplicationMapper::class)
            : $this->createStub(ApplicationMapper::class);

        $mapper->method('find')
            ->willReturnOnConsecutiveCalls(
                $application,
                $lockedApplication
            );

        $mapper->method('findByEmail')
            ->willReturn(
                $options['otherApplications'] ?? []
            );

        $mapper->method('update')
            ->willReturnCallback(
                static fn ($entity) => $entity
            );

        $admission = in_array('admission', $mocks, true)
            ? $this->createMock(AdmissionService::class)
            : $this->createStub(AdmissionService::class);

        $admission->method('preflight')
            ->willReturn($plan);

        $username = in_array('username', $mocks, true)
            ? $this->createMock(UsernameService::class)
            : $this->createStub(UsernameService::class);

        $username->method('generate')
            ->willReturn('peter.meier');

        $result = in_array('result', $mocks, true)
            ? $this->createMock(IResult::class)
            : $this->createStub(IResult::class);

        $result->method('fetchOne')
            ->willReturn(
                array_key_exists('lockedId', $options)
                    ? $options['lockedId']
                    : 7
            );

        $db->method('executeQuery')
            ->willReturn($result);

        $configuration = in_array('configuration', $mocks, true)
            ? $this->createMock(AdmissionConfigurationValidator::class)
            : $this->createStub(AdmissionConfigurationValidator::class);

        $service = new AdmissionLockService(
            $db,
            $config,
            $mapper,
            $admission,
            $username,
            $configuration
        );

        return [
            'service' => $service,
            'application' => $application,
            'db' => $db,
            'mapper' => $mapper,
            'admission' => $admission,
            'username' => $username,
            'result' => $result,
            'configuration' => $configuration,
        ];
    }

    private function expectRollback(array $f): void {

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');

        $f['mapper']->expects(self::never())
            ->method('update');
    }

    public function testDisabledAutomaticAdmission(): void {

        $f = $this->createFixture([
            'enabled' => 'no',
        ], ['admission', 'db', 'mapper']);

        $f['db']->expects(self::never())
            ->method('beginTransaction');

        $f['mapper']->expects(self::never())
            ->method('find');

        $f['admission']->expects(self::never())
            ->method('preflight');

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Die automatische Aufnahme ist deaktiviert.'
        );

        $f['service']->claim(7);
    }

    public function testSuccessfulClaim(): void {

        $f = $this->createFixture([], ['admission', 'db', 'mapper', 'result', 'username']);

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['admission']->expects(self::once())
            ->method('preflight')
            ->with(7);

        $f['username']->expects(self::once())
            ->method('generate')
            ->with('Peter', 'Meier');

        $f['mapper']->expects(self::once())
            ->method('update')
            ->with($f['application']);

        $before = time();

        $plan = $f['service']->claim(7);

        $after = time();

        $application = $f['application'];

        self::assertSame(
            Application::STATUS_PROCESSING,
            $application->getStatus()
        );

        self::assertSame(
            1,
            $application->getProcessingAttempts()
        );

        self::assertSame(
            'validated',
            $application->getIntegrationStep()
        );

        self::assertNull(
            $application->getProcessingError()
        );

        self::assertSame(
            '2026-12-03',
            $plan['joinedAt']
        );

        self::assertSame(
            '2027-01-01',
            $plan['contributionStart']
        );

        self::assertSame(
            'peter.meier',
            $plan['plannedNcUserId']
        );

        self::assertSame(1, $plan['planVersion']);

        self::assertGreaterThanOrEqual(
            $before,
            $plan['plannedAt']
        );

        self::assertLessThanOrEqual(
            $after,
            $plan['plannedAt']
        );

        self::assertSame(
            $plan['plannedAt'],
            $application->getProcessingStartedAt()
        );

        self::assertSame(
            $plan['plannedAt'],
            $application->getUpdatedAt()
        );

        self::assertSame(
            $plan['joinedAt'],
            $application->getJoinedAt()
        );

        self::assertSame(
            'create_new',
            $application->getAccountAction()
        );

        self::assertSame(
            $plan['plannedNcUserId'],
            $application->getPlannedNcUserId()
        );

        self::assertSame(
            $plan,
            json_decode(
                $application->getAdmissionPlan(),
                true,
                512,
                JSON_THROW_ON_ERROR
            )
        );

        self::assertNull($application->getMemberId());
        self::assertNull($application->getMemberNumber());
        self::assertNull($application->getAssignmentId());
        self::assertNull($application->getNcUserId());
        self::assertNull($application->getCompletedAt());
    }

    public function testLinkExistingAccount(): void {

        $f = $this->createFixture([
            'plan' => $this->createPlan(
                'link_existing',
                'existing.user'
            ),
        ], ['username']);

        $f['username']->expects(self::never())
            ->method('generate');

        $plan = $f['service']->claim(7);

        self::assertSame(
            'existing.user',
            $plan['plannedNcUserId']
        );

        self::assertSame(
            'link_existing',
            $f['application']->getAccountAction()
        );

        self::assertSame(
            'existing.user',
            $f['application']->getPlannedNcUserId()
        );
    }

    public function testEmailLockUsesNormalizedHash(): void {

        $application = $this->createApplication(
            email: '  Peter@Example.ORG  '
        );

        $f = $this->createFixture([
            'application' => $application,
        ], ['db', 'mapper']);

        $expectedHash = hash(
            'sha256',
            'peter@example.org'
        );

        $statements = [];

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(
                function (
                    string $sql,
                    array $params = []
                ) use (&$statements): int {

                    $statements[] = [$sql, $params];

                    return 1;
                }
            );

        $f['mapper']->expects(self::once())
            ->method('findByEmail')
            ->with('peter@example.org');

        $f['service']->claim(7);

        self::assertStringContainsString(
            'INSERT INTO *PREFIX*va_submission_locks',
            $statements[0][0]
        );

        self::assertSame(
            [$expectedHash],
            $statements[0][1]
        );

        self::assertStringContainsString(
            'DELETE FROM *PREFIX*va_submission_locks',
            $statements[1][0]
        );

        self::assertSame(
            [$expectedHash],
            $statements[1][1]
        );
    }

    public function testApplicationRowIsLocked(): void {

        $f = $this->createFixture([], ['db']);

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->with(
                self::stringContains('FOR UPDATE'),
                [7]
            );

        $f['service']->claim(7);
    }

    #[DataProvider('missingLockedIds')]
    public function testMissingLockedApplication(
        mixed $lockedId
    ): void {

        $f = $this->createFixture([
            'lockedId' => $lockedId,
        ], ['admission', 'db', 'mapper', 'result']);

        $this->expectRollback($f);

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['admission']->expects(self::never())
            ->method('preflight');

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Der Antrag wurde nicht gefunden.'
        );

        $f['service']->claim(7);
    }

    public static function missingLockedIds(): array {

        return [
            [false],
            [null],
        ];
    }

    public function testEmailChangedDuringClaim(): void {

        $f = $this->createFixture([
            'lockedApplication' =>
                $this->createApplication(
                    email: 'changed@example.org'
                ),
        ], ['admission', 'db', 'mapper']);

        $this->expectRollback($f);

        $f['admission']->expects(self::never())
            ->method('preflight');

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Die E-Mail-Adresse wurde verändert.'
        );

        $f['service']->claim(7);
    }

    #[DataProvider('blockingStatuses')]
    public function testOtherApplicationBlocksClaim(
        string $status
    ): void {

        $other = $this->createApplication(
            id: 8,
            status: $status
        );

        $f = $this->createFixture([
            'otherApplications' => [$other],
        ], ['admission', 'db', 'mapper']);

        $this->expectRollback($f);

        $f['admission']->expects(self::never())
            ->method('preflight');

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Eine andere Aufnahme mit dieser'
        );

        $f['service']->claim(7);
    }

    public static function blockingStatuses(): array {

        return [
            [Application::STATUS_PROCESSING],
            [Application::STATUS_COMPLETED],
        ];
    }

    #[DataProvider('nonBlockingStatuses')]
    public function testOtherApplicationDoesNotBlockClaim(
        string $status
    ): void {

        $other = $this->createApplication(
            id: 8,
            status: $status
        );

        $f = $this->createFixture([
            'otherApplications' => [$other],
        ], ['db']);

        $f['db']->expects(self::once())
            ->method('commit');

        $plan = $f['service']->claim(7);

        self::assertSame(
            7,
            $plan['applicationId']
        );
    }

    public static function nonBlockingStatuses(): array {

        return [
            [Application::STATUS_PENDING_VERIFICATION],
            [Application::STATUS_PENDING_VOTE],
            [Application::STATUS_APPROVED],
            [Application::STATUS_REJECTED],
        ];
    }

    public function testCurrentApplicationIsNotDuplicate(): void {

        $application = $this->createApplication();

        $f = $this->createFixture([
            'application' => $application,
            'otherApplications' => [$application],
        ], []);

        $plan = $f['service']->claim(7);

        self::assertSame(
            7,
            $plan['applicationId']
        );
    }

    #[DataProvider('admissionDates')]
    public function testAdmissionDates(
        string $decisionTime,
        string $expectedJoinedAt,
        string $expectedContributionStart
    ): void {

        $application = $this->createApplication();

        $application->setDecidedAt(
            strtotime($decisionTime)
        );

        $f = $this->createFixture([
            'application' => $application,
        ], []);

        $plan = $f['service']->claim(7);

        self::assertSame(
            $expectedJoinedAt,
            $plan['joinedAt']
        );

        self::assertSame(
            $expectedContributionStart,
            $plan['contributionStart']
        );
    }

    public static function admissionDates(): array {

        return [
            [
                '2026-12-31T23:30:00+01:00',
                '2026-12-31',
                '2027-01-01',
            ],
            [
                '2026-12-31T23:30:00Z',
                '2027-01-01',
                '2027-02-01',
            ],
            [
                '2028-02-29T12:00:00+01:00',
                '2028-02-29',
                '2028-03-01',
            ],
            [
                '2026-06-30T22:30:00Z',
                '2026-07-01',
                '2026-08-01',
            ],
            [
                '2026-04-15T12:00:00+02:00',
                '2026-04-15',
                '2026-05-01',
            ],
        ];
    }

    public function testRollbackOnPreflightFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper', 'admission', 'username']
        );

        $this->expectRollback($f);

        $f['admission']->expects(self::once())
            ->method('preflight')
            ->with(7)
            ->willThrowException(
                new DomainException('Preflight fehlgeschlagen.')
            );

        $f['username']->expects(self::never())
            ->method('generate');

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Preflight fehlgeschlagen.'
        );

        $f['service']->claim(7);
    }

    public function testRollbackOnUsernameFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper', 'username']
        );

        $this->expectRollback($f);

        $f['username']->expects(self::once())
            ->method('generate')
            ->willThrowException(
                new RuntimeException(
                    'Benutzernamengenerierung fehlgeschlagen.'
                )
            );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Benutzernamengenerierung fehlgeschlagen.'
        );

        $f['service']->claim(7);
    }

    public function testRollbackOnUpdateFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper']
        );

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $f['mapper']->expects(self::once())
            ->method('update')
            ->willThrowException(
                new RuntimeException(
                    'Speicherung fehlgeschlagen.'
                )
            );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Speicherung fehlgeschlagen.'
        );

        $f['service']->claim(7);
    }

    public function testRollbackOnEmailLockFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper', 'admission']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::once())
            ->method('executeStatement')
            ->willThrowException(
                new RuntimeException(
                    'E-Mail-Sperre fehlgeschlagen.'
                )
            );

        $f['db']->expects(self::never())
            ->method('executeQuery');

        $f['admission']->expects(self::never())
            ->method('preflight');

        $this->expectException(RuntimeException::class);

        $f['service']->claim(7);
    }

    public function testRollbackOnApplicationLockFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper', 'admission']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->willThrowException(
                new RuntimeException(
                    'Antragssperre fehlgeschlagen.'
                )
            );

        $f['admission']->expects(self::never())
            ->method('preflight');

        $this->expectException(RuntimeException::class);

        $f['service']->claim(7);
    }

    public function testAlreadyClaimedApplication(): void {

        $application = $this->createApplication(
            status: Application::STATUS_PROCESSING
        );

        $application->setProcessingAttempts(1);
        $application->setIntegrationStep('validated');

        $f = $this->createFixture(
            ['application' => $application],
            ['db', 'mapper', 'admission', 'username']
        );

        $this->expectRollback($f);

        $f['admission']->expects(self::once())
            ->method('preflight')
            ->willThrowException(
                new DomainException(
                    'Der Antrag wird bereits verarbeitet.'
                )
            );

        $f['username']->expects(self::never())
            ->method('generate');

        $this->expectException(DomainException::class);

        $f['service']->claim(7);
    }

    public function testRollbackOnEmailLockReleaseFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper']
        );

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');

        $f['mapper']->expects(self::once())
            ->method('update');

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(
                static function (string $sql): int {

                    if (str_contains($sql, 'DELETE FROM')) {
                        throw new RuntimeException(
                            'Freigabe der E-Mail-Sperre fehlgeschlagen.'
                        );
                    }

                    return 1;
                }
            );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Freigabe der E-Mail-Sperre fehlgeschlagen.'
        );

        $f['service']->claim(7);
    }

    public function testConfigurationValidatedWithFrozenPlan(): void {

        $f = $this->createFixture([], ['configuration', 'mapper']);

        $validated = false;

        $f['configuration']->expects(self::once())
            ->method('validateBeforeCreation')
            ->willReturnCallback(
                static function (
                    Application $application,
                    array $plan
                ) use (&$validated): void {

                    self::assertSame(
                        '2026-12-03',
                        $application->getJoinedAt()
                    );

                    self::assertSame(
                        '2027-01-01',
                        $plan['contributionStart']
                    );

                    self::assertSame(
                        'Gesangstalente',
                        $plan['nextcloudGroup']
                    );

                    self::assertSame(
                        Application::STATUS_APPROVED,
                        $application->getStatus()
                    );

                    $validated = true;
                }
            );

        $f['mapper']->expects(self::once())
            ->method('update')
            ->willReturnCallback(
                static function ($entity) use (&$validated) {
                    self::assertTrue($validated);

                    return $entity;
                }
            );

        $f['service']->claim(7);
    }

    public function testRollbackOnConfigurationFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'mapper', 'configuration']
        );

        $this->expectRollback($f);

        $f['configuration']->expects(self::once())
            ->method('validateBeforeCreation')
            ->willThrowException(
                new DomainException(
                    'Der Beitragsbeginn liegt in der Vergangenheit. '
                    . 'Eine manuelle Prüfung ist erforderlich.'
                )
            );

        $f['db']->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('INSERT INTO'));

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage('Vergangenheit');

        $f['service']->claim(7);
    }

    public function testPreflightFailureSkipsConfiguration(): void {

        $f = $this->createFixture(
            [],
            ['admission', 'configuration']
        );

        $f['admission']->expects(self::once())
            ->method('preflight')
            ->willThrowException(
                new DomainException('Preflight fehlgeschlagen.')
            );

        $f['configuration']->expects(self::never())
            ->method('validateBeforeCreation');

        $this->expectException(DomainException::class);

        $f['service']->claim(7);
    }
}

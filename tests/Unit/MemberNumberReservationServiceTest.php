<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use LogicException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\MemberNumberService;
use OCA\Vereinsaufnahme\Service\MemberNumberReservationService;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MemberNumberReservationServiceTest extends TestCase {

    private function createFixture(
        array $options = [],
        array $mocks = []
    ): array {

        $types = [
            'db' => IDBConnection::class,
            'config' => IConfig::class,
            'applications' => ApplicationMapper::class,
            'numbers' => MemberNumberService::class,
            'result' => IResult::class,
        ];

        $f = [];

        foreach ($types as $name => $type) {
            $f[$name] = in_array($name, $mocks, true)
                ? $this->createMock($type)
                : $this->createStub($type);
        }

        $now = time();

        $joinedAt = (
            new \DateTimeImmutable('@' . ($now - 60))
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        $application = new Application();

        $application->setId(7);
        $application->setStatus(
            Application::STATUS_PROCESSING
        );
        $application->setMembershipType('active');
        $application->setCreatedAt($now - 300);
        $application->setVerifiedAt($now - 240);
        $application->setVotingStartedAt($now - 180);
        $application->setDecidedAt($now - 60);
        $application->setProcessingStartedAt($now - 30);
        $application->setProcessingAttempts(1);
        $application->setIntegrationStep('validated');
        $application->setJoinedAt($joinedAt);
        $application->setAccountAction('create_new');
        $application->setPlannedNcUserId('peter.meier');

        $plan = [
            'planVersion' => 1,
            'applicationId' => 7,
            'status' => Application::STATUS_APPROVED,
            'automaticAdmissionEnabled' => true,
            'joinedAt' => $joinedAt,
            'plannedAt' => $now - 30,
            'membershipType' => 'active',
            'accountAction' => 'create_new',
            'plannedNcUserId' => 'peter.meier',
        ];

        $plan = array_replace(
            $plan,
            $options['planChanges'] ?? []
        );

        $application->setAdmissionPlan(
            json_encode($plan, JSON_THROW_ON_ERROR)
        );

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($application);
        }

        $f['config']->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $f['db']->method('inTransaction')
            ->willReturn($options['inTransaction'] ?? false);

        $f['db']->method('executeQuery')
            ->willReturn($f['result']);

        $f['result']->method('fetchOne')
            ->willReturn(
                array_key_exists('lockedId', $options)
                    ? $options['lockedId']
                    : 7
            );

        $f['applications']->method('find')
            ->willReturn($application);

        $number = substr($joinedAt, 0, 4) . '-0001';

        if (!($options['generationFails'] ?? false)) {
            $f['numbers']->method('generateWithinTransaction')
                ->willReturn(
                    $options['generatedNumber'] ?? $number
                );
        }

        $f['application'] = $application;
        $f['number'] = $number;
        $f['joinedAt'] = $joinedAt;

        $f['service'] = new MemberNumberReservationService(
            $f['db'],
            $f['config'],
            $f['applications'],
            $f['numbers'],
            new AdmissionStateValidator()
        );

        return $f;
    }

    private function expectRollback(array $f): void {

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');
    }

    private function expectNoReservation(array $f): void {

        $f['numbers']->expects(self::never())
            ->method('generateWithinTransaction');

        $f['numbers']->expects(self::never())
            ->method('generate');

        $f['applications']->expects(self::never())
            ->method('update');
    }

    public function testSuccessfulReservation(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers', 'result']
        );

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->with(
                self::stringContains('FOR UPDATE'),
                [7]
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['numbers']->expects(self::never())
            ->method('generate');

        $f['numbers']->expects(self::once())
            ->method('generateWithinTransaction')
            ->with($f['joinedAt']);

        $updated = false;

        $f['applications']->expects(self::once())
            ->method('update')
            ->willReturnCallback(
                function (Application $a) use (
                    $f,
                    &$updated
                ): Application {

                    self::assertSame(
                        $f['number'],
                        $a->getMemberNumber()
                    );

                    self::assertSame(
                        'number_reserved',
                        $a->getIntegrationStep()
                    );

                    self::assertSame(
                        Application::STATUS_PROCESSING,
                        $a->getStatus()
                    );

                    self::assertNotNull($a->getUpdatedAt());
                    self::assertNull($a->getMemberId());

                    $updated = true;

                    return $a;
                }
            );

        $f['db']->expects(self::once())
            ->method('commit')
            ->willReturnCallback(
                function () use (&$updated): void {
                    self::assertTrue($updated);
                }
            );

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(
            $f['number'],
            $f['service']->reserve(7)
        );
    }

    public function testRepeatedReservation(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $f['application']->setMemberNumber($f['number']);
        $f['application']->setIntegrationStep(
            'number_reserved'
        );

        $this->expectNoReservation($f);

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(
            $f['number'],
            $f['service']->reserve(7)
        );
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequest(
        array $options,
        int $id,
        string $exception
    ): void {

        $f = $this->createFixture(
            $options,
            ['db', 'applications', 'numbers']
        );

        $this->expectNoReservation($f);

        foreach ([
            'beginTransaction',
            'executeQuery',
            'commit',
            'rollBack',
        ] as $method) {
            $f['db']->expects(self::never())
                ->method($method);
        }

        $this->expectException($exception);

        $f['service']->reserve($id);
    }

    public static function invalidRequests(): array {
        return [
            'Disabled' => [
                ['enabled' => 'no'],
                7,
                DomainException::class,
            ],
            'Zero ID' => [
                [],
                0,
                DomainException::class,
            ],
            'Negative ID' => [
                [],
                -1,
                DomainException::class,
            ],
            'Existing transaction' => [
                ['inTransaction' => true],
                7,
                LogicException::class,
            ],
        ];
    }

    #[DataProvider('missingApplications')]
    public function testMissingApplication(
        mixed $lockedId
    ): void {

        $f = $this->createFixture(
            ['lockedId' => $lockedId],
            ['db', 'applications', 'numbers', 'result']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['applications']->expects(self::never())
            ->method('find');

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    public static function missingApplications(): array {
        return [
            [false],
            [null],
            [8],
        ];
    }

    #[DataProvider('invalidApplicationFields')]
    public function testInvalidApplicationField(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyApplication' =>
                    static function (Application $a) use (
                        $field,
                        $value
                    ): void {
                        $a->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'numbers']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    public static function invalidApplicationFields(): array {
        return [
            ['Id', 8],
            ['Status', Application::STATUS_APPROVED],
            ['Status', Application::STATUS_REJECTED],
            ['Status', 'failed'],
            ['Status', Application::STATUS_COMPLETED],
            ['Status', Application::STATUS_PENDING_VOTE],
            ['Status', Application::STATUS_PENDING_VERIFICATION],
            ['ProcessingStartedAt', null],
            ['ProcessingAttempts', 0],
            ['ProcessingAttempts', -1],
            ['ProcessingError', 'Previous error'],
            ['MemberId', 42],
            ['AssignmentId', 12],
            ['NcUserId', 'peter.meier'],
            ['CompletedAt', 123],
            ['IntegrationStep', null],
            ['IntegrationStep', 'member_created'],
            ['IntegrationStep', 'unknown'],
            ['MemberNumber', '2026-0042'],
            ['CreatedAt', null],
            ['CreatedAt', 0],
            ['VerifiedAt', null],
            ['VotingStartedAt', null],
            ['DecidedAt', null],
            ['ProcessingStartedAt', 1],
            ['ProcessingStartedAt', time() + 3600],
            ['JoinedAt', null],
            ['JoinedAt', '2000-01-01'],
            ['MembershipType', 'passive'],
            ['AccountAction', 'blocked'],
            ['PlannedNcUserId', null],
            ['PlannedNcUserId', ''],
            ['AdmissionPlan', null],
        ];
    }

    #[DataProvider('invalidPlanFields')]
    public function testInvalidPlanField(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            ['planChanges' => [$field => $value]],
            ['db', 'applications', 'numbers']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    public static function invalidPlanFields(): array {
        return [
            ['planVersion', 2],
            ['planVersion', '1'],
            ['applicationId', 8],
            ['applicationId', '7'],
            ['status', 'rejected'],
            ['automaticAdmissionEnabled', false],
            ['automaticAdmissionEnabled', 1],
            ['joinedAt', '2000-01-01'],
            ['plannedAt', 1],
            ['membershipType', 'passive'],
            ['accountAction', 'link_existing'],
            ['plannedNcUserId', 'another.user'],
        ];
    }

    public function testMalformedPlanJson(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' =>
                    static function (Application $a): void {
                        $a->setAdmissionPlan('{invalid');
                    },
            ],
            ['db', 'applications', 'numbers']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $this->expectException(\JsonException::class);

        $f['service']->reserve(7);
    }

    public function testGenerationFailure(): void {

        $f = $this->createFixture(
            ['generationFails' => true],
            ['db', 'applications', 'numbers']
        );

        $this->expectRollback($f);

        $f['numbers']->expects(self::once())
            ->method('generateWithinTransaction')
            ->willThrowException(
                new RuntimeException('Generation failed')
            );

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Generation failed');

        $f['service']->reserve(7);
    }

    public function testApplicationUpdateFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $this->expectRollback($f);

        $f['numbers']->expects(self::once())
            ->method('generateWithinTransaction');

        $f['applications']->expects(self::once())
            ->method('update')
            ->willThrowException(
                new RuntimeException('Update failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Update failed');

        $f['service']->reserve(7);
    }

    public static function invalidNumbers(): array {
        return [
            'Empty' => [''],
            'Zero' => ['YEAR-0000'],
            'Wrong year' => ['1900-0001'],
            'Too short' => ['YEAR-001'],
            'Negative' => ['YEAR--001'],
            'Letters' => ['YEAR-ABCD'],
            'Decimal' => ['YEAR-0001.5'],
            'Leading whitespace' => [' YEAR-0001'],
            'Trailing whitespace' => ['YEAR-0001 '],
            'Noncanonical padding' => ['YEAR-00001'],
            'Overflow' => ['YEAR-9999999999999999999'],
            'Too long' => ['YEAR-99999999999999999999'],
        ];
    }

    #[DataProvider('invalidNumbers')]
    public function testInvalidReservedNumber(
        string $number
    ): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $number = str_replace(
            'YEAR',
            substr($f['joinedAt'], 0, 4),
            $number
        );

        $f['application']->setMemberNumber($number);
        $f['application']->setIntegrationStep(
            'number_reserved'
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    #[DataProvider('invalidNumbers')]
    public function testInvalidGeneratedNumber(
        string $number
    ): void {

        $f = $this->createFixture(
            ['generationFails' => true],
            ['db', 'applications', 'numbers']
        );

        $number = str_replace(
            'YEAR',
            substr($f['joinedAt'], 0, 4),
            $number
        );

        $this->expectRollback($f);

        $f['numbers']->expects(self::once())
            ->method('generateWithinTransaction')
            ->willReturn($number);

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    public function testMissingReservedNumber(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $f['application']->setIntegrationStep(
            'number_reserved'
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    #[DataProvider('validNumberSuffixes')]
    public function testValidReservedNumber(
        string $suffix
    ): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $number = substr($f['joinedAt'], 0, 4)
            . '-' . $suffix;

        $f['application']->setMemberNumber($number);
        $f['application']->setIntegrationStep(
            'number_reserved'
        );

        $this->expectNoReservation($f);

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(
            $number,
            $f['service']->reserve(7)
        );
    }

    public static function validNumberSuffixes(): array {
        return [
            ['0001'],
            ['0042'],
            ['9999'],
            ['10000'],
            [(string) PHP_INT_MAX],
        ];
    }

    #[DataProvider('invalidChronology')]
    public function testInvalidChronology(
        string $field,
        string $reference,
        int $offset
    ): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $a = $f['application'];

        $a->{'set' . $field}(
            $a->{'get' . $reference}() + $offset
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $this->expectException(DomainException::class);

        $f['service']->reserve(7);
    }

    public static function invalidChronology(): array {
        return [
            ['VerifiedAt', 'CreatedAt', -1],
            ['VotingStartedAt', 'VerifiedAt', -1],
            ['DecidedAt', 'VotingStartedAt', -1],
            ['ProcessingStartedAt', 'DecidedAt', -1],
        ];
    }

    public function testApplicationLockFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->willThrowException(
                new RuntimeException('Lock failed')
            );

        $f['applications']->expects(self::never())
            ->method('find');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lock failed');

        $f['service']->reserve(7);
    }

    public function testApplicationFetchFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers', 'result']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $f['result']->expects(self::once())
            ->method('fetchOne')
            ->willThrowException(
                new RuntimeException('Fetch failed')
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['applications']->expects(self::never())
            ->method('find');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Fetch failed');

        $f['service']->reserve(7);
    }

    public function testApplicationLookupFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'numbers', 'result']
        );

        $this->expectRollback($f);
        $this->expectNoReservation($f);

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['applications']->expects(self::once())
            ->method('find')
            ->willThrowException(
                new RuntimeException('Lookup failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lookup failed');

        $f['service']->reserve(7);
    }
}

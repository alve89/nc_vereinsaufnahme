<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use LogicException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCA\Vereinsaufnahme\Service\AccountProvisioningService;
use OCA\Vereinsaufnahme\Service\AdmissionCompletionService;
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\AdmissionCheckpointGuard;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AdmissionCompletionServiceTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'updates' => 0,
            'notified' => [],
            'logs' => [],
            'stored' => null,
        ];

        $now = time();

        $joinedAt = (
            new \DateTimeImmutable('@' . ($now - 60))
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        $number = substr($joinedAt, 0, 4) . '-0001';

        $a = new Application();
        $a->setId(7);
        $a->setStatus(Application::STATUS_PROCESSING);
        $a->setFirstName('Peter');
        $a->setLastName('Meier');
        $a->setEmail('peter@example.org');
        $a->setMembershipType('active');
        $a->setCreatedAt($now - 300);
        $a->setVerifiedAt($now - 240);
        $a->setVotingStartedAt($now - 180);
        $a->setDecidedAt($now - 60);
        $a->setProcessingStartedAt($now - 30);
        $a->setProcessingAttempts(1);
        $a->setIntegrationStep('invitation_sent');
        $a->setMemberId(42);
        $a->setAssignmentId(81);
        $a->setNcUserId('peter.meier');
        $a->setJoinedAt($joinedAt);
        $a->setMemberNumber($number);
        $a->setAccountAction('create_new');
        $a->setPlannedNcUserId('peter.meier');
        $a->setEligibleVoters(json_encode(['board1', 'board2', 'board3']));

        $a->setAdmissionPlan(json_encode(array_replace([
            'planVersion' => 1,
            'applicationId' => 7,
            'status' => 'approved',
            'automaticAdmissionEnabled' => true,
            'joinedAt' => $joinedAt,
            'plannedAt' => $now - 30,
            'membershipType' => 'active',
            'accountAction' => 'create_new',
            'plannedNcUserId' => 'peter.meier',
            'nextcloudGroup' => 'Gesangstalente',
            'approvals' => ['board1', 'board2'],
            'rejections' => [],
        ], $options['planChanges'] ?? []), JSON_THROW_ON_ERROR));

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($a);
        }

        $world->stored = $a;

        $votes = [];

        foreach (['board1', 'board2'] as $i => $uid) {
            $v = new Vote();
            $v->setId($i + 1);
            $v->setApplicationId(7);
            $v->setVoterUid($uid);
            $v->setDecision('approve');
            $v->setVotedAt($now - 60);
            $votes[] = $v;
        }

        $member = new Member();
        $member->setId(42);
        $member->setMemberType('person');
        $member->setFirstName('Peter');
        $member->setLastName('Meier');
        $member->setEmail('peter@example.org');
        $member->setMemberNumber($number);
        $member->setJoinedAt($joinedAt);
        $member->setNcUserId(
            array_key_exists('memberUid', $options)
                ? $options['memberUid']
                : 'peter.meier'
        );

        $db = $this->createStub(IDBConnection::class);
        $result = $this->createStub(IResult::class);
        $config = $this->createStub(IConfig::class);
        $applications = $this->createStub(ApplicationMapper::class);
        $voteMapper = $this->createStub(VoteMapper::class);
        $members = $this->createStub(MemberService::class);
        $accounts = $this->createStub(AccountProvisioningService::class);
        $configuration = $this->createStub(
            AdmissionConfigurationValidator::class
        );
        $notifications = $this->createStub(NotificationService::class);
        $logger = $this->createStub(LoggerInterface::class);

        $config->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $db->method('inTransaction')
            ->willReturn($options['inTransaction'] ?? false);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $db->method('executeQuery')->willReturn($result);

        $result->method('fetchOne')->willReturn(
            array_key_exists('lockedId', $options) ? $options['lockedId'] : 7
        );

        $applications->method('find')->willReturnCallback(
            static fn () => clone $world->stored
        );

        $applications->method('update')->willReturnCallback(
            static function (Application $app) use ($world, $options) {
                if ($options['updateFails'] ?? false) {
                    throw new RuntimeException('Update failed');
                }

                $world->updates++;
                $world->log[] = 'update';
                $world->stored = clone $app;

                return $app;
            }
        );

        $voteMapper->method('findByApplication')->willReturn($votes);

        $members->method('find')->willReturnCallback(
            static fn () => clone $member
        );

        $accounts->method('validateAccountIdentity')->willReturnCallback(
            function () use ($options) {
                if (isset($options['identityFails'])) {
                    throw $options['identityFails'];
                }

                return $this->createStub(IUser::class);
            }
        );

        $notifications->method('notifyBoard')->willReturnCallback(
            static function (Application $app, string $event) use (
                $world,
                $options
            ): void {
                // Only after the commit.
                self::assertSame('commit', end($world->log));
                $world->log[] = 'notify';
                $world->notified[] = [$app->getId(), $event];

                if ($options['notifyFails'] ?? false) {
                    throw new RuntimeException('notify');
                }
            }
        );

        foreach (['info', 'error'] as $level) {
            $logger->method($level)->willReturnCallback(
                static function ($message, array $context = []) use (
                    $world,
                    $level
                ): void {
                    $world->logs[] = [$level, $message, $context];
                }
            );
        }

        return [
            'service' => new AdmissionCompletionService(
                $db,
                $config,
                $applications,
                new AdmissionCheckpointGuard(
                    $db,
                    $applications,
                    new AdmissionStateValidator(),
                    new AdmissionDecisionValidator($voteMapper),
                    $configuration,
                    $accounts,
                    $members,
                    new AdmissionMemberValidator()
                ),
                $notifications,
                $logger
            ),
            'world' => $world,
        ];
    }

    public function testComplete(): void {

        $f = $this->createFixture();

        $before = time();

        self::assertSame('completed', $f['service']->complete(7));

        $stored = $f['world']->stored;
        self::assertSame(Application::STATUS_COMPLETED, $stored->getStatus());
        self::assertSame('completed', $stored->getIntegrationStep());
        self::assertGreaterThanOrEqual($before, $stored->getCompletedAt());
        self::assertNull($stored->getProcessingError());
        self::assertTrue(AdmissionCompletionService::isCompleted($stored));

        self::assertSame(
            ['beginTransaction', 'update', 'commit', 'notify'],
            $f['world']->log
        );
        self::assertSame(
            [[7, NotificationService::EVENT_COMPLETED]],
            $f['world']->notified
        );
    }

    public function testAuditLogNamesReferenceAndDecision(): void {

        $f = $this->createFixture();

        $f['service']->complete(7);

        [$level, , $context] = $f['world']->logs[0];

        self::assertSame('info', $level);
        self::assertSame(7, $context['applicationId']);
        self::assertSame(42, $context['memberId']);
        self::assertSame(81, $context['assignmentId']);
        self::assertSame(['board1', 'board2'], $context['approvals']);
        self::assertSame([], $context['rejections']);
        self::assertArrayHasKey('decidedAt', $context);
        self::assertStringNotContainsString(
            'peter@example.org',
            json_encode($context)
        );
    }

    public function testRepeatedCompletionNotifiesOnce(): void {

        $f = $this->createFixture();

        $f['service']->complete(7);
        self::assertSame('completed', $f['service']->complete(7));

        self::assertSame(1, $f['world']->updates);
        self::assertCount(1, $f['world']->notified);
        self::assertNotContains('rollBack', $f['world']->log);
    }

    public function testNotificationFailureDoesNotUndoCompletion(): void {

        $f = $this->createFixture(['notifyFails' => true]);

        self::assertSame('completed', $f['service']->complete(7));

        self::assertSame(
            Application::STATUS_COMPLETED,
            $f['world']->stored->getStatus()
        );
        self::assertContains('error', array_column($f['world']->logs, 0));
    }

    public function testUpdateFailureRollsBackWithoutNotice(): void {

        $f = $this->createFixture(['updateFails' => true]);

        try {
            $f['service']->complete(7);
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
        }

        self::assertSame([], $f['world']->notified);
        self::assertSame('rollBack', end($f['world']->log));
    }

    #[DataProvider('invalidStates')]
    public function testInvalidStateIsNotCompleted(array $options): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->complete(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame(0, $f['world']->updates);
        self::assertSame([], $f['world']->notified);
        self::assertContains('rollBack', $f['world']->log);
    }

    public static function invalidStates(): array {
        return [
            'invitation pending' => [['modifyApplication' => static fn (Application $a) =>
                $a->setIntegrationStep('invitation_pending')]],
            'group assigned' => [['modifyApplication' => static fn (Application $a) =>
                $a->setIntegrationStep('group_assigned')]],
            'stopped' => [['modifyApplication' => static fn (Application $a) =>
                $a->setProcessingError('x')]],
            'completed but stopped' => [['modifyApplication' => static function (Application $a) {
                $a->setStatus(Application::STATUS_COMPLETED);
                $a->setIntegrationStep('completed');
                $a->setCompletedAt(5);
                $a->setProcessingError('x');
            }]],
            'completed status only' => [['modifyApplication' => static fn (Application $a) =>
                $a->setStatus(Application::STATUS_COMPLETED)]],
            'no account' => [['modifyApplication' => static fn (Application $a) =>
                $a->setNcUserId(null)]],
            'no assignment' => [['modifyApplication' => static fn (Application $a) =>
                $a->setAssignmentId(null)]],
            'member not linked' => [['memberUid' => null]],
            'identity' => [['identityFails' => new DomainException('x')]],
            'decision mismatch' => [['planChanges' =>
                ['approvals' => ['board1', 'board3']]]],
            'not found' => [['lockedId' => false]],
        ];
    }

    #[DataProvider('rejectedCalls')]
    public function testRejectedCall(
        array $options,
        int $id,
        string $exception
    ): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->complete($id);
            self::fail('Expected exception');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertNotContains('beginTransaction', $f['world']->log);
    }

    public static function rejectedCalls(): array {
        return [
            'disabled' => [['enabled' => 'no'], 7, DomainException::class],
            'invalid id' => [[], 0, DomainException::class],
            'in transaction' => [['inTransaction' => true], 7, LogicException::class],
        ];
    }
}

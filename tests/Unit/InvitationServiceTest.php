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
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\AdmissionCheckpointGuard;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCA\Vereinsaufnahme\Service\InvitationService;
use OCA\Vereinsaufnahme\Service\MailService;
use OCA\Vereinsaufnahme\Service\PasswordSetupService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\App\IAppManager;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class InvitationServiceTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'updates' => [],
            'mails' => [],
            'tokens' => 0,
            'stored' => null,
            'logs' => [],
            'accessChecks' => [],
        ];

        $now = time();

        $joinedAt = (
            new \DateTimeImmutable('@' . ($now - 60))
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        $number = substr($joinedAt, 0, 4) . '-0001';
        $action = $options['accountAction'] ?? 'create_new';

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
        $a->setIntegrationStep($options['step'] ?? 'group_assigned');
        $a->setProcessingError($options['error'] ?? null);
        $a->setMemberId(42);
        $a->setAssignmentId(81);
        $a->setNcUserId('peter.meier');
        $a->setJoinedAt($joinedAt);
        $a->setMemberNumber($number);
        $a->setAccountAction($action);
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
            'accountAction' => $action,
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
        $passwords = $this->createStub(PasswordSetupService::class);
        $mail = $this->createStub(MailService::class);
        $urls = $this->createStub(IURLGenerator::class);
        $logger = $this->createStub(LoggerInterface::class);

        $config->method('getAppValue')->willReturnCallback(
            static fn ($app, $key, $default = '') => match ([$app, $key]) {
                ['vereinsaufnahme', 'automatic_admission_enabled'] =>
                    $options['enabled'] ?? 'yes',
                ['vereinsbuchhaltung', 'self_service_enabled'] =>
                    $options['selfService'] ?? '1',
                default => $default,
            }
        );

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
                if (
                    ($options['finalUpdateFails'] ?? false) &&
                    $app->getIntegrationStep() === 'invitation_sent'
                ) {
                    throw new RuntimeException('Update failed');
                }

                $world->updates[] = [
                    $app->getIntegrationStep(),
                    $app->getProcessingError(),
                ];
                $world->log[] = 'update:' . $app->getIntegrationStep();
                $world->stored = clone $app;

                return $app;
            }
        );

        $voteMapper->method('findByApplication')->willReturn($votes);

        $members->method('find')->willReturnCallback(
            static fn () => clone $member
        );

        $accounts->method('validateAccountIdentity')->willReturnCallback(
            function () use ($world, $options) {
                $world->log[] = 'identity';

                if (isset($options['identityFails'])) {
                    throw $options['identityFails'];
                }

                return $this->createStub(IUser::class);
            }
        );

        // Running admissions persist the intent before a link or mail
        // exists; completed admissions keep their state.
        $expectedStep = static fn () =>
            $world->stored->getStatus() === Application::STATUS_COMPLETED
                ? 'completed'
                : 'invitation_pending';

        $passwords->method('createToken')->willReturnCallback(
            static function (int $id) use ($world, $options, $expectedStep) {
                self::assertSame(7, $id);
                self::assertSame(
                    $expectedStep(),
                    $world->stored->getIntegrationStep()
                );
                $world->tokens++;
                $world->log[] = 'token';

                if (isset($options['tokenFails'])) {
                    throw $options['tokenFails'];
                }

                return 'raw' . $world->tokens;
            }
        );

        $mail->method('sendInvitationMail')->willReturnCallback(
            static function (...$args) use ($world, $options, $expectedStep): void {
                self::assertSame(
                    $expectedStep(),
                    $world->stored->getIntegrationStep()
                );
                $world->log[] = 'mail';

                if (isset($options['mailFails'])) {
                    throw $options['mailFails'];
                }

                if (isset($options['concurrentStep'])) {
                    $world->stored->setIntegrationStep(
                        $options['concurrentStep']
                    );
                }

                $world->mails[] = array_slice($args, 1);
            }
        );

        $urls->method('linkToRouteAbsolute')->willReturnCallback(
            static fn ($route, $params = []) =>
                'https://cloud/' . $route
                . ($params ? '?' . http_build_query($params) : '')
        );

        $userManager = $this->createStub(IUserManager::class);
        $userManager->method('get')->willReturnCallback(
            function (string $uid) use ($options): ?IUser {
                if ($options['userMissing'] ?? false) {
                    return null;
                }

                $user = $this->createStub(IUser::class);
                $user->method('getUID')->willReturn($uid);

                return $user;
            }
        );

        $appManager = $this->createStub(IAppManager::class);
        $appManager->method('isEnabledForUser')->willReturnCallback(
            static function (string $app, IUser $user) use ($world, $options): bool {
                $world->accessChecks[] = [$app, $user->getUID()];

                return $options['bookkeepingAccess'] ?? true;
            }
        );

        $logger->method('info')->willReturnCallback(
            static function ($message, array $context = []) use ($world): void {
                $world->logs[] = $context;
            }
        );

        return [
            'service' => new InvitationService(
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
                $passwords,
                $mail,
                $urls,
                $logger,
                $appManager,
                $userManager
            ),
            'world' => $world,
        ];
    }

    // ----- send -----

    public function testSendInvitationToNewAccount(): void {

        $f = $this->createFixture();

        self::assertSame('invitation_sent', $f['service']->send(7));

        self::assertSame(
            [[
                'peter.meier',
                'https://cloud/vereinsaufnahme.password_setup.show?token=raw1',
                'https://cloud/core.login.showLoginForm',
                'https://cloud/vereinsbuchhaltung.page.index',
            ]],
            $f['world']->mails
        );
        self::assertSame(
            ['beginTransaction', 'identity', 'update:invitation_pending',
                'commit', 'token', 'mail', 'beginTransaction',
                'update:invitation_sent', 'commit'],
            $f['world']->log
        );
        self::assertSame(
            'invitation_sent',
            $f['world']->stored->getIntegrationStep()
        );
        self::assertSame(
            Application::STATUS_PROCESSING,
            $f['world']->stored->getStatus()
        );
    }

    public function testExistingAccountGetsWelcomeWithoutLink(): void {

        $f = $this->createFixture(['accountAction' => 'link_existing']);

        $f['service']->send(7);

        self::assertSame(0, $f['world']->tokens);
        self::assertNull($f['world']->mails[0][1]);
    }

    public function testNoSelfServiceLinkWhenDisabled(): void {

        $f = $this->createFixture(['selfService' => '0']);

        $f['service']->send(7);

        self::assertNull($f['world']->mails[0][3]);
        self::assertSame([], $f['world']->accessChecks);
    }

    public function testSelfServiceLinkWhenMemberMayOpenBookkeeping(): void {

        $f = $this->createFixture();

        $f['service']->send(7);

        self::assertSame('https://cloud/vereinsbuchhaltung.page.index', $f['world']->mails[0][3]);
        self::assertSame([['vereinsbuchhaltung', 'peter.meier']], $f['world']->accessChecks);
        self::assertSame('invitation_sent', $f['world']->stored->getIntegrationStep());
    }

    #[DataProvider('noBookkeepingAccess')]
    public function testNoSelfServiceLinkWithoutBookkeepingAccess(array $options): void {

        $f = $this->createFixture($options);

        $f['service']->send(7);

        // Invitation still goes out, only without the dead link.
        self::assertCount(1, $f['world']->mails);
        self::assertNull($f['world']->mails[0][3]);
        self::assertSame('invitation_sent', $f['world']->stored->getIntegrationStep());
        self::assertContains(['app' => 'vereinsaufnahme', 'applicationId' => 7], $f['world']->logs);
    }

    public static function noBookkeepingAccess(): array {
        return [
            'group not allowed' => [['bookkeepingAccess' => false]],
            'account not found' => [['userMissing' => true]],
        ];
    }

    #[DataProvider('resendAccess')]
    public function testResendChecksBookkeepingAccessAgain(bool $access, ?string $link): void {

        // E.g. access granted after the first invitation: resend adds the link.
        $f = $this->createFixture(['step' => 'invitation_sent', 'bookkeepingAccess' => $access]);

        $f['service']->resend(7, 'admin.user');

        self::assertSame($link, $f['world']->mails[0][3]);
        self::assertSame([['vereinsbuchhaltung', 'peter.meier']], $f['world']->accessChecks);
    }

    public static function resendAccess(): array {
        return [
            'with access' => [true, 'https://cloud/vereinsbuchhaltung.page.index'],
            'without access' => [false, null],
        ];
    }

    public function testSentInvitationIsNotSentAgain(): void {

        $f = $this->createFixture();

        $f['service']->send(7);
        self::assertSame('invitation_sent', $f['service']->send(7));

        self::assertCount(1, $f['world']->mails);
        self::assertSame(1, $f['world']->tokens);
        self::assertNotContains('rollBack', $f['world']->log);
    }

    public function testPendingInvitationStopsInsteadOfResending(): void {

        $f = $this->createFixture(['step' => 'invitation_pending']);

        try {
            $f['service']->send(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
            self::assertSame(
                InvitationService::UNCLEAR_DELIVERY,
                $e->getMessage()
            );
        }

        self::assertSame([], $f['world']->mails);
        self::assertSame(0, $f['world']->tokens);
        self::assertSame([], $f['world']->updates);
    }

    #[DataProvider('deliveryFailures')]
    public function testFailedDeliveryLeavesUnclearState(array $options): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->send(7);
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
        }

        self::assertSame(
            'invitation_pending',
            $f['world']->stored->getIntegrationStep()
        );

        // A later automatic run must not send blindly.
        $mails = count($f['world']->mails);

        try {
            $f['service']->send(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
            self::assertSame(
                InvitationService::UNCLEAR_DELIVERY,
                $e->getMessage()
            );
        }

        self::assertCount($mails, $f['world']->mails);
    }

    public static function deliveryFailures(): array {
        return [
            'mail fails' => [['mailFails' => new RuntimeException('smtp')]],
            'token fails' => [['tokenFails' => new RuntimeException('db')]],
            'checkpoint fails' => [['finalUpdateFails' => true]],
        ];
    }

    public function testConcurrentChangeIsNotOverwritten(): void {

        $f = $this->createFixture(['concurrentStep' => 'something_else']);

        try {
            $f['service']->send(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame(
            'something_else',
            $f['world']->stored->getIntegrationStep()
        );
        self::assertSame('rollBack', end($f['world']->log));
    }

    #[DataProvider('invalidSteps')]
    public function testInvalidStepIsRejected(string $step): void {

        $f = $this->createFixture(['step' => $step]);

        $this->expectException(DomainException::class);

        try {
            $f['service']->send(7);
        } finally {
            self::assertSame([], $f['world']->mails);
            self::assertSame([], $f['world']->updates);
        }
    }

    public static function invalidSteps(): array {
        return [['member_linked'], ['account_ready'], ['x']];
    }

    #[DataProvider('invalidStates')]
    public function testInvalidStateSendsNothing(array $options): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->send(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame([], $f['world']->mails);
        self::assertSame([], $f['world']->updates);
        self::assertContains('rollBack', $f['world']->log);
    }

    public static function invalidStates(): array {
        return [
            'stopped' => [['error' => 'x']],
            'completed' => [['modifyApplication' => static fn (Application $a) =>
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
            $f['service']->send($id);
            self::fail('Expected exception');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame([], $f['world']->mails);
        self::assertNotContains('beginTransaction', $f['world']->log);
    }

    public static function rejectedCalls(): array {
        return [
            'disabled' => [['enabled' => 'no'], 7, DomainException::class],
            'invalid id' => [[], 0, DomainException::class],
            'in transaction' => [['inTransaction' => true], 7, LogicException::class],
        ];
    }

    // ----- resend -----

    #[DataProvider('resendableSteps')]
    public function testResend(string $step): void {

        $f = $this->createFixture(['step' => $step]);

        $f['service']->resend(7, 'admin.user');

        self::assertCount(1, $f['world']->mails);
        self::assertSame(1, $f['world']->tokens);
        self::assertSame(
            'invitation_sent',
            $f['world']->stored->getIntegrationStep()
        );
        self::assertSame('admin.user', $f['world']->logs[0]['actor']);
    }

    public static function resendableSteps(): array {
        return [['invitation_pending'], ['invitation_sent']];
    }

    public function testResendWorksWithoutAutomaticAdmission(): void {

        $f = $this->createFixture([
            'step' => 'invitation_sent',
            'enabled' => 'no',
        ]);

        $f['service']->resend(7, 'admin.user');

        self::assertCount(1, $f['world']->mails);
    }

    public function testResendReleasesUnclearDeliveryStop(): void {

        $f = $this->createFixture([
            'step' => 'invitation_pending',
            'error' => InvitationService::UNCLEAR_DELIVERY,
        ]);

        $f['service']->resend(7, 'admin.user');

        self::assertNull($f['world']->stored->getProcessingError());
        self::assertSame(
            ['invitation_pending', null],
            $f['world']->updates[0]
        );
        self::assertCount(1, $f['world']->mails);
    }

    public function testResendKeepsOtherStops(): void {

        $f = $this->createFixture([
            'step' => 'invitation_sent',
            'error' => 'Anderer Grund.',
        ]);

        try {
            $f['service']->resend(7, 'admin.user');
            self::fail('Expected exception');
        } catch (DomainException $e) {
            self::assertStringContainsString('gestoppt', $e->getMessage());
        }

        self::assertSame([], $f['world']->mails);
        self::assertSame(
            'Anderer Grund.',
            $f['world']->stored->getProcessingError()
        );
    }

    #[DataProvider('notYetInvitable')]
    public function testResendTooEarly(string $step): void {

        $f = $this->createFixture(['step' => $step]);

        try {
            $f['service']->resend(7, 'admin.user');
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame([], $f['world']->mails);
        self::assertSame([], $f['world']->updates);
    }

    public static function notYetInvitable(): array {
        return [['group_assigned'], ['member_linked'], ['validated']];
    }

    private static function complete(Application $a): void {
        $a->setStatus(Application::STATUS_COMPLETED);
        $a->setIntegrationStep('completed');
        $a->setCompletedAt(time() - 10);
    }

    public function testResendAfterCompletionKeepsState(): void {

        $f = $this->createFixture([
            'modifyApplication' => [self::class, 'complete'],
            'enabled' => 'no',
        ]);

        $f['service']->resend(7, 'admin.user');

        self::assertCount(1, $f['world']->mails);
        self::assertSame(1, $f['world']->tokens);
        self::assertSame([], $f['world']->updates);
        self::assertSame(
            Application::STATUS_COMPLETED,
            $f['world']->stored->getStatus()
        );
        self::assertSame('completed', $f['world']->stored->getIntegrationStep());
    }

    public function testResendAfterCompletionFailureKeepsState(): void {

        $f = $this->createFixture([
            'modifyApplication' => [self::class, 'complete'],
            'mailFails' => new RuntimeException('smtp'),
        ]);

        try {
            $f['service']->resend(7, 'admin.user');
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
        }

        self::assertSame([], $f['world']->updates);
        self::assertSame('completed', $f['world']->stored->getIntegrationStep());
    }

    #[DataProvider('invalidCompletedStates')]
    public function testResendAfterCompletionValidates(array $options): void {

        $f = $this->createFixture(array_merge(
            ['modifyApplication' => [self::class, 'complete']],
            $options
        ));

        try {
            $f['service']->resend(7, 'admin.user');
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame([], $f['world']->mails);
    }

    public static function invalidCompletedStates(): array {
        return [
            'member not linked' => [['memberUid' => null]],
            'identity' => [['identityFails' => new DomainException('x')]],
            'stopped' => [['modifyApplication' => static function (Application $a): void {
                self::complete($a);
                $a->setProcessingError('x');
            }]],
        ];
    }

    public function testSendDoesNotTouchCompletedAdmission(): void {

        $f = $this->createFixture([
            'modifyApplication' => [self::class, 'complete'],
        ]);

        $this->expectException(DomainException::class);

        $f['service']->send(7);
    }

    public function testResendFailureKeepsPending(): void {

        $f = $this->createFixture([
            'step' => 'invitation_sent',
            'mailFails' => new RuntimeException('smtp'),
        ]);

        try {
            $f['service']->resend(7, 'admin.user');
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
        }

        self::assertSame(
            'invitation_pending',
            $f['world']->stored->getIntegrationStep()
        );
    }
}

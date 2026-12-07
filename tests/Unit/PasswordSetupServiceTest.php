<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Db\TokenMapper;
use OCA\Vereinsaufnahme\Service\AccountProvisioningService;
use OCA\Vereinsaufnahme\Service\PasswordSetupService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\HintException;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordSetupServiceTest extends TestCase {

    private const RAW = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'inserted' => [],
            'statements' => [],
            'password' => null,
            'enabled' => false,
            'stored' => null,
        ];

        $a = new Application();
        $a->setId(7);
        $a->setStatus(Application::STATUS_PROCESSING);
        $a->setIntegrationStep('group_assigned');
        $a->setAccountAction('create_new');
        $a->setPlannedNcUserId('peter.meier');
        $a->setNcUserId('peter.meier');
        $a->setEmail('peter@example.org');

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($a);
        }

        $world->stored = $a;

        $token = new Token();
        $token->setId(3);
        $token->setApplicationId(7);
        $token->setTokenHash(hash('sha256', self::RAW));
        $token->setPurpose(Token::PURPOSE_PASSWORD_SETUP);
        $token->setCreatedAt(time() - 60);
        $token->setExpiresAt(time() + 3600);

        if (isset($options['modifyToken'])) {
            $options['modifyToken']($token);
        }

        $db = $this->createStub(IDBConnection::class);
        $result = $this->createStub(IResult::class);
        $applications = $this->createStub(ApplicationMapper::class);
        $tokens = $this->createStub(TokenMapper::class);
        $accounts = $this->createStub(AccountProvisioningService::class);
        $events = $this->createStub(IEventDispatcher::class);
        $user = $this->createStub(IUser::class);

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

        $db->method('getQueryBuilder')->willReturnCallback(
            function () use ($world, $options) {
                $state = (object)['set' => null];
                $qb = $this->createStub(IQueryBuilder::class);
                $expr = $this->createStub(IExpressionBuilder::class);

                foreach (['update', 'where', 'andWhere'] as $m) {
                    $qb->method($m)->willReturnSelf();
                }

                $qb->method('set')->willReturnCallback(
                    static function ($column) use ($qb, $state) {
                        $state->set = $column;

                        return $qb;
                    }
                );

                $qb->method('expr')->willReturn($expr);
                $qb->method('createNamedParameter')->willReturn('?');
                $expr->method('eq')->willReturn('x');
                $expr->method('gt')->willReturn('x');
                $expr->method('isNull')->willReturn('x');

                $qb->method('executeStatement')->willReturnCallback(
                    static function () use ($world, $state, $options) {
                        $world->statements[] = $state->set;
                        $world->log[] = 'sql:' . $state->set;

                        return $state->set === 'used_at'
                            ? ($options['useAffected'] ?? 1)
                            : 0;
                    }
                );

                return $qb;
            }
        );

        $applications->method('find')->willReturnCallback(
            static fn () => clone $world->stored
        );

        $tokens->method('findByHash')->willReturnCallback(
            static function (string $hash) use ($token) {
                if ($hash !== $token->getTokenHash()) {
                    throw new DoesNotExistException('none');
                }

                return clone $token;
            }
        );

        $tokens->method('insert')->willReturnCallback(
            static function (Token $t) use ($world) {
                $world->inserted[] = $t;
                $world->log[] = 'insert';

                return $t;
            }
        );

        $accounts->method('validateAccountIdentity')->willReturnCallback(
            static function () use ($world, $options, $user) {
                $world->log[] = 'identity';

                if (isset($options['identityFails'])) {
                    throw $options['identityFails'];
                }

                return $user;
            }
        );

        $user->method('getUID')->willReturn($options['uid'] ?? 'peter.meier');
        $user->method('getLastLogin')->willReturn($options['lastLogin'] ?? 0);

        $user->method('setPassword')->willReturnCallback(
            static function (string $password) use ($world, $options) {
                $world->log[] = 'setPassword';

                if (isset($options['setPasswordFails'])) {
                    throw $options['setPasswordFails'];
                }

                if ($options['setPasswordReturnsFalse'] ?? false) {
                    return false;
                }

                $world->password = $password;

                return true;
            }
        );

        $user->method('setEnabled')->willReturnCallback(
            static function (bool $enabled) use ($world, $options): void {
                $world->log[] = 'setEnabled';

                if (!($options['enableIgnored'] ?? false)) {
                    $world->enabled = $enabled;
                }
            }
        );

        $user->method('isEnabled')->willReturnCallback(
            static fn () => $world->enabled
        );

        $events->method('dispatchTyped')->willReturnCallback(
            static function ($event) use ($world, $options): void {
                self::assertInstanceOf(
                    ValidatePasswordPolicyEvent::class,
                    $event
                );
                $world->log[] = 'policy';

                if (isset($options['policyFails'])) {
                    throw $options['policyFails'];
                }
            }
        );

        return [
            'service' => new PasswordSetupService(
                $db,
                $applications,
                $tokens,
                $accounts,
                $events
            ),
            'world' => $world,
        ];
    }

    // ----- createToken -----

    public function testCreateToken(): void {

        $f = $this->createFixture();

        $raw = $f['service']->createToken(7);

        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $raw);
        self::assertCount(1, $f['world']->inserted);

        $token = $f['world']->inserted[0];
        self::assertSame(hash('sha256', $raw), $token->getTokenHash());
        self::assertSame(Token::PURPOSE_PASSWORD_SETUP, $token->getPurpose());
        self::assertSame(7, $token->getApplicationId());
        self::assertSame(
            PasswordSetupService::LIFETIME,
            $token->getExpiresAt() - $token->getCreatedAt()
        );
        self::assertNull($token->getUsedAt());
        self::assertSame(
            ['beginTransaction', 'identity', 'sql:expires_at', 'insert', 'commit'],
            $f['world']->log
        );
    }

    #[DataProvider('invitationSteps')]
    public function testCreateTokenDuringInvitation(string $step): void {

        $f = $this->createFixture(['modifyApplication' =>
            static fn (Application $a) => $a->setIntegrationStep($step)]);

        self::assertMatchesRegularExpression(
            '/\A[a-f0-9]{64}\z/',
            $f['service']->createToken(7)
        );
    }

    public static function invitationSteps(): array {
        return [['invitation_pending'], ['invitation_sent']];
    }

    public function testLinkWorksAfterCompletion(): void {

        $f = $this->createFixture(['modifyApplication' =>
            static function (Application $a): void {
                $a->setStatus(Application::STATUS_COMPLETED);
                $a->setIntegrationStep('completed');
                $a->setCompletedAt(time() - 10);
            }]);

        self::assertSame('peter.meier', $f['service']->inspect(self::RAW));
        self::assertSame(
            'peter.meier',
            $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort')
        );
        self::assertTrue($f['world']->enabled);
    }

    #[DataProvider('incompleteCompletions')]
    public function testInconsistentCompletionIsRejected(callable $modify): void {

        $f = $this->createFixture(['modifyApplication' => $modify]);

        $this->expectException(DomainException::class);

        $f['service']->inspect(self::RAW);
    }

    public static function incompleteCompletions(): array {
        return [
            'completed without timestamp' => [static function (Application $a): void {
                $a->setStatus(Application::STATUS_COMPLETED);
                $a->setIntegrationStep('completed');
            }],
            'completed but stopped' => [static function (Application $a): void {
                $a->setStatus(Application::STATUS_COMPLETED);
                $a->setIntegrationStep('completed');
                $a->setCompletedAt(5);
                $a->setProcessingError('x');
            }],
            'processing with completed step' => [static fn (Application $a) =>
                $a->setIntegrationStep('completed')],
            'processing with timestamp' => [static fn (Application $a) =>
                $a->setCompletedAt(5)],
        ];
    }

    public function testNewTokensDiffer(): void {

        $f = $this->createFixture();

        self::assertNotSame(
            $f['service']->createToken(7),
            $f['service']->createToken(7)
        );

        // Each new link first invalidates the older ones.
        self::assertSame(
            ['expires_at', 'expires_at'],
            $f['world']->statements
        );
    }

    #[DataProvider('ineligibleApplications')]
    public function testCreateTokenRejected(callable $modify): void {

        $f = $this->createFixture(['modifyApplication' => $modify]);

        try {
            $f['service']->createToken(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame([], $f['world']->inserted);
        self::assertNotContains('commit', $f['world']->log);
        self::assertContains('rollBack', $f['world']->log);
    }

    public static function ineligibleApplications(): array {
        return [
            'existing account' => [static fn (Application $a) =>
                $a->setAccountAction('link_existing')],
            'not yet in group' => [static fn (Application $a) =>
                $a->setIntegrationStep('member_linked')],
            'account pending' => [static fn (Application $a) =>
                $a->setIntegrationStep('account_pending')],
            'stopped' => [static fn (Application $a) =>
                $a->setProcessingError('x')],
            'approved only' => [static fn (Application $a) =>
                $a->setStatus(Application::STATUS_APPROVED)],
            'rejected' => [static fn (Application $a) =>
                $a->setStatus(Application::STATUS_REJECTED)],
            'completed at' => [static fn (Application $a) =>
                $a->setCompletedAt(5)],
            'no account' => [static fn (Application $a) =>
                $a->setNcUserId(null)],
            'other account' => [static fn (Application $a) =>
                $a->setNcUserId('someone')],
        ];
    }

    #[DataProvider('ineligibleUsers')]
    public function testCreateTokenRejectsUsedAccount(array $options): void {

        $f = $this->createFixture($options);

        $this->expectException(DomainException::class);

        $f['service']->createToken(7);
    }

    public static function ineligibleUsers(): array {
        return [
            'logged in before' => [['lastLogin' => 1700000000]],
            'identity mismatch' => [[
                'identityFails' => new DomainException('Konto passt nicht.'),
            ]],
            'other uid' => [['uid' => 'someone']],
        ];
    }

    public function testCreateTokenInvalidCalls(): void {

        $f = $this->createFixture(['lockedId' => false]);

        try {
            $f['service']->createToken(7);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        try {
            $f['service']->createToken(0);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame([], $f['world']->inserted);

        $f = $this->createFixture(['inTransaction' => true]);

        $this->expectException(LogicException::class);

        $f['service']->createToken(7);
    }

    // ----- inspect -----

    public function testInspect(): void {

        $f = $this->createFixture();

        self::assertSame('peter.meier', $f['service']->inspect(self::RAW));
        self::assertNotContains('sql:used_at', $f['world']->log);
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidToken(string $raw, array $options = []): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->inspect($raw);
            self::fail('Expected exception');
        } catch (DomainException $e) {
            self::assertStringContainsString('ungültig', $e->getMessage());
        }

        try {
            $f['service']->setPassword($raw, 'ein-gutes-Passwort');
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertNull($f['world']->password);
        self::assertFalse($f['world']->enabled);
    }

    public static function invalidTokens(): array {
        return [
            'empty' => [''],
            'short' => ['abc'],
            'uppercase' => [strtoupper(self::RAW)],
            'trailing newline' => [self::RAW . "\n"],
            'unknown' => [str_repeat('b', 64)],
            'verification token' => [self::RAW, ['modifyToken' =>
                static fn (Token $t) =>
                    $t->setPurpose(Token::PURPOSE_EMAIL_VERIFICATION)]],
            'used' => [self::RAW, ['modifyToken' =>
                static fn (Token $t) => $t->setUsedAt(time() - 5)]],
            'expired' => [self::RAW, ['modifyToken' =>
                static fn (Token $t) => $t->setExpiresAt(time())]],
            'no application' => [self::RAW, ['modifyToken' =>
                static fn (Token $t) => $t->setApplicationId(0)]],
            'application not eligible' => [self::RAW, ['modifyApplication' =>
                static fn (Application $a) => $a->setProcessingError('x')]],
            'already logged in' => [self::RAW, ['lastLogin' => 5]],
        ];
    }

    // ----- setPassword -----

    public function testSetPassword(): void {

        $f = $this->createFixture();

        self::assertSame(
            'peter.meier',
            $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort')
        );

        self::assertSame('ein-gutes-Passwort', $f['world']->password);
        self::assertTrue($f['world']->enabled);
        self::assertSame(
            ['policy', 'beginTransaction', 'identity', 'sql:used_at',
                'setPassword', 'setEnabled', 'commit'],
            $f['world']->log
        );
    }

    public function testConcurrentUseIsRejected(): void {

        $f = $this->createFixture(['useAffected' => 0]);

        try {
            $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort');
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertNotContains('setPassword', $f['world']->log);
        self::assertContains('rollBack', $f['world']->log);
        self::assertFalse($f['world']->enabled);
    }

    #[DataProvider('rejectedPasswords')]
    public function testRejectedPasswordKeepsLink(
        string $password,
        array $options,
        string $message
    ): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->setPassword(self::RAW, $password);
            self::fail('Expected exception');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }

        self::assertNull($f['world']->password);
        self::assertFalse($f['world']->enabled);
        self::assertNotContains('commit', $f['world']->log);
    }

    public static function rejectedPasswords(): array {
        return [
            'too short' => ['kurz', [], 'mindestens 10'],
            'nine multibyte' => [str_repeat('ä', 9), [], 'mindestens 10'],
            'too long' => [str_repeat('a', 470), [], 'zu lang'],
            'too long in bytes' => [str_repeat('ä', 300), [], 'zu lang'],
            'policy' => ['ein-gutes-Passwort', [
                'policyFails' => new HintException(
                    'policy',
                    'Das Passwort ist zu häufig.'
                ),
            ], 'zu häufig'],
            'policy without hint' => ['ein-gutes-Passwort', [
                'policyFails' => new HintException('', ''),
            ], 'Passwortrichtlinie'],
            'backend policy' => ['ein-gutes-Passwort', [
                'setPasswordFails' => new HintException(
                    'policy',
                    'Enthält den Benutzernamen.'
                ),
            ], 'Benutzernamen'],
        ];
    }

    public function testPolicyRejectionBeforeLock(): void {

        $f = $this->createFixture([
            'policyFails' => new HintException('p', 'Zu einfach.'),
        ]);

        try {
            $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort');
        } catch (InvalidArgumentException $e) {
        }

        self::assertSame(['policy'], $f['world']->log);
    }

    public function testBackendPolicyRejectionRollsBackTokenUse(): void {

        $f = $this->createFixture([
            'setPasswordFails' => new HintException('p', 'Nein.'),
        ]);

        try {
            $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort');
        } catch (InvalidArgumentException $e) {
        }

        self::assertContains('sql:used_at', $f['world']->log);
        self::assertSame('rollBack', end($f['world']->log));
    }

    #[DataProvider('technicalFailures')]
    public function testTechnicalFailureRollsBack(array $options): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort');
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
        }

        self::assertNotContains('commit', $f['world']->log);
        self::assertSame('rollBack', end($f['world']->log));
    }

    public static function technicalFailures(): array {
        return [
            'password not stored' => [['setPasswordReturnsFalse' => true]],
            'backend error' => [[
                'setPasswordFails' => new RuntimeException('db'),
            ]],
            'not enabled' => [['enableIgnored' => true]],
        ];
    }

    public function testSetPasswordInTransactionFails(): void {

        $f = $this->createFixture(['inTransaction' => true]);

        $this->expectException(LogicException::class);

        $f['service']->setPassword(self::RAW, 'ein-gutes-Passwort');
    }
}

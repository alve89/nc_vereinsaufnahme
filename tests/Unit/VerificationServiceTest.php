<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Db\TokenMapper;
use OCA\Vereinsaufnahme\Service\OperationSettingsService;
use OCA\Vereinsaufnahme\Service\VerificationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * E-mail verification link: creation, check and confirmation, which
 * opens the board vote.
 */
final class VerificationServiceTest extends TestCase {

    private const RAW = 'a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0a1b2';

    private static function token(array $set = []): Token {

        $t = new Token();
        $t->setId(3);
        $t->setApplicationId(7);
        $t->setTokenHash(hash('sha256', self::RAW));
        $t->setPurpose($set['purpose'] ?? Token::PURPOSE_EMAIL_VERIFICATION);
        $t->setCreatedAt(time() - 60);
        $t->setExpiresAt($set['expiresAt'] ?? time() + 3600);
        $t->setUsedAt($set['usedAt'] ?? null);

        return $t;
    }

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'inserted' => null,
            'updates' => [],
            'lookups' => 0,
        ];

        $tokens = $this->createStub(TokenMapper::class);

        $tokens->method('findByHash')->willReturnCallback(
            static function (string $hash) use ($options, $world): Token {
                $world->lookups++;

                if ($options['anyHash'] ?? false) {
                    return self::token();
                }

                $token = ($options['expiresNow'] ?? false)
                    ? self::token(['expiresAt' => time()])
                    : ($options['token'] ?? self::token());

                if ($token === null || $token->getTokenHash() !== $hash) {
                    throw new DoesNotExistException('none');
                }

                return $token;
            }
        );

        $tokens->method('insert')->willReturnCallback(
            static function (Token $t) use ($world): Token {
                $world->inserted = $t;

                return $t;
            }
        );

        $application = new Application();
        $application->setId(7);
        $application->setStatus(Application::STATUS_PENDING_VOTE);

        $applications = $this->createStub(ApplicationMapper::class);

        if ($options['findFails'] ?? false) {
            $applications->method('find')->willThrowException(new RuntimeException('db'));
        } else {
            $applications->method('find')->willReturn($application);
        }

        $users = [];

        foreach ($options['board'] ?? ['vorstand.c' => true, 'vorstand.a' => true, 'vorstand.b' => true] as $uid => $enabled) {
            $user = $this->createStub(IUser::class);
            $user->method('getUID')->willReturn($uid);
            $user->method('isEnabled')->willReturn($enabled);
            $users[] = $user;
        }

        $group = $this->createStub(IGroup::class);
        $group->method('getUsers')->willReturn($users);

        $groups = $this->createStub(IGroupManager::class);
        $groups->method('get')->willReturnCallback(
            static fn (string $gid) =>
                $gid === 'Vorstand' && !($options['noBoard'] ?? false) ? $group : null
        );

        $db = $this->createStub(IDBConnection::class);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $db->method('getQueryBuilder')->willReturnCallback(
            function () use ($world, $options) {
                $state = (object)['table' => null, 'set' => [], 'where' => []];
                $qb = $this->createStub(IQueryBuilder::class);
                $expr = $this->createStub(IExpressionBuilder::class);

                $qb->method('update')->willReturnCallback(
                    static function (string $table) use ($qb, $state) {
                        $state->table = $table;

                        return $qb;
                    }
                );

                $qb->method('set')->willReturnCallback(
                    static function (string $column, $value) use ($qb, $state) {
                        $state->set[$column] = $value;

                        return $qb;
                    }
                );

                foreach (['where', 'andWhere'] as $m) {
                    $qb->method($m)->willReturnCallback(
                        static function ($condition) use ($qb, $state) {
                            $state->where[] = $condition;

                            return $qb;
                        }
                    );
                }

                $qb->method('expr')->willReturn($expr);
                $qb->method('createNamedParameter')->willReturnCallback(
                    static fn ($value) => $value
                );
                $expr->method('eq')->willReturnCallback(
                    static fn ($column, $value) => $column . '=' . $value
                );
                $expr->method('gt')->willReturnCallback(
                    static fn ($column, $value) => $column . '>' . $value
                );
                $expr->method('isNull')->willReturnCallback(
                    static fn ($column) => $column . ' IS NULL'
                );

                $qb->method('executeStatement')->willReturnCallback(
                    static function () use ($world, $state, $options) {
                        $world->updates[] = clone $state;
                        $world->log[] = 'update:' . $state->table;

                        return $options['affected'][$state->table] ?? 1;
                    }
                );

                return $qb;
            }
        );

        $operation = $this->createStub(OperationSettingsService::class);
        $operation->method('requiredVotes')->willReturn($options['requiredVotes'] ?? 2);

        return [
            'service' => new VerificationService($tokens, $applications, $db, $groups, $operation),
            'world' => $world,
        ];
    }

    // ----- createToken -----

    public function testCreateToken(): void {

        $f = $this->createFixture();

        $a = new Application();
        $a->setId(7);
        $a->setStatus(Application::STATUS_PENDING_VERIFICATION);

        $raw = $f['service']->createToken($a);
        $t = $f['world']->inserted;

        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $raw);
        self::assertSame(hash('sha256', $raw), $t->getTokenHash());
        self::assertNotSame($raw, $t->getTokenHash());
        self::assertSame(7, $t->getApplicationId());
        self::assertSame(Token::PURPOSE_EMAIL_VERIFICATION, $t->getPurpose());
        self::assertSame(48 * 3600, $t->getExpiresAt() - $t->getCreatedAt());
        self::assertNull($t->getUsedAt());

        self::assertNotSame($raw, $f['service']->createToken($a));
    }

    #[DataProvider('notVerifiable')]
    public function testCreateTokenRejected(?int $id, string $status): void {

        $f = $this->createFixture();

        $a = new Application();

        if ($id !== null) {
            $a->setId($id);
        }

        $a->setStatus($status);

        $this->expectException(RuntimeException::class);

        try {
            $f['service']->createToken($a);
        } finally {
            self::assertNull($f['world']->inserted);
        }
    }

    public static function notVerifiable(): array {
        return [
            'not stored' => [null, Application::STATUS_PENDING_VERIFICATION],
            'already verified' => [7, Application::STATUS_PENDING_VOTE],
            'rejected' => [7, Application::STATUS_REJECTED],
        ];
    }

    // ----- validateToken -----

    public function testValidToken(): void {

        $f = $this->createFixture();

        self::assertSame(3, $f['service']->validateToken(self::RAW)->getId());
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidToken(string $raw, array $options, string $message): void {

        $f = $this->createFixture($options);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        $f['service']->validateToken($raw);
    }

    public static function invalidTokens(): array {
        $raw = self::RAW;

        return [
            'empty' => ['', [], 'Ungültiger Bestätigungslink.'],
            'too short' => [substr($raw, 1), [], 'Ungültiger Bestätigungslink.'],
            'too long' => [$raw . 'a', [], 'Ungültiger Bestätigungslink.'],
            'upper case' => [strtoupper($raw), [], 'Ungültiger Bestätigungslink.'],
            'trailing newline' => [$raw . "\n", [], 'Ungültiger Bestätigungslink.'],
            'not hex' => [str_repeat('g', 64), [], 'Ungültiger Bestätigungslink.'],
            'unknown' => [str_repeat('0', 64), [], 'Ungültiger Bestätigungslink.'],
            'password token' => [$raw, ['token' => self::token(['purpose' => Token::PURPOSE_PASSWORD_SETUP])], 'Ungültiger Bestätigungslink.'],
            'used' => [$raw, ['token' => self::token(['usedAt' => time() - 5])], 'bereits verwendet'],
            'expired' => [$raw, ['token' => self::token(['expiresAt' => time() - 1])], 'abgelaufen'],
            'expires now' => [$raw, ['expiresNow' => true], 'abgelaufen'],
        ];
    }

    #[DataProvider('malformedTokens')]
    public function testMalformedTokenIsNotLookedUp(string $raw): void {

        // Even if a stored token matched, the format is checked first.
        $f = $this->createFixture(['anyHash' => true]);

        try {
            $f['service']->validateToken($raw);
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
            self::assertSame('Ungültiger Bestätigungslink.', $e->getMessage());
            self::assertSame(0, $f['world']->lookups);
        }
    }

    public static function malformedTokens(): array {
        $raw = self::RAW;

        return [
            'empty' => [''],
            'too short' => [substr($raw, 1)],
            'too long' => [$raw . 'a'],
            'upper case' => [strtoupper($raw)],
            'trailing newline' => [$raw . "
"],
            'leading text' => ['x' . $raw],
            'not hex' => [str_repeat('g', 64)],
        ];
    }

    public function testWellFormedTokenIsLookedUpOnce(): void {

        $f = $this->createFixture();

        $f['service']->validateToken(self::RAW);

        self::assertSame(1, $f['world']->lookups);
    }

    // ----- confirm -----

    public function testConfirmOpensVote(): void {

        $f = $this->createFixture();

        $before = time();
        $application = $f['service']->confirm(self::RAW);

        self::assertSame(7, $application->getId());
        self::assertSame(
            ['beginTransaction', 'update:va_tokens', 'update:va_applications', 'commit'],
            $f['world']->log
        );

        [$token, $app] = $f['world']->updates;

        // The token is used only once and only while valid.
        self::assertGreaterThanOrEqual($before, $token->set['used_at']);
        self::assertContains('id=3', $token->where);
        self::assertContains('used_at IS NULL', $token->where);
        self::assertContains('expires_at>' . $token->set['used_at'], $token->where);

        // Only a pending verification is opened for the vote.
        self::assertSame(Application::STATUS_PENDING_VOTE, $app->set['status']);
        self::assertSame('["vorstand.a","vorstand.b","vorstand.c"]', $app->set['eligible_voters']);
        self::assertSame(2, $app->set['required_votes']);
        self::assertSame($app->set['verified_at'], $app->set['voting_started_at']);
        self::assertContains('id=7', $app->where);
        self::assertContains('status=' . Application::STATUS_PENDING_VERIFICATION, $app->where);
    }

    #[DataProvider('invalidBoards')]
    public function testConfirmNeedsBoardThatFitsTheRequiredVotes(array $options): void {

        $f = $this->createFixture($options);

        $this->expectException(RuntimeException::class);

        try {
            $f['service']->confirm(self::RAW);
        } finally {
            // Checked before anything is changed.
            self::assertSame([], $f['world']->log);
        }
    }

    public static function invalidBoards(): array {
        return [
            'no board group' => [['noBoard' => true]],
            'two members' => [['board' => ['a' => true, 'b' => true], 'requiredVotes' => 2]],
            'one disabled' => [['board' => ['a' => true, 'b' => true, 'c' => false]]],
            'no majority' => [['board' => ['a' => true, 'b' => true, 'c' => true, 'd' => true], 'requiredVotes' => 2]],
            'more than the board' => [['board' => ['a' => true, 'b' => true, 'c' => true], 'requiredVotes' => 4]],
        ];
    }

    #[DataProvider('validBoards')]
    public function testLargerBoardFreezesVotersAndNumber(array $board, int $required): void {

        $f = $this->createFixture(['board' => $board, 'requiredVotes' => $required]);

        $f['service']->confirm(self::RAW);

        $app = $f['world']->updates[1];
        self::assertSame(json_encode(array_keys($board)), $app->set['eligible_voters']);
        self::assertSame($required, $app->set['required_votes']);
    }

    public static function validBoards(): array {
        $five = ['a' => true, 'b' => true, 'c' => true, 'd' => true, 'e' => true];

        return [
            'three, all' => [['a' => true, 'b' => true, 'c' => true], 3],
            'four, three' => [['a' => true, 'b' => true, 'c' => true, 'd' => true], 3],
            'five, smallest majority' => [$five, 3],
            'five, all' => [$five, 5],
        ];
    }

    public function testDisabledMemberIsNotEligible(): void {

        $f = $this->createFixture(['board' => ['a' => true, 'x' => false, 'b' => true, 'c' => true]]);

        $f['service']->confirm(self::RAW);

        self::assertSame('["a","b","c"]', $f['world']->updates[1]->set['eligible_voters']);
    }

    public function testInvalidTokenChangesNothing(): void {

        $f = $this->createFixture(['token' => self::token(['usedAt' => 1])]);

        try {
            $f['service']->confirm(self::RAW);
            self::fail('Expected exception');
        } catch (RuntimeException) {
            self::assertSame([], $f['world']->log);
        }
    }

    #[DataProvider('concurrentChanges')]
    public function testConcurrentUseIsRolledBack(array $options, string $message, array $log): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->confirm(self::RAW);
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($log, $f['world']->log);
        }
    }

    public static function concurrentChanges(): array {
        return [
            'token used meanwhile' => [
                ['affected' => ['va_tokens' => 0]],
                'nicht mehr gültig',
                ['beginTransaction', 'update:va_tokens', 'rollBack'],
            ],
            'application changed meanwhile' => [
                ['affected' => ['va_applications' => 0]],
                'nicht mehr bestätigt',
                ['beginTransaction', 'update:va_tokens', 'update:va_applications', 'rollBack'],
            ],
            'load fails' => [
                ['findFails' => true],
                'db',
                ['beginTransaction', 'update:va_tokens', 'update:va_applications', 'rollBack'],
            ],
        ];
    }
}

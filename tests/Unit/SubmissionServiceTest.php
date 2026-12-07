<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use InvalidArgumentException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Db\TokenMapper;
use OCA\Vereinsaufnahme\Service\ApplicationService;
use OCA\Vereinsaufnahme\Service\CountryService;
use OCA\Vereinsaufnahme\Service\MailService;
use OCA\Vereinsaufnahme\Service\SubmissionService;
use OCA\Vereinsaufnahme\Service\VerificationService;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Submission of the public form: one pending application per e-mail
 * address, verification mail only after the commit.
 */
final class SubmissionServiceTest extends TestCase {

    private const RAW = 'f00df00df00df00df00df00df00df00df00df00df00df00df00df00df00df00d';

    private static function formData(array $changes = []): array {

        return array_merge([
            'firstName' => 'Peter',
            'lastName' => 'Meier',
            'street' => 'Hauptstraße 1',
            'postalCode' => '12345',
            'city' => 'Musterstadt',
            'country' => 'DE',
            'email' => 'Peter.Meier@example.org',
            'membershipType' => Application::MEMBERSHIP_ACTIVE,
            'bindingApplication' => '1',
            'acceptStatutes' => '1',
            'acceptContributionRules' => '1',
            'acknowledgePrivacy' => '1',
        ], $changes);
    }

    private static function existing(string $status): Application {

        $a = new Application();
        $a->setId(5);
        $a->setStatus($status);
        $a->setEmail('peter.meier@example.org');

        return $a;
    }

    private static function verificationToken(array $set = []): Token {

        $t = new Token();
        $t->setId(1);
        $t->setApplicationId(5);
        $t->setPurpose($set['purpose'] ?? Token::PURPOSE_EMAIL_VERIFICATION);
        $t->setExpiresAt($set['expiresAt'] ?? time() + 3600);
        $t->setUsedAt($set['usedAt'] ?? null);

        return $t;
    }

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'lockHash' => null,
            'mail' => null,
            'tokenUpdates' => [],
            'logs' => [],
        ];

        $db = $this->createStub(IDBConnection::class);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $db->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use ($world): int {
                self::assertStringContainsString('va_submission_locks', $sql);
                $world->lockHash = $params[0];
                $world->log[] = 'lock';

                return 1;
            }
        );

        $db->method('getQueryBuilder')->willReturnCallback(
            function () use ($world) {
                $qb = $this->createStub(IQueryBuilder::class);
                $expr = $this->createStub(IExpressionBuilder::class);
                $state = (object)['param' => null];

                $qb->method('delete')->willReturnCallback(
                    static function (string $table) use ($qb): IQueryBuilder {
                        self::assertSame('va_submission_locks', $table);

                        return $qb;
                    }
                );
                $qb->method('where')->willReturnSelf();
                $qb->method('expr')->willReturn($expr);
                $qb->method('createNamedParameter')->willReturnCallback(
                    static function ($value) use ($state) {
                        $state->param = $value;

                        return '?';
                    }
                );
                $expr->method('eq')->willReturn('x');
                $qb->method('executeStatement')->willReturnCallback(
                    static function () use ($world, $state): int {
                        $world->log[] = 'unlock:' . ($state->param === $world->lockHash ? 'same' : 'other');

                        return 1;
                    }
                );

                return $qb;
            }
        );

        // Real validation, recorded creation.
        $applicationService = new class (
            $this->createStub(ApplicationMapper::class),
            new CountryService(),
            $this->createStub(\OCP\IConfig::class),
            $world,
            $options
        ) extends ApplicationService {
            public function __construct(
                ApplicationMapper $mapper,
                CountryService $countries,
                \OCP\IConfig $config,
                private object $world,
                private array $options
            ) {
                parent::__construct($mapper, $countries, $config);
            }

            public function create(array $data): Application {
                if ($this->options['createFails'] ?? false) {
                    throw new RuntimeException('insert failed');
                }

                $this->world->log[] = 'create:' . $data['email'];

                $a = new Application();
                $a->setId(7);
                $a->setStatus(Application::STATUS_PENDING_VERIFICATION);
                $a->setEmail($data['email']);

                return $a;
            }
        };

        $applications = $this->createStub(ApplicationMapper::class);
        $applications->method('findByEmail')->willReturnCallback(
            static function (string $email) use ($world, $options): array {
                $world->log[] = 'find:' . $email;

                return $options['existing'] ?? [];
            }
        );

        $verification = $this->createStub(VerificationService::class);
        $verification->method('createToken')->willReturnCallback(
            static function (Application $a) use ($world): string {
                $world->log[] = 'token:' . $a->getId();

                return self::RAW;
            }
        );

        $tokens = $this->createStub(TokenMapper::class);
        $tokens->method('findByApplication')->willReturnCallback(
            static fn () => ($options['expiresNow'] ?? false)
                ? [self::verificationToken(['expiresAt' => time()])]
                : ($options['tokens'] ?? [])
        );
        $tokens->method('findByHash')->willReturnCallback(
            static function (string $hash): Token {
                self::assertSame(hash('sha256', self::RAW), $hash);

                return self::verificationToken();
            }
        );
        $tokens->method('update')->willReturnCallback(
            static function (Token $t) use ($world): Token {
                $world->tokenUpdates[] = $t;

                return $t;
            }
        );

        $mail = $this->createStub(MailService::class);
        $mail->method('sendVerificationMail')->willReturnCallback(
            static function (Application $a, string $url) use ($world, $options): void {
                $world->log[] = 'mail';
                $world->mail = [$a->getId(), $url];

                if ($options['mailFails'] ?? false) {
                    throw new RuntimeException('SMTP peter.meier@example.org');
                }
            }
        );

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRouteAbsolute')->willReturnCallback(
            static fn (string $route, array $params) =>
                'https://cloud.example/' . $route . '/' . $params['token']
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->logs[] = [$message, $context];
            }
        );

        return [
            'service' => new SubmissionService(
                $db,
                $applicationService,
                $applications,
                $verification,
                $tokens,
                $mail,
                $urls,
                $logger
            ),
            'world' => $world,
        ];
    }

    public function testNewApplicationIsStoredAndMailedAfterCommit(): void {

        $f = $this->createFixture();

        $f['service']->submit(self::formData());

        self::assertSame(
            [
                'beginTransaction',
                'lock',
                'find:peter.meier@example.org',
                'create:peter.meier@example.org',
                'token:7',
                'unlock:same',
                'commit',
                'mail',
            ],
            $f['world']->log
        );

        // The lock key does not contain the address itself.
        self::assertSame(hash('sha256', 'peter.meier@example.org'), $f['world']->lockHash);
        self::assertSame(
            [7, 'https://cloud.example/vereinsaufnahme.verification.show/' . self::RAW],
            $f['world']->mail
        );
    }

    public function testInvalidDataStartsNoTransaction(): void {

        $f = $this->createFixture();

        try {
            $f['service']->submit(self::formData(['email' => 'kaputt']));
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::assertSame([], $f['world']->log);
        }
    }

    #[DataProvider('blockingApplications')]
    public function testExistingApplicationBlocksSilently(array $options): void {

        $f = $this->createFixture($options);

        $f['service']->submit(self::formData());

        self::assertSame(
            ['beginTransaction', 'lock', 'find:peter.meier@example.org', 'unlock:same', 'commit'],
            $f['world']->log
        );
        self::assertNull($f['world']->mail);
    }

    public static function blockingApplications(): array {

        $cases = [];

        foreach ([
            Application::STATUS_PENDING_VOTE,
            Application::STATUS_APPROVED,
            Application::STATUS_PROCESSING,
            Application::STATUS_COMPLETED,
            'unknown',
        ] as $status) {
            $cases[$status] = [['existing' => [self::existing($status)]]];
        }

        $cases['open verification link'] = [[
            'existing' => [self::existing(Application::STATUS_PENDING_VERIFICATION)],
            'tokens' => [self::verificationToken(['usedAt' => 1]), self::verificationToken()],
        ]];

        $cases['rejected and active'] = [[
            'existing' => [
                self::existing(Application::STATUS_REJECTED),
                self::existing(Application::STATUS_PENDING_VOTE),
            ],
        ]];

        return $cases;
    }

    #[DataProvider('nonBlockingApplications')]
    public function testFinishedOrLapsedApplicationAllowsNewOne(array $options): void {

        $f = $this->createFixture($options);

        $f['service']->submit(self::formData());

        self::assertContains('create:peter.meier@example.org', $f['world']->log);
        self::assertSame('mail', end($f['world']->log));
    }

    public static function nonBlockingApplications(): array {

        $pending = [self::existing(Application::STATUS_PENDING_VERIFICATION)];

        return [
            'rejected' => [['existing' => [self::existing(Application::STATUS_REJECTED)]]],
            'unverified without link' => [['existing' => $pending, 'tokens' => []]],
            'link expired' => [['existing' => $pending, 'tokens' => [self::verificationToken(['expiresAt' => time() - 1])]]],
            'link expires now' => [['existing' => $pending, 'expiresNow' => true]],
            'link used' => [['existing' => $pending, 'tokens' => [self::verificationToken(['usedAt' => time() - 9])]]],
            'only password link' => [['existing' => $pending, 'tokens' => [self::verificationToken(['purpose' => Token::PURPOSE_PASSWORD_SETUP])]]],
        ];
    }

    public function testFailureIsRolledBackWithoutMail(): void {

        $f = $this->createFixture(['createFails' => true]);

        try {
            $f['service']->submit(self::formData());
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
            self::assertSame('insert failed', $e->getMessage());
            self::assertSame('rollBack', end($f['world']->log));
            self::assertNotContains('commit', $f['world']->log);
            self::assertNull($f['world']->mail);
        }
    }

    public function testFailedMailInvalidatesLink(): void {

        $f = $this->createFixture(['mailFails' => true]);

        $before = time();

        try {
            $f['service']->submit(self::formData());
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
            self::assertSame('Die Bestätigungsmail konnte nicht versendet werden.', $e->getMessage());
        }

        // The application stays, but a new submission is possible again.
        self::assertContains('commit', $f['world']->log);
        self::assertCount(1, $f['world']->tokenUpdates);
        self::assertGreaterThanOrEqual($before, $f['world']->tokenUpdates[0]->getExpiresAt());
        self::assertLessThanOrEqual(time(), $f['world']->tokenUpdates[0]->getExpiresAt());

        // No personal data in the log.
        self::assertSame(7, $f['world']->logs[0][1]['applicationId']);
        self::assertStringNotContainsString('example.org', json_encode($f['world']->logs));
    }
}

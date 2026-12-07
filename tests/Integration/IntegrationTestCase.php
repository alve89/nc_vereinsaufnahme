<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Controller\VerificationController;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionLockService;
use OCA\Vereinsaufnahme\Service\ContributionAssignmentService;
use OCA\Vereinsaufnahme\Service\MemberCreationService;
use OCA\Vereinsaufnahme\Service\MemberNumberReservationService;
use OCA\Vereinsaufnahme\Service\SubmissionService;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\VerificationService;
use OCA\Vereinsaufnahme\Service\VotingService;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Real Nextcloud, real database, fictitious people. Every test starts
 * from a clean state: all test applications with their members and
 * accounts are removed before and after it (with the cleanup service the
 * admin settings use).
 */
abstract class IntegrationTestCase extends TestCase {

    public const BOARD = ['vorstand.a', 'vorstand.b', 'vorstand.c'];
    public const ADMIN = 'admin.test';
    public const MEMBER_GROUP = 'Mitglieder';

    /** @var list<string> accounts a test created itself */
    private array $ownAccounts = [];

    protected static function get(string $class): mixed {
        return \OC::$server->get($class);
    }

    public static function setUpBeforeClass(): void {
        self::configure();
    }

    protected function setUp(): void {
        RecordingMailer::reset();
        self::configure();
        $this->cleanup();
    }

    protected function tearDown(): void {
        self::loginAs(null);
        RecordingMailer::reset();
        self::configure();
        $this->cleanup();

        foreach ($this->ownAccounts as $uid) {
            self::get(IUserManager::class)->get($uid)?->delete();
        }
    }

    /** An account outside the admission (removed after the test). */
    protected function createAccount(string $uid, string $email): \OCP\IUser {

        $this->ownAccounts[] = $uid;

        $user = self::get(IUserManager::class)->createUser($uid, 'Integration-' . bin2hex(random_bytes(8)));
        self::assertNotFalse($user);
        $user->setSystemEMailAddress($email);

        return $user;
    }

    /** Removed after the test even if the admission does not. */
    protected function forget(string $uid): void {
        $this->ownAccounts[] = $uid;
    }

    /** The first four steps, as the processor runs them. */
    protected function runUpToAssignment(int $id): void {
        self::get(AdmissionLockService::class)->claim($id);
        self::get(MemberNumberReservationService::class)->reserve($id);
        self::get(MemberCreationService::class)->create($id);
        self::get(ContributionAssignmentService::class)->create($id);

        self::assertSame('assignment_created', self::application($id)->getIntegrationStep());
    }

    /**
     * Staging configuration for an admission: test mode (so every
     * application can be cleaned up), automatic admission, two
     * contribution groups, target group "Mitglieder".
     */
    public static function configure(): void {

        $config = self::get(IConfig::class);
        $groups = self::get(ContributionGroupService::class);

        $ids = [];

        foreach (['IT Aktiv' => 'active', 'IT Passiv' => 'passive'] as $name => $type) {
            foreach ($groups->findAll() as $group) {
                if ($group->getName() === $name) {
                    $ids[$type] = $group->getId();
                }
            }

            $ids[$type] ??= $groups->create($name, 500, 1000, [1, 3, 6, 12], 12, true)->getId();
        }

        $values = [
            'test_mode' => 'yes',
            'required_votes' => '2',
            'automatic_admission_enabled' => 'yes',
            'board_notifications_enabled' => 'yes',
            'board_email_enabled' => 'yes',
            'nextcloud_default_group' => self::MEMBER_GROUP,
            'nextcloud_allowed_groups' => json_encode([self::MEMBER_GROUP]),
            'nextcloud_group_mappings' => '{}',
            'contribution_group_active' => (string)$ids['active'],
            'contribution_group_passive' => (string)$ids['passive'],
        ];

        foreach ($values as $key => $value) {
            $config->setAppValue('vereinsaufnahme', $key, $value);
        }

        $groupManager = \OC::$server->get(\OCP\IGroupManager::class);

        if (!$groupManager->groupExists(self::MEMBER_GROUP)) {
            $groupManager->createGroup(self::MEMBER_GROUP);
        }
    }

    protected static function setAutomatic(bool $enabled): void {
        self::get(IConfig::class)->setAppValue(
            'vereinsaufnahme',
            'automatic_admission_enabled',
            $enabled ? 'yes' : 'no'
        );
    }

    protected static function loginAs(?string $uid): void {

        $session = self::get(IUserSession::class);

        if ($uid === null) {
            $session->setUser(null);
            return;
        }

        $user = self::get(IUserManager::class)->get($uid);
        self::assertNotNull($user, $uid);
        $session->setUser($user);
    }

    protected static function db(): IDBConnection {
        return self::get(IDBConnection::class);
    }

    protected static function rows(string $sql, array $params = []): array {

        $result = self::db()->executeQuery($sql, $params);
        $rows = $result->fetchAll();
        $result->closeCursor();

        return $rows;
    }

    protected static function newEmail(): string {
        return 'it-' . bin2hex(random_bytes(5)) . '@example.org';
    }

    public static function applicationData(string $email, string $membership = Application::MEMBERSHIP_ACTIVE): array {
        return [
            'firstName' => 'Ina',
            'lastName' => 'Test-' . substr($email, 3, 6),
            'street' => 'Teststraße 1',
            'postalCode' => '12345',
            'city' => 'Musterstadt',
            'country' => 'de',
            'email' => $email,
            'phone' => '',
            'membershipType' => $membership,
            'remarks' => '',
            'bindingApplication' => '1',
            'acceptStatutes' => '1',
            'acceptContributionRules' => '1',
            'acknowledgePrivacy' => '1',
            'mediaConsent' => '',
        ];
    }

    /**
     * Submits like the public form and returns the application id and the
     * token from the verification mail.
     *
     * @return array{id: int, token: string, email: string}
     */
    protected function submit(string $membership = Application::MEMBERSHIP_ACTIVE, ?string $email = null): array {

        $email ??= self::newEmail();

        self::get(SubmissionService::class)->submit(self::applicationData($email, $membership));

        $mails = array_values(array_filter(
            RecordingMailer::to($email),
            static fn (array $mail) => str_contains($mail['body'], '/apps/vereinsaufnahme/verify?token=')
        ));
        self::assertNotEmpty($mails, 'verification mail');
        preg_match('~/apps/vereinsaufnahme/verify\?token=([^\s"&<]+)~', end($mails)['body'], $m);

        return [
            'id' => self::applicationIdFor($email),
            'token' => urldecode($m[1]),
            'email' => $email,
        ];
    }

    protected static function applicationIdFor(string $email): int {

        $rows = self::rows(
            'SELECT id FROM *PREFIX*va_applications WHERE email = ? ORDER BY id DESC',
            [$email]
        );

        self::assertCount(1, $rows, 'applications for ' . $email);

        return (int)$rows[0]['id'];
    }

    /** Like the button on the confirmation page (also informs the board). */
    protected function confirm(string $token): void {
        self::get(VerificationController::class)->confirm($token);
    }

    protected function confirmDirectly(string $token): Application {
        return self::get(VerificationService::class)->confirm($token);
    }

    protected function vote(int $id, string $uid, string $decision): Application {

        self::loginAs($uid);

        try {
            return self::get(VotingService::class)->castVote($id, $decision);
        } finally {
            self::loginAs(null);
        }
    }

    /**
     * Submitted, confirmed and approved by the board majority (two of
     * three); with automatic admission switched off it stays "approved"
     * without being started.
     */
    protected function approvedApplication(bool $startAdmission, ?string $email = null): array {

        $submitted = $this->submit(Application::MEMBERSHIP_ACTIVE, $email);
        $this->confirm($submitted['token']);

        self::setAutomatic($startAdmission);

        $this->vote($submitted['id'], 'vorstand.a', 'approve');
        $this->vote($submitted['id'], 'vorstand.b', 'approve');

        self::setAutomatic(true);

        return $submitted;
    }

    protected static function application(int $id): Application {
        return self::get(ApplicationMapper::class)->find($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function members(string $memberNumber): array {
        return self::rows(
            'SELECT id, member_number, nc_user_id FROM *PREFIX*vbh_members WHERE member_number = ?',
            [$memberNumber]
        );
    }

    protected static function notifications(int $applicationId, string $subject): array {
        return array_column(self::rows(
            'SELECT user FROM *PREFIX*notifications
             WHERE app = ? AND object_id = ? AND subject = ? ORDER BY user',
            ['vereinsaufnahme', (string)$applicationId, $subject]
        ), 'user');
    }

    protected function cleanup(): array {

        self::loginAs(null);

        // A test that failed halfway leaves its admission "running"; the
        // cleanup rightly skips running admissions, so stop them first.
        foreach (self::rows(
            'SELECT id FROM *PREFIX*va_applications
             WHERE status = ? AND processing_error IS NULL AND test_application = 1',
            [Application::STATUS_PROCESSING]
        ) as $row) {
            self::get(AdmissionFailureService::class)->record(
                (int)$row['id'],
                new \RuntimeException('Integrationstest abgebrochen.')
            );
        }

        $result = self::get(TestDataCleanupService::class)->cleanup(self::ADMIN);

        self::assertSame([], $result['skipped'], 'cleanup skipped applications');

        return $result;
    }

    /**
     * Runs worker commands in real parallel PHP processes, all starting
     * at the same moment.
     *
     * @param list<list<string>> $commands
     * @return list<array{exit: int, output: string}>
     */
    protected static function parallel(array $commands): array {

        $startAt = sprintf('%.3f', microtime(true) + 3.0);
        $processes = [];

        foreach ($commands as $command) {
            $cmd = array_merge(
                [PHP_BINARY, __DIR__ . '/bin/worker.php', $startAt],
                $command
            );
            $pipes = [];
            $process = proc_open(
                $cmd,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['VA_INTEGRATION' => '1'] + getenv()
            );
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $results = [];

        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $results[] = ['exit' => proc_close($process), 'output' => trim($output)];
        }

        return $results;
    }
}

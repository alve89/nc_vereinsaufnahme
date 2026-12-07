<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Notification\Notifier;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCA\Vereinsaufnahme\Tests\Unit\Support\RecordingNotification;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Stop of an admission: administrators get the reason, the board only a
 * short notice; the Notifier renders both.
 */
final class StopNotificationTest extends TestCase {

    private const REASON = 'Ein Konto mit dem geplanten Benutzernamen existiert bereits.';

    /**
     * Admins: admin1, admin2 (disabled), board1 (also board).
     * Board (eligible voters): board1, board2, board3 (not in Vorstand).
     */
    private function createFixture(array $options = []): array {

        $world = (object)['sent' => [], 'processed' => [], 'mails' => 0, 'errors' => 0, 'warnings' => 0];

        $users = [];

        foreach (
            ['admin1' => true, 'admin2' => false, 'board1' => true,
             'board2' => true, 'board3' => true] as $uid => $enabled
        ) {
            $user = $this->createStub(IUser::class);
            $user->method('getUID')->willReturn($uid);
            $user->method('isEnabled')->willReturn($enabled);
            $users[$uid] = $user;
        }

        $userManager = $this->createStub(IUserManager::class);
        $userManager->method('get')->willReturnCallback(
            static fn (string $uid) => $users[$uid] ?? null
        );

        $adminGroup = $this->createStub(IGroup::class);
        $adminGroup->method('getUsers')->willReturn(
            [$users['admin1'], $users['admin2'], $users['board1']]
        );

        $groups = $this->createStub(IGroupManager::class);

        if ($options['adminGroupFails'] ?? false) {
            $groups->method('get')->willThrowException(new RuntimeException('db'));
        } else {
            $groups->method('get')->willReturnCallback(
                static fn (string $gid) =>
                    $gid === 'admin' && !($options['noAdminGroup'] ?? false)
                        ? $adminGroup
                        : null
            );
        }

        $groups->method('isInGroup')->willReturnCallback(
            static fn (string $uid, string $gid) =>
                $gid === 'Vorstand' && in_array($uid, ['board1', 'board2'], true)
        );

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') => match ($key) {
                'board_notifications_enabled' => $options['boardEnabled'] ?? 'yes',
                'board_email_enabled' => 'no',
                default => $default,
            }
        );

        $manager = $this->createStub(IManager::class);

        $manager->method('createNotification')->willReturnCallback(
            fn () => $this->createRecordingNotification()
        );

        $manager->method('notify')->willReturnCallback(
            static function (INotification $n) use ($world, $options): void {
                $data = $n->recorded;

                if (in_array($data['user'] ?? null, $options['notifyFailsFor'] ?? [], true)) {
                    throw new RuntimeException('notify');
                }

                $world->sent[] = [
                    $data['user'],
                    $data['subject'],
                    $data['parameters'],
                    $data['object'],
                ];
            }
        );

        $manager->method('markProcessed')->willReturnCallback(
            static function (INotification $n) use ($world, $options): void {
                $world->processed[] = $n->recorded['object'];

                if ($options['markFails'] ?? false) {
                    throw new RuntimeException('db');
                }
            }
        );

        $mailer = $this->createStub(IMailer::class);
        $mailer->method('send')->willReturnCallback(
            static function () use ($world): array {
                $world->mails++;

                return [];
            }
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function () use ($world): void {
                $world->errors++;
            }
        );
        $logger->method('warning')->willReturnCallback(
            static function () use ($world): void {
                $world->warnings++;
            }
        );

        $application = new Application();
        $application->setId(7);
        $application->setEligibleVoters(
            $options['voters'] ?? '["board1","board2","board3"]'
        );

        return [
            'service' => new NotificationService(
                $manager,
                $config,
                $userManager,
                $groups,
                $this->createStub(IURLGenerator::class),
                $mailer,
                $logger
            ),
            'application' => $application,
            'world' => $world,
        ];
    }

    private function createRecordingNotification(): INotification {

        return new RecordingNotification();
    }

    // ----- notifyStop -----

    public function testAdminsGetReasonBoardGetsShortNotice(): void {

        $f = $this->createFixture();

        $f['service']->notifyStop($f['application'], self::REASON);

        self::assertSame(
            [
                ['admin1', 'application_stopped_admin', ['reason' => self::REASON], ['application_stopped_admin', '7']],
                // Admin and board member: only the detailed message.
                ['board1', 'application_stopped_admin', ['reason' => self::REASON], ['application_stopped_admin', '7']],
                ['board2', 'application_stopped', [], ['application_stopped', '7']],
            ],
            $f['world']->sent
        );
        self::assertSame(0, $f['world']->mails);
        self::assertSame(0, $f['world']->errors);
    }

    public function testFailedAdminNotificationFallsBackToBoardNotice(): void {

        $f = $this->createFixture(['notifyFailsFor' => ['admin1', 'board1']]);

        $f['service']->notifyStop($f['application'], self::REASON);

        self::assertSame(
            [['board2', 'application_stopped', [], ['application_stopped', '7']]],
            $f['world']->sent
        );
        self::assertSame(3, $f['world']->errors);
    }

    #[DataProvider('adminGroupProblems')]
    public function testBoardIsNotifiedWithoutAdminGroup(array $options): void {

        $f = $this->createFixture($options);

        $f['service']->notifyStop($f['application'], self::REASON);

        self::assertSame(
            ['board1', 'board2'],
            array_column($f['world']->sent, 0)
        );
        self::assertSame(
            ['application_stopped', 'application_stopped'],
            array_column($f['world']->sent, 1)
        );
    }

    public static function adminGroupProblems(): array {
        return [
            'missing group' => [['noAdminGroup' => true]],
            'lookup fails' => [['adminGroupFails' => true]],
        ];
    }

    public function testAdminsAreNotifiedWhenBoardNotificationsAreOff(): void {

        $f = $this->createFixture(['boardEnabled' => 'no']);

        $f['service']->notifyStop($f['application'], self::REASON);

        self::assertSame(['admin1', 'board1'], array_column($f['world']->sent, 0));
    }

    public function testBrokenVoterListDoesNotThrow(): void {

        $f = $this->createFixture(['voters' => '{broken']);

        $f['service']->notifyStop($f['application'], self::REASON);

        self::assertSame(['admin1', 'board1'], array_column($f['world']->sent, 0));
        self::assertSame(1, $f['world']->errors);
    }

    // ----- clearStop -----

    public function testClearStopRemovesBothNotifications(): void {

        $f = $this->createFixture();

        $f['service']->clearStop(7);

        self::assertSame(
            [['application_stopped', '7'], ['application_stopped_admin', '7']],
            $f['world']->processed
        );
    }

    public function testClearStopNeverThrows(): void {

        $f = $this->createFixture(['markFails' => true]);

        $f['service']->clearStop(7);

        self::assertCount(2, $f['world']->processed);
        self::assertSame(2, $f['world']->errors);
    }

    public function testClearAllRemovesEveryEvent(): void {

        $f = $this->createFixture();

        $f['service']->clearAll(15);

        self::assertSame(
            [
                ['application_pending', '15'],
                ['application_approved', '15'],
                ['application_rejected', '15'],
                ['application_completed', '15'],
                ['application_stopped', '15'],
                ['application_stopped_admin', '15'],
            ],
            $f['world']->processed
        );
        self::assertSame(0, $f['world']->warnings);
    }

    public function testClearAllNeverThrows(): void {

        $f = $this->createFixture(['markFails' => true]);

        $f['service']->clearAll(15);

        self::assertCount(6, $f['world']->processed);
        self::assertSame(6, $f['world']->warnings);
    }
    // ----- Notifier -----

    private function prepare(string $subject, array $parameters = []): INotification {

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRouteAbsolute')->willReturnCallback(
            static fn (string $route, array $params = []) =>
                'https://cloud.example/' . $route . '?' . http_build_query($params)
        );

        $n = $this->createRecordingNotification()
            ->setApp('vereinsaufnahme')
            ->setObject($subject, '7')
            ->setSubject($subject, $parameters);

        return (new Notifier($urls, $this->createStub(\OCP\IRequest::class)))->prepare($n, 'de');
    }

    public function testAdminNotificationShowsReasonAndLinksToApplication(): void {

        $n = $this->prepare('application_stopped_admin', ['reason' => self::REASON]);

        self::assertSame('Mitgliederaufnahme gestoppt', $n->getParsedSubject());
        self::assertSame(
            'Die Aufnahme zu Antrag Nr. 7 wurde gestoppt und erfordert eine '
            . 'manuelle Prüfung. Grund: ' . self::REASON,
            $n->getParsedMessage()
        );
        self::assertSame(
            'https://cloud.example/vereinsaufnahme.page.detail?id=7',
            $n->getLink()
        );
    }

    #[DataProvider('missingReasons')]
    public function testAdminNotificationWithoutReason(array $parameters): void {

        $n = $this->prepare('application_stopped_admin', $parameters);

        self::assertStringNotContainsString('Grund', $n->getParsedMessage());
    }

    public static function missingReasons(): array {
        return [[[]], [['reason' => '']], [['reason' => '  ']], [['reason' => ['x']]]];
    }

    public function testBoardNoticeHasNoReason(): void {

        $n = $this->prepare('application_stopped', ['reason' => self::REASON]);

        self::assertSame('Mitgliederaufnahme verzögert sich', $n->getParsedSubject());
        self::assertSame(
            'Die Aufnahme zu Antrag Nr. 7 verzögert sich. '
            . 'Die Administration ist informiert.',
            $n->getParsedMessage()
        );
        self::assertStringNotContainsString('page.detail', $n->getLink());
    }

    #[DataProvider('unknownSubjects')]
    public function testUnknownSubjectIsRejected(string $subject): void {

        $this->expectException(UnknownNotificationException::class);

        $this->prepare($subject);
    }

    public static function unknownSubjects(): array {
        return [['application_failed'], ['x']];
    }
}

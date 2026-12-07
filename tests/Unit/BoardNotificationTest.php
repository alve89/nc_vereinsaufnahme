<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Notification\Notifier;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCA\Vereinsaufnahme\Tests\Unit\Support\RecordingNotification;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Regular board notifications (new application, decision, completion)
 * in Nextcloud and by e-mail, and their texts.
 */
final class BoardNotificationTest extends TestCase {

    /**
     * Voters: board1, board2 (no e-mail), board3 (disabled), former (not
     * in Vorstand any more), ghost (deleted).
     */
    private function createFixture(array $options = []): array {

        $world = (object)['sent' => [], 'processed' => [], 'mails' => [], 'errors' => []];

        $users = [];

        foreach ([
            'board1' => [true, 'board1@example.org'],
            'board2' => [true, null],
            'board3' => [false, 'board3@example.org'],
            'former' => [true, 'former@example.org'],
        ] as $uid => [$enabled, $email]) {
            $user = $this->createStub(IUser::class);
            $user->method('getUID')->willReturn($uid);
            $user->method('isEnabled')->willReturn($enabled);
            $user->method('getEMailAddress')->willReturn($email);
            $user->method('getDisplayName')->willReturn(ucfirst($uid));
            $users[$uid] = $user;
        }

        $userManager = $this->createStub(IUserManager::class);
        $userManager->method('get')->willReturnCallback(static fn (string $uid) => $users[$uid] ?? null);

        $groups = $this->createStub(IGroupManager::class);
        $groups->method('isInGroup')->willReturnCallback(
            static fn (string $uid, string $gid) => $gid === 'Vorstand' && $uid !== 'former'
        );

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') => match ($key) {
                'board_notifications_enabled' => $options['notifications'] ?? 'yes',
                'board_email_enabled' => $options['email'] ?? 'no',
                default => $default,
            }
        );

        $manager = $this->createStub(IManager::class);
        $manager->method('createNotification')->willReturnCallback(static fn () => new RecordingNotification());
        $manager->method('notify')->willReturnCallback(
            static function (INotification $n) use ($world, $options): void {
                if (in_array($n->getUser(), $options['notifyFailsFor'] ?? [], true)) {
                    throw new RuntimeException('notify');
                }

                $world->sent[] = [$n->getUser(), $n->getSubject(), $n->getObjectType(), $n->getObjectId()];
            }
        );
        $manager->method('markProcessed')->willReturnCallback(
            static function (INotification $n) use ($world): void {
                $world->processed[] = $n->recorded;
            }
        );

        $mailer = $this->createStub(IMailer::class);
        $mailer->method('createMessage')->willReturnCallback(
            function () use ($world) {
                $mail = (object)[];
                $message = $this->createStub(IMessage::class);
                $message->method('setTo')->willReturnCallback(
                    static function (array $to) use ($mail, $message) {
                        $mail->to = $to;

                        return $message;
                    }
                );
                $message->method('setSubject')->willReturnCallback(
                    static function (string $s) use ($mail, $message) {
                        $mail->subject = $s;

                        return $message;
                    }
                );
                $message->method('setPlainBody')->willReturnCallback(
                    static function (string $b) use ($mail, $message, $world) {
                        $mail->body = $b;
                        $world->mails[] = $mail;

                        return $message;
                    }
                );

                return $message;
            }
        );
        $mailer->method('send')->willReturn($options['mailFailed'] ?? []);

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRouteAbsolute')->willReturnCallback(
            static fn (string $route, array $params = []) =>
                'https://cloud.example/' . $route . ($params ? '?' . http_build_query($params) : '')
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->errors[] = [$message, $context];
            }
        );

        $application = new Application();
        $application->setId(7);
        $application->setEligibleVoters(
            $options['voters'] ?? '["board1","board2","board3","former","ghost"]'
        );

        return [
            'service' => new NotificationService($manager, $config, $userManager, $groups, $urls, $mailer, $logger),
            'application' => $application,
            'world' => $world,
        ];
    }

    // ----- notifyBoard -----

    #[DataProvider('events')]
    public function testOnlyActiveBoardVotersAreNotified(string $event): void {

        $f = $this->createFixture();

        $f['service']->notifyBoard($f['application'], $event);

        self::assertSame(
            [['board1', $event, $event, '7'], ['board2', $event, $event, '7']],
            $f['world']->sent
        );
        self::assertSame([], $f['world']->mails);
    }

    public static function events(): array {
        return [
            [NotificationService::EVENT_PENDING],
            [NotificationService::EVENT_APPROVED],
            [NotificationService::EVENT_REJECTED],
            [NotificationService::EVENT_COMPLETED],
        ];
    }

    public function testNothingWhenSwitchedOff(): void {

        $f = $this->createFixture(['notifications' => 'no']);

        $f['service']->notifyBoard($f['application'], NotificationService::EVENT_PENDING);

        self::assertSame([], $f['world']->sent);
        self::assertSame([], $f['world']->mails);
    }

    public function testOneFailedNotificationDoesNotStopOthers(): void {

        $f = $this->createFixture(['notifyFailsFor' => ['board1']]);

        $f['service']->notifyBoard($f['application'], NotificationService::EVENT_PENDING);

        self::assertSame(['board2'], array_column($f['world']->sent, 0));
        self::assertSame(7, $f['world']->errors[0][1]['applicationId']);
    }

    public function testUnknownEventIsRejected(): void {

        $f = $this->createFixture();

        $this->expectException(RuntimeException::class);

        $f['service']->notifyUser($f['application'], 'board1', 'application_unknown');
    }

    public function testBrokenVoterListThrows(): void {

        $f = $this->createFixture(['voters' => '{broken']);

        $this->expectException(\JsonException::class);

        $f['service']->notifyBoard($f['application'], NotificationService::EVENT_PENDING);
    }

    // ----- e-mail -----

    public function testBoardEmailWhenEnabled(): void {

        $f = $this->createFixture(['email' => 'yes', 'notifications' => 'no']);

        $f['service']->notifyBoard($f['application'], NotificationService::EVENT_APPROVED);

        self::assertCount(1, $f['world']->mails);

        $mail = $f['world']->mails[0];

        self::assertSame(['board1@example.org' => 'Board1'], $mail->to);
        self::assertSame('Mitgliedsantrag angenommen', $mail->subject);
        self::assertStringContainsString('Antragsnummer: 7', $mail->body);
        // Straight to the application.
        self::assertStringContainsString('https://cloud.example/vereinsaufnahme.page.detail?id=7', $mail->body);

        // board2 has no address: logged, others continue.
        self::assertSame('Vorstands-E-Mail fehlgeschlagen.', $f['world']->errors[0][0]);
        self::assertSame([], $f['world']->sent);
    }

    public function testRejectedMailIsLogged(): void {

        $f = $this->createFixture(['email' => 'yes', 'notifications' => 'no', 'mailFailed' => ['board1@example.org']]);

        $f['service']->notifyBoard($f['application'], NotificationService::EVENT_COMPLETED);

        self::assertCount(2, $f['world']->errors);
        self::assertStringNotContainsString('example.org', json_encode($f['world']->errors));
    }

    // ----- clearPending -----

    public function testClearPendingForEveryoneOrOneUser(): void {

        $f = $this->createFixture();

        $f['service']->clearPending(7);
        $f['service']->clearPending(7, 'board1');

        self::assertSame(
            [NotificationService::EVENT_PENDING, '7'],
            $f['world']->processed[0]['object']
        );
        self::assertArrayNotHasKey('user', $f['world']->processed[0]);
        self::assertSame('board1', $f['world']->processed[1]['user']);
    }

    // ----- Notifier texts -----

    /** Request with the given user agent, matched like Nextcloud does. */
    private function requestFrom(string $userAgent): \OCP\IRequest {

        $request = $this->createStub(\OCP\IRequest::class);
        $request->method('isUserAgent')->willReturnCallback(
            static function (array $patterns) use ($userAgent): bool {
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $userAgent) === 1) {
                        return true;
                    }
                }

                return false;
            }
        );

        return $request;
    }
    private function prepareNotification(string $subject, string $userAgent = 'Mozilla/5.0 (iOS) Nextcloud-iOS/32.0.0'): RecordingNotification {

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRouteAbsolute')->willReturnCallback(
            static fn (string $route, array $params = []) =>
                'https://cloud.example.org/' . $route . '?' . http_build_query($params)
        );
        $urls->method('imagePath')->willReturnCallback(
            static fn (string $app, string $image) => '/apps/' . $app . '/img/' . $image
        );
        $urls->method('getAbsoluteURL')->willReturnCallback(
            static fn (string $url) => 'https://cloud.example.org' . $url
        );

        $n = (new RecordingNotification())
            ->setApp('vereinsaufnahme')
            ->setObject($subject, '7')
            ->setSubject($subject);

        return (new Notifier($urls, $this->requestFrom($userAgent)))->prepare($n, 'de');
    }

    #[DataProvider('texts')]
    public function testNotifierTexts(string $subject, string $title, string $message, string $link): void {

        $n = $this->prepareNotification($subject);

        self::assertSame($title, $n->getParsedSubject());
        self::assertSame($message, $n->getParsedMessage());
        self::assertSame($link, $n->getLink());
    }

    public static function texts(): array {
        $overview = 'https://cloud.example.org/vereinsaufnahme.page.index?';

        return [
            ['application_pending', 'Neuer Mitgliedsantrag', 'Mitgliedsantrag Nr. 7 wurde verifiziert. Deine Entscheidung steht noch aus.', 'https://cloud.example.org/vereinsaufnahme.page.detail?id=7'],
            ['application_approved', 'Mitgliedsantrag angenommen', 'Mitgliedsantrag Nr. 7 wurde vom Vorstand angenommen.', $overview],
            ['application_rejected', 'Mitgliedsantrag abgelehnt', 'Mitgliedsantrag Nr. 7 wurde vom Vorstand abgelehnt.', $overview],
            ['application_completed', 'Mitgliederaufnahme abgeschlossen', 'Die Aufnahme zu Antrag Nr. 7 wurde erfolgreich abgeschlossen.', $overview],
        ];
    }

    /** Links and icon come from the instance's URL generator, not a fixed host. */
    #[DataProvider('allSubjects')]
    public function testAddressesComeFromTheInstance(string $subject): void {

        $n = $this->prepareNotification($subject);

        self::assertSame('https://cloud.example.org/apps/vereinsaufnahme/img/notification.svg', $n->getIcon());
        self::assertStringStartsWith('https://cloud.example.org/vereinsaufnahme.page.', $n->getLink());
    }

    #[DataProvider('appsAndSubjects')]
    public function testEveryNotificationCanBeOpenedInTheBrowser(string $subject, string $userAgent): void {

        $n = $this->prepareNotification($subject, $userAgent);

        $actions = $n->getParsedActions();

        self::assertCount(1, $actions);
        self::assertSame('Im Browser öffnen', $actions[0]->getParsedLabel());
        self::assertSame('WEB', $actions[0]->getRequestType());
        self::assertSame($n->getLink(), $actions[0]->getLink());
        self::assertTrue($actions[0]->isPrimary());
        self::assertTrue($actions[0]->isValidParsed());
    }

    public static function allSubjects(): array {
        return [
            ['application_pending'],
            ['application_approved'],
            ['application_rejected'],
            ['application_completed'],
            ['application_stopped'],
            ['application_stopped_admin'],
        ];
    }

    public static function appsAndSubjects(): array {
        $cases = [];

        foreach (self::clients() as $client => [$userAgent]) {
            foreach (self::allSubjects() as [$subject]) {
                $cases[$client . ' ' . $subject] = [$subject, $userAgent];
            }
        }

        return $cases;
    }

    public static function clients(): array {
        return [
            'iOS' => ['Mozilla/5.0 (iOS) Nextcloud-iOS/32.0.0'],
            'Android' => ['Mozilla/5.0 (Android) Nextcloud-android/32.0.0'],
            'desktop' => ['Mozilla/5.0 (Windows) mirall/3.16.0 (build 1) (Nextcloud, windows-10.0 ClientArchitecture: x86_64 OsArchitecture: x86_64)'],
        ];
    }

    #[DataProvider('browsers')]
    public function testNoBrowserButtonInTheBrowser(string $userAgent): void {

        foreach (self::allSubjects() as [$subject]) {
            $n = $this->prepareNotification($subject, $userAgent);

            self::assertSame([], $n->getParsedActions(), $subject);
            // The notification itself still opens the application.
            self::assertStringStartsWith('https://cloud.example.org/', $n->getLink());
        }
    }

    public static function browsers(): array {
        return [
            'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'],
            'Firefox' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0'],
            'Talk on iOS' => ['Mozilla/5.0 (iOS) Nextcloud-Talk v20.0.0'],
            'none' => [''],
        ];
    }

    public function testNotifierIgnoresOtherApps(): void {

        $n = (new RecordingNotification())->setApp('files')->setObject('x', '1')->setSubject('application_pending');

        $this->expectException(UnknownNotificationException::class);

        (new Notifier($this->createStub(IURLGenerator::class), $this->requestFrom('')))->prepare($n, 'de');
    }

    public function testNotifierIdentity(): void {

        $notifier = new Notifier($this->createStub(IURLGenerator::class), $this->requestFrom(''));

        self::assertSame('vereinsaufnahme', $notifier->getID());
        self::assertSame('Vereinsaufnahme', $notifier->getName());
    }
}

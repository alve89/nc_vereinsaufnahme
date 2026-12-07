<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DateTime;
use RuntimeException;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;
use OCA\Vereinsaufnahme\Db\Application;

class NotificationService {

    private const APP_ID = 'vereinsaufnahme';

    public const EVENT_PENDING = 'application_pending';
    public const EVENT_APPROVED = 'application_approved';
    public const EVENT_REJECTED = 'application_rejected';
    public const EVENT_COMPLETED = 'application_completed';
    /** Short notice to the board, without the reason. */
    public const EVENT_STOPPED = 'application_stopped';
    /** Stop with its reason for the administrators. */
    public const EVENT_STOPPED_ADMIN = 'application_stopped_admin';

    private const ADMIN_GROUP = 'admin';

    public function __construct(
        private IManager $notificationManager,
        private IConfig $config,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
        private IURLGenerator $urlGenerator,
        private IMailer $mailer,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @param list<string> $skipUids board members already informed
     */
    public function notifyBoard(
        Application $application,
        string $event,
        array $skipUids = []
    ): void {

        $voters = json_decode(
            $application->getEligibleVoters() ?? '[]',
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach ($voters as $uid) {

            if (in_array($uid, $skipUids, true)) {
                continue;
            }

            $user = $this->userManager->get($uid);

            if (
                $user === null ||
                !$user->isEnabled() ||
                !$this->groupManager->isInGroup(
                    $uid,
                    'Vorstand'
                )
            ) {
                continue;
            }

            if ($this->isEnabled(
                'board_notifications_enabled'
            )) {

                try {

                    $this->notifyUser(
                        $application,
                        $uid,
                        $event
                    );

                } catch (\Throwable $e) {

                    $this->logger->error(
                        'Vorstandsbenachrichtigung fehlgeschlagen.',
                        [
                            'app' => self::APP_ID,
                            'applicationId' => $application->getId(),
                            'exceptionClass' => get_class($e),
                        ]
                    );
                }
            }

            if ($this->isEnabled('board_email_enabled')) {

                try {

                    $this->sendBoardEmail(
                        $application,
                        $uid,
                        $event
                    );

                } catch (\Throwable $e) {

                    $this->logger->error(
                        'Vorstands-E-Mail fehlgeschlagen.',
                        [
                            'app' => self::APP_ID,
                            'applicationId' => $application->getId(),
                            'exceptionClass' => get_class($e),
                        ]
                    );
                }
            }
        }
    }

    private function isEnabled(string $key): bool {

        return $this->config->getAppValue(
            self::APP_ID,
            $key,
            'no'
        ) === 'yes';
    }

    public function notifyUser(
        Application $application,
        string $uid,
        string $event,
        array $parameters = []
    ): void {

        $this->getEventTitle($event);

        $notification =
            $this->notificationManager->createNotification();

        $notification
            ->setApp(self::APP_ID)
            ->setUser($uid)
            ->setDateTime(new DateTime())
            ->setObject(
                $event,
                (string) $application->getId()
            )
            ->setSubject($event, $parameters);

        $this->notificationManager->notify(
            $notification
        );
    }

    /**
     * A stopped admission: every enabled administrator gets a Nextcloud
     * notification with the reason, the board a short notice without
     * it. A person in both groups is only notified as administrator.
     * No e-mail to administrators. Never throws.
     */
    public function notifyStop(
        Application $application,
        string $reason
    ): void {

        $notified = [];

        try {

            $group = $this->groupManager->get(self::ADMIN_GROUP);

            foreach ($group?->getUsers() ?? [] as $user) {

                if (!$user->isEnabled()) {
                    continue;
                }

                try {

                    $this->notifyUser(
                        $application,
                        $user->getUID(),
                        self::EVENT_STOPPED_ADMIN,
                        ['reason' => $reason]
                    );

                    $notified[] = $user->getUID();

                } catch (\Throwable $e) {
                    $this->logStopFailure($application, $e);
                }
            }

        } catch (\Throwable $e) {
            $this->logStopFailure($application, $e);
        }

        try {
            $this->notifyBoard(
                $application,
                self::EVENT_STOPPED,
                $notified
            );
        } catch (\Throwable $e) {
            $this->logStopFailure($application, $e);
        }
    }

    /**
     * Removes the stop notifications of an application after the stop
     * was released. Never throws.
     */
    public function clearStop(int $applicationId): void {

        foreach ([self::EVENT_STOPPED, self::EVENT_STOPPED_ADMIN] as $event) {

            try {

                $notification =
                    $this->notificationManager->createNotification();

                $notification
                    ->setApp(self::APP_ID)
                    ->setObject($event, (string) $applicationId);

                $this->notificationManager->markProcessed($notification);

            } catch (\Throwable $e) {

                $this->logger->error(
                    'Stopp-Benachrichtigung konnte nicht entfernt werden.',
                    [
                        'app' => self::APP_ID,
                        'applicationId' => $applicationId,
                        'exceptionClass' => get_class($e),
                    ]
                );
            }
        }
    }

    private function logStopFailure(
        Application $application,
        \Throwable $e
    ): void {

        $this->logger->error(
            'Stopp-Benachrichtigung fehlgeschlagen.',
            [
                'app' => self::APP_ID,
                'applicationId' => $application->getId(),
                'exceptionClass' => get_class($e),
            ]
        );
    }

    /**
     * Removes every notification of an application (all events, all
     * users), e.g. after it was deleted. Never throws.
     */
    public function clearAll(int $applicationId): void {

        foreach ([
            self::EVENT_PENDING,
            self::EVENT_APPROVED,
            self::EVENT_REJECTED,
            self::EVENT_COMPLETED,
            self::EVENT_STOPPED,
            self::EVENT_STOPPED_ADMIN,
        ] as $event) {

            try {

                $notification =
                    $this->notificationManager->createNotification();

                $notification
                    ->setApp(self::APP_ID)
                    ->setObject($event, (string) $applicationId);

                $this->notificationManager->markProcessed($notification);

            } catch (\Throwable $e) {

                $this->logger->warning(
                    'Benachrichtigung eines gelöschten Antrags konnte nicht entfernt werden.',
                    [
                        'app' => self::APP_ID,
                        'applicationId' => $applicationId,
                        'exceptionClass' => get_class($e),
                    ]
                );
            }
        }
    }

    public function clearPending(
        int $applicationId,
        ?string $uid = null
    ): void {

        $notification =
            $this->notificationManager->createNotification();

        $notification
            ->setApp(self::APP_ID)
            ->setObject(
                self::EVENT_PENDING,
                (string) $applicationId
            );

        if ($uid !== null) {
            $notification->setUser($uid);
        }

        $this->notificationManager->markProcessed(
            $notification
        );
    }

    private function sendBoardEmail(
        Application $application,
        string $uid,
        string $event
    ): void {

        $user = $this->userManager->get($uid);

        if ($user === null) {
            return;
        }

        $email = $user->getEMailAddress();

        if (!$email) {
            throw new RuntimeException(
                'Keine E-Mail-Adresse hinterlegt.'
            );
        }

        $title = $this->getEventTitle($event);

        $url = $this->urlGenerator->linkToRouteAbsolute(
            'vereinsaufnahme.page.detail',
            ['id' => $application->getId()]
        );

        $body =
            "Hallo " . $user->getDisplayName() . ",\n\n"
            . $title . "\n\n"
            . "Antragsnummer: "
            . $application->getId() . "\n\n"
            . "Weitere Informationen findest du "
            . "in der Nextcloud-App Vereinsaufnahme:\n\n"
            . $url . "\n\n"
            . "Dies ist eine automatische Nachricht.";

        $message = $this->mailer->createMessage();

        $message->setTo([
            $email => $user->getDisplayName()
        ]);

        $message->setSubject($title);
        $message->setPlainBody($body);

        $failed = $this->mailer->send($message);

        if (!empty($failed)) {
            throw new RuntimeException(
                'E-Mail-Versand fehlgeschlagen.'
            );
        }
    }

    private function getEventTitle(string $event): string {

        return match ($event) {

            self::EVENT_PENDING =>
                'Neuer Mitgliedsantrag',

            self::EVENT_APPROVED =>
                'Mitgliedsantrag angenommen',

            self::EVENT_REJECTED =>
                'Mitgliedsantrag abgelehnt',

            self::EVENT_COMPLETED =>
                'Mitgliederaufnahme abgeschlossen',

            self::EVENT_STOPPED =>
                'Mitgliederaufnahme verzögert sich',

            self::EVENT_STOPPED_ADMIN =>
                'Mitgliederaufnahme gestoppt',

            default =>
                throw new RuntimeException(
                    'Unbekanntes Benachrichtigungsereignis.'
                ),
        };
    }
}

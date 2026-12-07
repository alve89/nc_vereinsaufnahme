<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Notification;

use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {

    public function __construct(
        private IURLGenerator $urlGenerator,
        private IRequest $request
    ) {
    }

    public function getID(): string {
        return 'vereinsaufnahme';
    }

    public function getName(): string {
        return 'Vereinsaufnahme';
    }

    public function prepare(
        INotification $notification,
        string $languageCode
    ): INotification {

        if ($notification->getApp() !== 'vereinsaufnahme') {
            throw new UnknownNotificationException();
        }

        $id = $notification->getObjectId();
        // Addresses come from the instance, never a fixed host.
        $link = $this->urlGenerator->linkToRouteAbsolute('vereinsaufnahme.page.index');

        switch ($notification->getSubject()) {

            case 'application_pending':

                $subject = 'Neuer Mitgliedsantrag';

                // Straight to the vote.
                $link = $this->urlGenerator->linkToRouteAbsolute(
                    'vereinsaufnahme.page.detail',
                    ['id' => $id]
                );

                $message =
                    "Mitgliedsantrag Nr. $id wurde verifiziert. "
                    . "Deine Entscheidung steht noch aus.";

                break;

            case 'application_approved':

                $subject = 'Mitgliedsantrag angenommen';

                $message =
                    "Mitgliedsantrag Nr. $id wurde "
                    . "vom Vorstand angenommen.";

                break;

            case 'application_rejected':

                $subject = 'Mitgliedsantrag abgelehnt';

                $message =
                    "Mitgliedsantrag Nr. $id wurde "
                    . "vom Vorstand abgelehnt.";

                break;

            case 'application_completed':

                $subject = 'Mitgliederaufnahme abgeschlossen';

                $message =
                    "Die Aufnahme zu Antrag Nr. $id "
                    . "wurde erfolgreich abgeschlossen.";

                break;

            case 'application_stopped':

                $subject = 'Mitgliederaufnahme verzögert sich';

                $message =
                    "Die Aufnahme zu Antrag Nr. $id verzögert sich. "
                    . "Die Administration ist informiert.";

                break;

            case 'application_stopped_admin':

                $subject = 'Mitgliederaufnahme gestoppt';

                $message =
                    "Die Aufnahme zu Antrag Nr. $id wurde gestoppt "
                    . "und erfordert eine manuelle Prüfung.";

                $reason =
                    $notification->getSubjectParameters()['reason'] ?? null;

                if (is_string($reason) && trim($reason) !== '') {
                    $message .= ' Grund: ' . trim($reason);
                }

                $link = $this->urlGenerator->linkToRouteAbsolute(
                    'vereinsaufnahme.page.detail',
                    ['id' => $id]
                );

                break;

            default:

                throw new UnknownNotificationException();
        }

        // The mobile and desktop clients do nothing when the notification
        // itself is tapped, but open WEB actions in the browser. In the
        // browser the notification itself opens the link, so no button.
        if ($this->request->isUserAgent([
            IRequest::USER_AGENT_CLIENT_IOS,
            IRequest::USER_AGENT_CLIENT_ANDROID,
            IRequest::USER_AGENT_CLIENT_DESKTOP,
        ])) {
            $open = $notification->createAction()
                ->setLabel('open')
                ->setParsedLabel('Im Browser öffnen')
                ->setLink($link, IAction::TYPE_WEB)
                ->setPrimary(true);

            $notification->addParsedAction($open);
        }

        return $notification
            ->setParsedSubject($subject)
            ->setParsedMessage($message)
            ->setLink($link)
            ->setIcon(
                $this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('vereinsaufnahme', 'notification.svg')
                )
            );
    }
}

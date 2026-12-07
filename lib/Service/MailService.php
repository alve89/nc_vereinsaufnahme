<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCP\Mail\IMailer;

class MailService {

    public function __construct(
        private IMailer $mailer
    ) {
    }

    public function sendVerificationMail(
        Application $application,
        string $verificationUrl
    ): void {

        $name = $application->getFirstName() . ' '
              . $application->getLastName();

        $subject = 'Bitte bestätige deinen Mitgliedsantrag';

        $body = "Hallo {$application->getFirstName()},\n\n"
              . "vielen Dank für deinen Mitgliedsantrag.\n\n"
              . "Bitte bestätige deine E-Mail-Adresse über "
              . "folgenden Link:\n\n"
              . $verificationUrl . "\n\n"
              . "Der Bestätigungslink ist 48 Stunden gültig.\n\n"
              . "Nach erfolgreicher Bestätigung wird dein "
              . "Antrag dem Vorstand zur Entscheidung "
              . "vorgelegt.\n\n"
              . "Falls du keinen Mitgliedsantrag gestellt "
              . "hast, kannst du diese E-Mail ignorieren.\n\n"
              . "Viele Grüße\n"
              . "Dein Vorstand";

        $message = $this->mailer->createMessage();

        $message->setTo([
            $application->getEmail() => $name
        ]);

        $message->setSubject($subject);
        $message->setPlainBody($body);

        $failedRecipients = $this->mailer->send($message);

        if (!empty($failedRecipients)) {
            throw new RuntimeException(
                'Die Bestätigungsmail konnte nicht versendet werden.'
            );
        }
    }

    /**
     * Welcome mail after admission. With $passwordUrl (new account) it
     * contains the one-time link to set the password; otherwise the
     * existing account is only named.
     */
    public function sendInvitationMail(
        Application $application,
        string $uid,
        ?string $passwordUrl,
        string $loginUrl,
        ?string $selfServiceUrl
    ): void {

        $name = $application->getFirstName() . ' '
              . $application->getLastName();

        $body = "Hallo {$application->getFirstName()},\n\n"
              . "der Vorstand hat deinen Mitgliedsantrag angenommen. "
              . "Herzlich willkommen im Verein!\n\n"
              . "Deine Mitgliedsnummer: "
              . $application->getMemberNumber() . "\n\n";

        if ($passwordUrl !== null) {
            $body .= "Für dich wurde ein Nextcloud-Konto angelegt.\n"
                   . "Dein Benutzername: {$uid}\n\n"
                   . "Bitte lege über folgenden Link dein Passwort "
                   . "fest. Danach ist dein Konto sofort aktiv:\n\n"
                   . $passwordUrl . "\n\n"
                   . "Der Link ist "
                   . intdiv(PasswordSetupService::LIFETIME, 86400)
                   . " Tage gültig und kann nur einmal verwendet "
                   . "werden. Ist er abgelaufen, wende dich bitte an "
                   . "den Vorstand.\n\n";
        } else {
            $body .= "Deine Mitgliedschaft wurde mit deinem bestehenden "
                   . "Nextcloud-Konto verknüpft.\n"
                   . "Dein Benutzername: {$uid}\n\n"
                   . "Du kannst dich wie gewohnt anmelden:\n"
                   . $loginUrl . "\n\n";
        }

        if ($selfServiceUrl !== null) {
            $body .= "Für den Beitragseinzug benötigen wir ein "
                   . "SEPA-Lastschriftmandat. Du kannst es nach der "
                   . "Anmeldung in der Vereinsbuchhaltung im Bereich "
                   . "„Mein Beitrag“ selbst erteilen:\n"
                   . $selfServiceUrl . "\n\n";
        } else {
            $body .= "Wegen des SEPA-Lastschriftmandats für den "
                   . "Beitragseinzug meldet sich der Vorstand bei dir.\n\n";
        }

        $body .= "Viele Grüße\n"
               . "Dein Vorstand";

        $message = $this->mailer->createMessage();

        $message->setTo([
            $application->getEmail() => $name
        ]);

        $message->setSubject('Willkommen im Verein – dein Zugang');
        $message->setPlainBody($body);

        $failedRecipients = $this->mailer->send($message);

        if (!empty($failedRecipients)) {
            throw new RuntimeException(
                'Die Einladung konnte nicht versendet werden.'
            );
        }
    }
}

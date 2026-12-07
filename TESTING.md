# Tests

Ausführen im App-Verzeichnis:

    composer test -- --display-phpunit-notices

Die Suite enthält nur Unit-Tests (`tests/Unit`). Datenbank, Mailversand,
Benutzer, Gruppen, Sperren und Hintergrundjobs werden durch Stubs ersetzt.
Die Tests lesen und schreiben keine produktiven Daten und versenden nichts.
Sie können deshalb auch auf der Live-Instanz laufen. Jede Änderung wird
zusätzlich mit gezielten Mutationen geprüft: Die geänderte Prüfung wird im
Code entfernt oder verfälscht, und mindestens ein Test muss fehlschlagen.

Vor neuen Tests zuerst hier und in der vorhandenen Testdatei nachsehen.
Neue Testdateien und Lücken hier eintragen. Gemeinsame Testhilfen liegen in
`tests/Unit/Support`.

## Abdeckung je Klasse

| Klasse | Testdatei | Schwerpunkte |
|---|---|---|
| **Antragsweg (öffentlich)** | | |
| Service/ApplicationService | ApplicationServiceTest | Pflichtfelder, Typen, Längen (Zeichen statt Bytes), UTF-8, E-Mail, Land, Mitgliedschaftsart, Erklärungen, Anlage als `pending_verification`, Test-Antrag nur nach Server-Testmodus (nicht per Formular) |
| Service/SubmissionService | SubmissionServiceTest | Sperre je E-Mail-Hash, blockierende/nicht blockierende Altanträge, Mail erst nach Commit, Rollback, Link ungültig bei Mailfehler, keine personenbezogenen Daten im Log |
| Service/VerificationService | VerificationServiceTest | Token-Erzeugung (nur Hash gespeichert, 48 h), Format vor DB-Abfrage, Ablaufgrenze, Zweck, einmalige Verwendung, mindestens drei aktive Vorstandsmitglieder, Mindestzahl der Stimmen eingefroren, atomare Updates, Rollback |
| Service/MailService (Bestätigung) | MailServiceVerificationTest | Empfänger, Betreff, Link im Text, abgewiesene Empfänger |
| Controller/ApplicationController | PublicApplicationControllerTest | Honeypot, allgemeine Fehlermeldung, nur Formularfelder, neutrale Antwort bei Fehlern, Rate-Limit, Header |
| Controller/VerificationController | PublicApplicationControllerTest, VerificationControllerTest | Anzeige ohne Änderung, allgemeine Meldung, CSRF-Schutz beim Bestätigen, Vorstandsbenachrichtigung, Header, Brute-Force-Bremse nur bei falschen Links |
| **Abstimmung** | | |
| Service/VotingService | VotingServiceTest | Berechtigung, Mindestzahl (k von N), Sperre, gespeicherte Stimmen, Einplanung der Aufnahme nach Annahme |
| Service/AdmissionDecisionValidator | AdmissionDecisionValidatorTest | Beschluss aus gespeicherten Stimmen |
| **Aufnahme** | | |
| Service/AdmissionService | AdmissionServiceTest | Vorprüfung, Aufnahmeplan |
| Service/AdmissionLockService | AdmissionLockServiceTest | Übernahme des Antrags, Doppelaufnahmen |
| Service/AdmissionStateValidator | AdmissionStateValidatorTest | Zustand, Plan, Mitgliedsnummer |
| Service/AdmissionConfigurationValidator | AdmissionConfigurationValidatorTest | Beitragsplan, Gruppen |
| Service/AdmissionMemberValidator | AdmissionMemberValidatorTest | Mitglied passt zum Antrag |
| Service/AdmissionCheckpointGuard | AdmissionCheckpointGuardTest (+ Service-Tests mit echtem Baustein) | Sperre, Beschluss, Nummer, Verweise |
| Service/MemberNumberService, MemberNumberReservationService | gleichnamige Tests | Nummernvergabe, Reservierung |
| Service/MemberCreationService | MemberCreationServiceTest | Mitgliedsanlage in vereinsbuchhaltung |
| Service/ContributionAssignmentService | ContributionAssignmentServiceTest | Beitragszuordnung |
| Service/AccountProvisioningService, UsernameService | gleichnamige Tests | Konto, Benutzername, teilweise angelegte Konten |
| Service/MemberLinkService | MemberLinkServiceTest | Verknüpfung Konto–Mitglied |
| Service/GroupAssignmentService, GroupMappingService | gleichnamige Tests | Zielgruppe, erlaubte Gruppen |
| Service/PasswordSetupService, Controller/PasswordSetupController | gleichnamige Tests | Passwort-Link, Richtlinie, einmalige Verwendung |
| Service/InvitationService, MailService (Einladung) | InvitationServiceTest, MailServiceInvitationTest | Einladung, unklare Zustellung, erneut senden, Self-Service-Link nur mit Zugang zu vereinsbuchhaltung |
| Service/AdmissionCompletionService | AdmissionCompletionServiceTest | Abschluss, Audit, Benachrichtigung |
| Service/AdmissionProcessor | AdmissionProcessorTest | Schrittfolge, Stopp bei Fehlern |
| Service/AdmissionFailureService | AdmissionFailureServiceTest | Stopp speichern/aufheben, Meldungen |
| Service/AdmissionScheduler, AdmissionRunner, BackgroundJob/ProcessAdmissionJob | AdmissionRunnerTest | Einplanung nur bei Automatik, Sperre je Antrag |
| Service/AdmissionStarter | AdmissionStarterTest | Direktstart im Request, Hintergrundjob nur wenn nichts begonnen hat, keine Wiederholung begonnener Läufe, Abbruch durch Browser/Zeitlimit |
| Service/AdmissionWatchdog, BackgroundJob/AdmissionWatchdogJob | AdmissionWatchdogTest | Verlorene Starts, unterbrochene Läufe |
| Service/UnverifiedApplicationPurger, BackgroundJob/PurgeUnverifiedApplicationsJob | UnverifiedApplicationPurgerTest | Löschfrist (aus, 3–365 Tage), nur unberührte unbestätigte Anträge ohne gültigen Link, Sperre je E-Mail, Fehler ohne Abbruch, keine personenbezogenen Daten im Log |
| Service/NotificationService (Stopp), Notification/Notifier (Stopp) | StopNotificationTest | Admins mit Grund, Vorstand kurz, Entfernen, alle Benachrichtigungen eines gelöschten Antrags entfernen |
| **Verwaltung** | | |
| Controller/ManagementController (Stopp, Einladung, Start) | ManagementControllerResetErrorTest | Nur Admins, Bestätigung, Statuscodes |
| Controller/ManagementController::delete | ManagementControllerDeleteTest | Nur Vorstand im Testmodus, nur unverarbeitete Anträge, Aufräumen, Rollback |
| templates/index.php (Übersicht) | OverviewTemplateTest | Jeder Eintrag verlinkt seinen Antrag, Namen escaped, Löschformular im Testmodus, Markierung „Test“ nur bei Test-Anträgen |
| templates/detail.php (Abstimmung) | DetailTemplateTest | Vorstandsmitglieder mit Anzeigenamen, Rückfall auf Benutzername, Escaping, Markierung „Test“ |
| templates/application.php (Formular) | ApplicationFormTemplateTest | Checkbox „Test-Antrag“ nur im Testmodus, angehakt, nicht abwählbar, nicht übertragen |
| Controller/PageController | BoardPagesTest | Zugriff nur für Vorstand, Abstimmrecht (bereits abgestimmt, nicht stimmberechtigt, Nachahmung), Stopp-Freigabe nur für Admins, öffentliche Formularseite, Anzeigenamen der Vorstandsmitglieder |
| Controller/VotingController | BoardPagesTest | Bestätigung, Gründe bei Ablehnung, technische Fehler verborgen, CSRF-Schutz |
| Service/NotificationService (Vorstand), Notification/Notifier | BoardNotificationTest | Nur aktive Vorstandsmitglieder, Schalter, E-Mail mit Link zum Antrag, Fehler je Person, Texte, Links, Aktion „Im Browser öffnen“ (WEB) nur in iOS-, Android- und Desktop-Client, nicht im Browser |
| Controller/SettingsController | SettingsControllerTest | Gruppeneinstellungen, Zugang zu beiden Apps, Betriebsschalter, Löschfrist, Testdaten löschen (nur Admins, ausdrückliche Bestätigung, Eingabeprüfung, Fehlertexte, Protokoll) |
| Service/AppAccessService | AppAccessServiceTest | Nextclouds „Auf Gruppen beschränken“ für vereinsaufnahme und vereinsbuchhaltung lesen/setzen, admin und Vorstand behalten Zugang, unbekannte Gruppen/Apps, deaktivierte App wird nie aktiviert |
| Service/OperationSettingsService | OperationSettingsServiceTest | Automatik, Testmodus, Vorstandsmeldungen; Einschalten nur bei genau drei aktiven Vorstandsmitgliedern, Automatik zuletzt gespeichert |
| templates/settings/admin.php (Betrieb, Zugang) | SettingsTemplateTest | Abschnitte oben, Schalterzustand, Sperre und Hinweise, Vorauswahl je App, Escaping, Testdaten: Zählung, übersprungene Anträge, Sperre ohne Testmodus |
| Service/CountryService, DuplicateCheckService | gleichnamige Tests | |
| Service/TestDataCleanupService | TestDataCleanupServiceTest | Nur Test-Anträge, nur im Testmodus; Konto nur wenn neu angelegt, nie admin/Vorstand/eigenes; Mitglied mit Mandat oder Forderung übersprungen (auch wenn erst inzwischen entstanden); Mitgliedsnummer muss passen; laufende Aufnahme übersprungen; Reihenfolge Konto → Transaktion; Rollback, Fortsetzen, Wiederholung; Vorschau ändert nichts |
| Settings/AdminSettings, Settings/Section, AppInfo/Application | SettingsPageTest | Formulardaten, Bereich, Registrierung des Notifiers (Skript-/Style-Einbindung braucht laufenden Server) |

## Noch ohne Unit-Tests

Keine. Alle Klassen, die sich sinnvoll als Unit-Test prüfen lassen, haben Tests.

## Nicht sinnvoll als Unit-Test

- Db/*Mapper: SQL gegen eine echte Datenbank. Gehört in Integrationstests.
- Migration/*: Schemaänderungen, nur auf einer Testinstanz prüfbar.
- Appübergreifende Transaktionen mit vereinsbuchhaltung, echte Sperren und
  Hintergrundjobs: siehe Integrationstests unten.

## Integrationstests (nur Staging test.cloud.dlhg.org)

Echte Nextcloud, echte MariaDB, Vereinsbuchhaltung und Fantasie-Benutzer
(vorstand.a/b/c, admin.test). Start nur auf der Staging-Instanz:

    cd apps/vereinsaufnahme
    VA_INTEGRATION=1 vendor/bin/phpunit -c phpunit.integration.xml

Der Bootstrap verweigert den Start ohne `VA_INTEGRATION=1`, außerhalb von
`…/test.cloud.dlhg.org/live` und wenn die Instanz nicht als Staging mit
`mail_smtpmode=null` konfiguriert ist. Mails werden abgefangen und
ausgewertet, nie versendet. Jeder Test beginnt und endet mit dem Löschen
aller Test-Anträge über den Dienst des Löschknopfs (halbfertige Läufe werden
vorher gestoppt). Der Lauf setzt die Konfiguration der App auf Staging
(Testmodus, Automatik, Beitragsgruppen „IT Aktiv“/„IT Passiv“, Zielgruppe
„Mitglieder“).

| Test | Prüft |
|---|---|
| AdmissionFlowTest | Formular → Bestätigungsmail → Bestätigung (Vorstand benachrichtigt, Link nur einmal) → Mehrheit → Aufnahme im selben Request: Mitglied mit Nummer, Beitragszuweisung ab Folgemonat, Konto in „Mitglieder“, Einladungsmail, Passwort setzbar, Abschlussmeldung; danach Löschknopf entfernt alles. Ablehnung ohne Seiteneffekte. Nur Vorstand darf abstimmen. |
| ConcurrencyTest | Echte Parallelprozesse: dreimal dieselbe E-Mail → ein Antrag; dieselbe Aufnahme zweimal → ein Mitglied, ein Konto, eine Zuweisung; zwei Aufnahmen → verschiedene Nummern; vier Nummernreservierungen im selben Moment → vier verschiedene Nummern. |
| AccountTest | Bestehendes Konto mit derselben E-Mail wird verknüpft (Willkommensmail ohne Passwort-Link, Löschknopf lässt das Konto stehen); zwei Konten mit derselben E-Mail → Stopp vor jeder Anlage; geplanter Benutzername inzwischen vergeben → Stopp, fremdes Konto unberührt; Absturz direkt nach dem Anlegen des Kontos → eigenes markiertes Konto wird übernommen; inzwischen benutztes Konto wird nicht übernommen. |
| MailFailureTest | Bestätigungsmail nicht zustellbar → Link sofort ungültig, neuer Antrag möglich; Einladung nicht zustellbar → Stopp, auch nach Absturz ohne vermerkten Stopp nie automatisch ein zweites Mal; Admin sendet erneut → Abschluss, Passwort setzbar; erneut gesendete Einladung macht den älteren Link ungültig. |
| HousekeepingTest | Löschfrist: ausgeschaltet nichts, sonst nur alte unbestätigte Anträge samt Links, Wiederholung harmlos; Löschknopf überspringt Mitglied mit SEPA-Mandat (Mitglied und Konto bleiben); Löschknopf außerhalb des Testmodus verweigert. |
| StopAndResumeTest | Stopp mitten in der Aufnahme (Zielgruppe nicht mehr erlaubt): Erreichtes bleibt, Admins mit Grund und Vorstand kurz benachrichtigt, kein automatischer Neustart; nach Korrektur und Freigabe Fortsetzung ohne Duplikate. Wächter stoppt eine seit 90 Minuten unterbrochene Aufnahme, lässt eine frische in Ruhe. |

Gegenproben (auf Staging eingebaut und zurückgenommen, je dreimal): ohne
Antragssperre entstehen doppelte Anträge, ohne Laufsperre doppelte
Aufnahmen, ohne Zählersperren Deadlocks bzw. doppelte Nummern – jeweils von
den Tests erkannt. Ebenso erkannt: übernommenes benutztes Konto, automatisch
zweimal gesendete Einladung, gültig bleibender unzugestellter Link,
Löschknopf ignoriert Mandat oder löscht bestehendes Konto, mehrdeutige
Konten zugelassen. Das `FOR UPDATE` beim Nummernzähler allein ist redundant:
schon der vorangehende `INSERT … ON DUPLICATE KEY UPDATE` sperrt die Zeile.

# Betrieb

## Hintergrundjobs

| Job | Intervall | Aufgabe |
| --- | --- | --- |
| `ProcessAdmissionJob` | einmalig je Aufnahme | führt die Aufnahme aus |
| `AdmissionWatchdogJob` | 15 min | meldet nicht gestartete oder hängende Aufnahmen |
| `PurgeUnverifiedApplicationsJob` | täglich | löscht unbestätigte Anträge nach Frist |

Live laufen die Hintergrundjobs als **Webcron** (KAS ruft `/cron.php` auf).

## Umgebung

| | Live | Staging |
| --- | --- | --- |
| URL | `https://cloud.dlhg.org` | `https://test.cloud.dlhg.org` |
| Pfad | `<webspace>/cloud.dlhg.org/live` | `<webspace>/test.cloud.dlhg.org/live` |
| PHP (Web) | 8.5 | 8.5 |
| PHP (SSH) | `php` = 8.3, `php85` verfügbar | gleich |

Der Server ist produktiv. Entwicklung und Tests zuerst auf Staging; keine
Testdaten auf live.

## Webserver

- Links ohne `/index.php/` (`htaccess.RewriteBase="/"`,
  `htaccess.IgnoreFrontController=true`). Nach einem Nextcloud-Update ggf.
  `occ maintenance:update:htaccess`.
- Die `.htaccess` der App sperrt Entwicklungsdateien **ohne**
  `RewriteEngine`: eine eigene RewriteEngine würde die Weiterleitungen von
  Nextcloud für die App abschalten (Formular → 404).

## Updates

- App-Version in `appinfo/info.xml` erhöhen, danach `occ upgrade`
  (führt Migrationen aus; kein Downgrade möglich).
- Nextcloud-Updates mit `<webspace>/nc-backups/nc-upgrade.sh`
  (Core- und DB-Backup vor jedem Schritt, Rückfall per `rollback`), erst
  Staging, dann live. Ab NC 34 nur noch `\OCP\Server::get(Klasse::class)`
  statt `\OC::$server->getXxx()`.
- Nach Updates der Vereinsbuchhaltung: Integrationstests auf Staging.

## Wenn etwas hängt

1. Detailseite des Antrags öffnen: Status, Schritt und Stoppgrund stehen dort.
2. Nextcloud-Log nach `vereinsaufnahme` filtern.
3. Ursache beheben (z. B. Gruppe wieder erlauben, doppeltes Konto klären).
4. „Stopp aufheben“ → die Aufnahme läuft ab dem letzten Checkpoint weiter.
5. Bei unklarer Mailzustellung zuerst im Postfach/Mail-Log prüfen, dann
   ggf. „Einladung erneut senden“.

Nichts automatisch wiederholen, was eine Mail verschickt oder ein Konto
anlegt, solange unklar ist, ob es schon passiert ist.

# Vereinsaufnahme

Nextcloud-App für die Mitgliederaufnahme eines Vereins: öffentliches
Antragsformular, Bestätigung der E-Mail-Adresse, Abstimmung im Vorstand und –
wenn eingeschaltet – die **automatische Aufnahme** als Mitglied in der
[Vereinsbuchhaltung](#zusammenspiel-mit-der-vereinsbuchhaltung) samt
Nextcloud-Konto, Gruppe und Willkommensmail.

*A Nextcloud app for club membership applications: public form, e-mail
confirmation, board vote and optional automatic admission into the
Nextcloud app „Vereinsbuchhaltung“. The user interface and documentation
are in German.*

> **Status:** Im Einsatz beim DLHG e. V. und dort noch in der Testphase
> (Version 0.1.x). Schnittstellen und Datenmodell können sich ändern.

## Funktionen

- **Öffentliches Antragsformular** (`/apps/vereinsaufnahme/antrag`) mit
  Pflichtangaben, Mitgliedschaftsart (aktiv/passiv), Erklärungen,
  Honeypot und Rate-Limit. Keine Bankdaten im Antrag.
- **Bestätigung per E-Mail:** Link 48 Stunden gültig, nur der Hash des
  Tokens wird gespeichert. Unbestätigte Anträge löscht ein täglicher Job
  nach einer einstellbaren Frist.
- **Abstimmung im Vorstand:** Stimmberechtigt sind die aktiven Mitglieder
  der Gruppe `Vorstand` (mindestens drei). Wie viele gleiche Stimmen
  entscheiden, ist einstellbar und muss eine Mehrheit sein. Angenommen ist
  ein Antrag, sobald die Zahl an Ja-Stimmen erreicht ist, abgelehnt, sobald
  sie nicht mehr erreichbar ist. Stimmberechtigte und Mindestzahl werden je
  Antrag eingefroren, Stimmen sind verbindlich.
- **Automatische Aufnahme** (abschaltbar), in einzelnen Schritten mit
  Checkpoints: Mitgliedsnummer, Mitglied und Beitragszuordnung in der
  Vereinsbuchhaltung, Nextcloud-Konto (`vorname.nachname`, deaktiviert bis
  zum Setzen des Passworts) oder Übernahme eines bestehenden Kontos,
  Verknüpfung, Gruppe, Willkommensmail mit Passwort-Link. Bricht ein
  Schritt ab, macht die App beim nächsten Lauf genau dort weiter, ohne
  doppelt anzulegen.
- **Benachrichtigungen** an den Vorstand in Nextcloud und optional per
  E-Mail (neuer Antrag, Entscheidung, Abschluss, Stopp).
- **Testmodus:** Anträge werden als Test markiert, der Vorstand darf für
  andere abstimmen, und Testdaten lassen sich samt allem, was die Aufnahme
  angelegt hat, wieder löschen.

## Voraussetzungen

| | |
| --- | --- |
| Nextcloud | 33 bis 35 (die Vereinsbuchhaltung benötigt mindestens 33) |
| PHP | ab 8.3 |
| Datenbank | MySQL oder MariaDB (die App nutzt `SELECT … FOR UPDATE` und `INSERT … ON DUPLICATE KEY UPDATE`; PostgreSQL und SQLite werden nicht unterstützt) |
| Apps | [Vereinsbuchhaltung](https://github.com/AndiMb/nc_vereinsbuchhaltung) (erforderlich) |
| Sonstiges | funktionierender Nextcloud-Mailversand, Hintergrundjobs (Cron oder Webcron), Gruppe `Vorstand` |

## Installation

Die App ist nicht im App Store. Installation aus dem Quellcode:

```bash
cd /pfad/zu/nextcloud/apps
# Der Ordner muss wie die App-ID heißen: vereinsaufnahme
git clone https://github.com/alve89/nc_vereinsaufnahme.git vereinsaufnahme
cd ..
php occ app:enable vereinsaufnahme
```

Für den Betrieb sind keine Composer-Pakete nötig. Für die Tests:

```bash
cd apps/vereinsaufnahme
composer install
composer test -- --display-phpunit-notices
```

Danach unter **Verwaltung → Vereinsaufnahme** einrichten. Die App startet
mit ausgeschalteter Automatik: Anträge werden abgestimmt, die Aufnahme
erfolgt bis zum Einschalten von Hand.

## Einstellungen (Überblick)

| Bereich | Inhalt |
| --- | --- |
| Betrieb | Mindestzahl gleicher Stimmen, Automatikmodus, Testmodus, Benachrichtigungen an den Vorstand |
| App-Zugang | welche Gruppen die Apps Vereinsaufnahme und Vereinsbuchhaltung sehen (`admin` und `Vorstand` immer) |
| Datenschutz | Löschfrist für unbestätigte Anträge |
| Testdaten | Test-Anträge und alles daraus Angelegte löschen (nur im Testmodus) |
| Zielgruppen | erlaubte Nextcloud-Gruppen, Standardgruppe für neue Mitglieder, abweichende Gruppe je Beitragsgruppe der Vereinsbuchhaltung |

Alle Schalter und Schlüssel: [docs/konfiguration.md](docs/konfiguration.md).

## Zusammenspiel mit der Vereinsbuchhaltung

Die Mitglieder, Beiträge und Lastschriften verwaltet die App
**[Vereinsbuchhaltung](https://github.com/AndiMb/nc_vereinsbuchhaltung)**
von Andreas Hauffe (AGPL, im Nextcloud App Store). Vereinsaufnahme ist ein
eigenständiges Projekt und steht in keiner Verbindung zu deren Autor;
Fehler in der Aufnahme bitte hier melden, nicht dort.

Vereinsaufnahme übernimmt den Weg **vor** der Mitgliedschaft (Antrag,
Bestätigung, Beschluss) und legt das Mitglied danach in der
Vereinsbuchhaltung an:

| Schritt | Was in der Vereinsbuchhaltung passiert |
| --- | --- |
| Mitglied anlegen | neues Mitglied mit Mitgliedsnummer (`JJJJ-NNNN`), Name, Anschrift, Kontakt, Eintrittsdatum (`MemberService::create`) |
| Beitrag zuordnen | Beitragszuordnung zur eingestellten Beitragsgruppe für aktive bzw. passive Mitglieder, mit Verweis auf den Antrag (`AssignmentService`) |
| Konto verknüpfen | Mitglied ↔ Nextcloud-Konto (`MemberService::link`). Ein Konto, das die Aufnahme selbst neu angelegt hat, gilt sofort als bestätigt, ohne Bestätigungsmail. Ein bereits vorhandenes Konto muss die Verknüpfung wie gewohnt in der Vereinsbuchhaltung bestätigen. |

Damit kann das neue Mitglied nach dem Setzen seines Passworts in der
Vereinsbuchhaltung seine eigenen Daten einsehen (Self-Service), und der
Kassierer findet Mitglied und Beitrag ohne Doppelerfassung vor.

Hinweise zur Kopplung:

- Genutzt werden **nur die PHP-Services** der Vereinsbuchhaltung, keine
  eigenen Schreibzugriffe auf ihre Tabellen. Einzige Ausnahme ist das
  Löschen von Testdaten im Testmodus.
- Diese Services sind **keine stabile öffentliche API**. Nach jedem Update
  der Vereinsbuchhaltung die Signaturen prüfen und die Integrationstests
  laufen lassen.
- Die Vereinsbuchhaltung ist auch ohne Automatikmodus erforderlich, etwa
  für die Duplikatprüfung gegen vorhandene Mitglieder.

Details: [docs/integration.md](docs/integration.md),
[docs/aufnahme.md](docs/aufnahme.md).

## Datenschutz

- Anträge enthalten personenbezogene Daten, aber keine Bankverbindung.
- Bestätigungs- und Passwort-Links werden nur als Hash gespeichert.
- Unbestätigte Anträge werden nach der eingestellten Frist automatisch
  gelöscht.
- Die App schreibt keine Antragsdaten ins Nextcloud-Log.

## Dokumentation

Die technische Dokumentation liegt in [docs/](docs/index.md): Ablauf und
Status, Aufnahmeschritte, Rollen, Konfiguration, Datenmodell, Betrieb und
Tests. Mit [Zensical](https://zensical.org) lässt sie sich als Website bauen
(`zensical build -f zensical.toml`).

## Tests

- **Unit-Tests** (`tests/Unit`): ohne Datenbank und ohne Mailversand,
  `composer test -- --display-phpunit-notices`. Übersicht in
  [TESTING.md](TESTING.md).
- **Integrationstests** (`tests/Integration`): gegen eine echte Nextcloud
  mit Vereinsbuchhaltung. Sie legen Konten, Mitglieder und Buchungen an und
  laufen deshalb nur auf einer dafür eingerichteten Testinstanz, siehe
  [docs/tests.md](docs/tests.md).

## Lizenz

GNU Affero General Public License v3.0 oder später (AGPL-3.0-or-later).

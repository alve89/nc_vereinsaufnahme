# Integration

## Vereinsbuchhaltung

Fremde App (App Store, Autor Andreas Hauffe), wird bei Nextcloud-Updates
mit aktualisiert. Genutzt werden **nur ihre PHP-Services** über die
gemeinsame Datenbankverbindung, keine eigenen Schreibzugriffe auf ihre
Tabellen (Ausnahme: Testdaten löschen).

| Service | Verwendung |
| --- | --- |
| `MemberService` | `create`, `find`, `link` (Mitglied ↔ Nextcloud-Konto) |
| `AssignmentService` | Beitragszuordnung anlegen und prüfen |
| `ContributionGroupService` | Beitragsgruppe lesen |

Diese Services sind **keine stabile öffentliche API**. Nach jedem Update der
Vereinsbuchhaltung die Signaturen im installierten Quellcode prüfen und die
Integrationstests auf Staging laufen lassen.

Eigenheiten:

- `AssignmentService` lehnt einen Beitragsbeginn in der Vergangenheit ab
  (vergleicht mit dem Datum in UTC). Die App ändert das Datum nicht still,
  sondern stoppt.
- Der native `TransactionRunner` hat eine eigene Verschachtelungstiefe und
  wird nicht mit eigenen Transaktionen gemischt.

## Nextcloud-Konten

- Neues Konto: `vorname.nachname`, klein, Umlaute als ae/oe/ue, ß als ss,
  Akzente umschrieben, Leerzeichen als Bindestrich, Apostrophe entfernt,
  bei Kollision `-2`, `-3` …, höchstens 64 Zeichen (`UsernameService`).
- Konto wird **deaktiviert** angelegt, mit Zufallspasswort, System-E-Mail
  und Anzeigename, und erst beim Setzen des Passworts aktiviert.
- Bestehendes Konto: genau **ein** aktives Konto mit gleicher System-E-Mail
  und ohne bestehende Mitgliedsverknüpfung wird übernommen; Passwort,
  Anzeigename und Gruppen bleiben. Mehrere Treffer stoppen die Aufnahme.
- Nur das Datenbank-Backend darf Konten anlegen (geprüft vorab).

## Duplikate

Ausschließlich über die normalisierte E-Mail-Adresse. Ein vorhandenes
Mitglied mit gleicher E-Mail oder ein bereits verknüpftes Konto blockiert.

## E-Mails

| Mail | Auslöser |
| --- | --- |
| „Bitte bestätige deinen Mitgliedsantrag“ | Antrag abgeschickt |
| „Willkommen im Verein – dein Zugang“ | Schritt `invitation_sent` oder „Einladung erneut senden“ |
| Vorstandsmeldungen | nur wenn `board_email_enabled` an |

Versand über den Nextcloud-Mailer (Einstellungen unter Verwaltung →
Grundeinstellungen).

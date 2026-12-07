# Konfiguration

Alle Einstellungen unter **Verwaltung → Vereinsaufnahme**. Gespeichert als
App-Konfiguration (`occ config:app:get vereinsaufnahme <Schlüssel>`).

## Betrieb

| Schalter | Schlüssel | Wirkung |
| --- | --- | --- |
| Mindestzahl gleicher Stimmen | `required_votes` | So viele Ja-Stimmen nehmen einen Antrag an; ist die Zahl nicht mehr erreichbar, ist er abgelehnt. Muss eine Mehrheit des Vorstands sein (mindestens 3 aktive Mitglieder; bei 3: 2–3, bei 5: 3–5). Gilt für Anträge, deren Abstimmung danach beginnt. Standard 2. |
| Automatikmodus | `automatic_admission_enabled` | Aufnahme direkt nach der entscheidenden Ja-Stimme. Lässt sich nur einschalten, wenn Vorstand und Mindestzahl zusammenpassen. |
| Testmodus | `test_mode` | Anträge werden als Test-Anträge markiert; Vorstand darf für andere abstimmen und unbearbeitete Anträge löschen; Testdaten-Löschen freigeschaltet. **Im Echtbetrieb aus.** |
| Vorstand in Nextcloud benachrichtigen | `board_notifications_enabled` | Benachrichtigungen bei neuem Antrag, Entscheidung, Abschluss und Stopp |
| Vorstand zusätzlich per E-Mail | `board_email_enabled` | dieselben Meldungen per Mail an die Vorstandsmitglieder |

## App-Zugang

Siehe [Rollen und Rechte](rollen.md#app-zugang).

## Datenschutz

`unverified_retention_days`: Anträge ohne bestätigte E-Mail werden nach so
vielen Tagen ab dem Absenden gelöscht (Job einmal täglich, höchstens 100 pro
Lauf). Erlaubt 3–365, leer = nie. Anträge mit noch gültigem Bestätigungslink
bleiben erhalten.

## Testdaten

Löscht alle Test-Anträge samt dem dazu aufgenommenen Mitglied in der
Vereinsbuchhaltung, allem, was daran hängt, und dem dafür **neu**
angelegten Konto. Nur im Testmodus, nur nach Bestätigung.

Mitgelöscht wird alles, was vom Mitglied aus erreichbar ist: Beitrag,
SEPA-Mandate (mit Nachweis), Forderungen, Rechnungen mit Positionen,
Dokumenten, Mahnungen und Zahlungen, Rechnungspläne, Lastschriften und
Rücklastschriften (leer gewordene Lastschriftläufe ebenso), Mahnstufen,
Spenden, Zuwendungsbestätigungen, Erstattungen, Buchungen mit Zeilen,
Kostenstellen-Aufteilung und Belegen, Aufgaben und Protokolleinträge,
außerdem die Protokolleinträge, Berechtigungen und Ereignisse des
Testkontos. Die Dateien dazu werden nach dem Löschen der Datensätze
entfernt. Kontoauszugszeilen bleiben erhalten und gelten danach wieder als
nicht zugeordnet. Das Sammeln steht in `TestMemberDataService`.

Allgemeine Daten der Verwaltung (Kontenrahmen, Geschäftsjahre,
Beitragsgruppen, Kostenstellen, Nummernkreise, Einstellungen) werden nie
gelöscht. Die Suche geht von einer Buchung nie zurück zu anderen
Datensätzen. Bucht eine Buchung des Testdatensatzes auch etwas, das nicht
dazugehört (etwa eine Sammelbuchung mit Forderungen anderer Mitglieder),
wird der Antrag übersprungen: „Eine Buchung des Testdatensatzes bucht auch
Daten, die nicht zum Test gehören.“

Echte Anträge, vorher bestehende Konten und Konten aus `admin`/`Vorstand`
bleiben unberührt; übersprungene Anträge werden mit Grund angezeigt.

!!! note "Ausnahme"
    Dies ist die einzige Stelle, an der die App direkt in Tabellen der
    Vereinsbuchhaltung löscht – ausschließlich für Test-Anträge.

## Zielgruppen

| Einstellung | Schlüssel | Bedeutung |
| --- | --- | --- |
| Erlaubte Nextcloud-Gruppen | `nextcloud_allowed_groups` | nur diese Gruppen dürfen neuen Mitgliedern zugewiesen werden (Standard: Gesangstalente) |
| Standardgruppe | `nextcloud_default_group` | Gruppe für neue Mitglieder |
| je Beitragsgruppe | `nextcloud_group_mappings` | abweichende Gruppe je Beitragsgruppe der Vereinsbuchhaltung |

Beitragsgruppen (Betrag, Intervall) kommen aus der Vereinsbuchhaltung und
werden nicht in dieser App gepflegt. Aktiv → Beitragsgruppe „aktiv“,
passiv → „passiv“.

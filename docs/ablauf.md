# Ablauf eines Antrags

## Status

```mermaid
stateDiagram-v2
    [*] --> pending_verification: Formular abgeschickt
    pending_verification --> pending_vote: E-Mail bestätigt
    pending_verification --> [*]: nie bestätigt,<br>nach Frist gelöscht
    pending_vote --> approved: 2× Ja
    pending_vote --> rejected: 2× Nein
    approved --> processing: Aufnahme startet<br>(nur im Automatikmodus)
    processing --> completed: alle Schritte erledigt
    processing --> processing: Stopp (processing_error)<br>→ Admin hebt auf
    rejected --> [*]
    completed --> [*]
```

| Status | Bedeutung | Anzeige in der Übersicht |
| --- | --- | --- |
| `pending_verification` | Antrag gespeichert, E-Mail-Adresse noch nicht bestätigt | „E-Mail-Bestätigung ausstehend“ |
| `pending_vote` | bestätigt, Abstimmung läuft | „Abstimmung ausstehend“ |
| `approved` | Mindestzahl an Ja-Stimmen erreicht | „Angenommen“ |
| `rejected` | Mindestzahl an Ja-Stimmen nicht mehr erreichbar | „Abgelehnt“ |
| `processing` | Aufnahme läuft oder ist gestoppt | „In Bearbeitung“ (Detailseite zeigt ggf. „Aufnahme gestoppt“) |
| `completed` | Mitglied, Beitrag, Konto, Gruppe und Einladung erledigt | „Abgeschlossen“ |

## 1. Antrag stellen

Formular unter `/apps/vereinsaufnahme/antrag`, ohne Anmeldung.

- Pflichtfelder: Vorname, Nachname, Straße, PLZ, Ort, Land, E-Mail,
  Art der Mitgliedschaft (aktiv/passiv) und vier Erklärungen (verbindlicher
  Antrag, Satzung, Beitragsordnung, Datenschutzhinweise).
- Freiwillig: Telefon, Bemerkungen, Einwilligung in Foto-/Videoaufnahmen.
- **Keine Bankdaten.** Das SEPA-Mandat erteilt das Mitglied nach der
  Aufnahme selbst im Self-Service der Vereinsbuchhaltung.
- Schutz: Honeypot-Feld `website`, Sperre gegen doppeltes Absenden
  (`va_submission_locks`), Duplikatprüfung **nur über die normalisierte
  E-Mail-Adresse**, nie über Namen.
- Im Testmodus wird jeder Antrag als Test-Antrag (`test_application = 1`)
  gespeichert und lässt sich später mit allen Folgedaten löschen.

## 2. E-Mail bestätigen

- Mail „Bitte bestätige deinen Mitgliedsantrag“ mit Link auf `/verify`.
- Der Link ist **48 Stunden** gültig und nur einmal verwendbar (Token in
  `va_tokens`, gespeichert als Hash).
- Beim Bestätigen werden die **Wahlberechtigten eingefroren**: die aktiven
  Mitglieder der Gruppe `Vorstand`, und mit ihnen die **Mindestzahl
  gleicher Stimmen** aus den Einstellungen (`required_votes`). Es müssen
  mindestens drei sein, und die Mindestzahl muss eine Mehrheit von ihnen
  sein, sonst bricht die Bestätigung mit einer Meldung ab und der Antrag
  bleibt unbestätigt.
- Unbestätigte Anträge löscht ein täglicher Job nach der eingestellten Frist
  (siehe [Konfiguration](konfiguration.md#datenschutz)).

## 3. Abstimmen

- Jedes eingefrorene Vorstandsmitglied stimmt auf der Detailseite einmal
  mit Ja oder Nein. **Stimmen sind verbindlich** und lassen sich nicht
  ändern.
- **Angenommen**, sobald die Mindestzahl an Ja-Stimmen erreicht ist.
  **Abgelehnt**, sobald sie nicht mehr erreichbar ist, also auch bei
  Gleichstand. Weitere Stimmen sind danach nicht mehr möglich
  (`VotingRule`).
- Beispiele: 3 Vorstände, Mindestzahl 2 → 2 Ja oder 2 Nein entscheiden.
  3 Vorstände, Mindestzahl 3 → einstimmig, ein Nein lehnt ab.
  4 Vorstände, Mindestzahl 3 → 2 Nein lehnen ab, 2 : 2 ebenfalls.
- Im Testmodus darf ein Vorstandsmitglied (bzw. ein Admin per
  Impersonate) auch im Namen der anderen abstimmen.
- Bei Ablehnung verschickt die App **keine** Mail an den Antragsteller –
  das übernimmt der Vorstand.

## 4. Aufnahme

- **Automatikmodus an:** Nach der entscheidenden Ja-Stimme wird die
  Aufnahme nach dem Commit eingeplant und läuft als Hintergrundjob.
  Details in [Aufnahme](aufnahme.md).
- **Automatikmodus aus (derzeit):** Der Antrag bleibt `approved`. Der
  Vorstand legt Mitglied, Beitrag und Konto von Hand an. Ein Admin kann
  einen angenommenen Antrag später auf der Detailseite mit „Aufnahme
  starten“ nachholen – das geht nur, wenn der Automatikmodus inzwischen an
  ist.

## Fristen und Zeiten

| Was | Wert | Quelle |
| --- | --- | --- |
| Bestätigungslink | 48 h | `VerificationService::TOKEN_LIFETIME` |
| Passwort-Link in der Willkommensmail | 7 Tage, einmalig | `PasswordSetupService::LIFETIME` |
| Passwortlänge | 10 bis 469 Zeichen | `PasswordSetupService` |
| Löschen unbestätigter Anträge | einstellbar, 3–365 Tage oder nie | `UnverifiedApplicationPurger` |
| Beitragsbeginn | 1. des Folgemonats nach dem Beschluss | Aufnahmeplan `contributionStart` |
| Mitgliedsnummer | `JJJJ-NNNN`, jährlich fortlaufend, nie wiederverwendet | `MemberNumberService` |

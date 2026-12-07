# Automatische Aufnahme

Die Aufnahme besteht aus mehreren Schritten. Nach jedem Schritt wird ein
**Checkpoint** (`integration_step`) gespeichert. Bricht etwas ab, macht die
App beim nächsten Lauf genau dort weiter und prüft das bereits Angelegte,
statt es ein zweites Mal anzulegen.

## Schritte

```mermaid
flowchart TD
    S([approved]) --> V[validated<br>Plan eingefroren, Status processing]
    V --> N[number_reserved<br>Mitgliedsnummer JJJJ-NNNN]
    N --> M[member_created<br>Mitglied in Vereinsbuchhaltung]
    M --> A[assignment_created<br>Beitrag: Gruppe, Betrag, Intervall, Beginn]
    A --> P{Konto?}
    P -->|neu| AP[account_pending<br>Konto anlegen, deaktiviert]
    AP --> AR
    P -->|bestehendes übernehmen| AR[account_ready]
    AR --> L[member_linked<br>Mitglied ↔ Konto]
    L --> G[group_assigned<br>z. B. Gesangstalente]
    G --> IP[invitation_pending]
    IP --> IS[invitation_sent<br>Willkommensmail]
    IS --> C([completed])
```

| Schritt | Dienst | Was passiert |
| --- | --- | --- |
| `validated` | `AdmissionLockService::claim` | Beschluss prüfen (mindestens 3 Wahlberechtigte, eindeutige Stimmen, eingefrorene Mindestzahl erreicht), Duplikate, Gruppen, Land; **Aufnahmeplan** als JSON einfrieren |
| `number_reserved` | `MemberNumberReservationService` | Nummer transaktional aus `va_member_seq` |
| `member_created` | `MemberCreationService` | natives `MemberService::create` der Vereinsbuchhaltung |
| `assignment_created` | `ContributionAssignmentService` | Beitragszuordnung (Lastschrift) mit Antragsreferenz |
| `account_pending` / `account_ready` | `AccountProvisioningService` | Konto `vorname.nachname` anlegen (deaktiviert, Markierung `vereinsaufnahme/application_id`) oder genau ein bestehendes Konto mit gleicher E-Mail übernehmen |
| `member_linked` | `MemberLinkService` | natives `MemberService::link`; ein von der Aufnahme neu angelegtes Konto gilt sofort als bestätigt (`freshAccount`, keine Bestätigungsmail), ein bestehendes Konto muss die Verknüpfung in der Vereinsbuchhaltung bestätigen |
| `group_assigned` | `GroupAssignmentService` | Zielgruppe aus dem Plan, danach nachgeprüft |
| `invitation_sent` | `InvitationService` | Mail „Willkommen im Verein – dein Zugang“ mit Passwort-Link (nur neues Konto) und Self-Service-Link |
| `completed` | `AdmissionCompletionService` | Abschluss, Benachrichtigung |

Das Konto wird erst beim Setzen des Passworts über den Link aktiviert.

## Steuerung

```mermaid
sequenceDiagram
    participant V as VotingService
    participant S as AdmissionScheduler
    participant J as ProcessAdmissionJob
    participant R as AdmissionRunner
    participant P as AdmissionProcessor
    V->>S: entscheidende Ja-Stimme (nach Commit)
    S->>J: Job einplanen
    J->>R: run(id)
    R->>R: Sperre vereinsaufnahme/admission/{id}
    R->>P: process(id)
    loop bis completed, Stopp oder kein Fortschritt (max. 10)
        P->>P: nächsten Schritt nach integration_step
    end
```

Die Wache `AdmissionWatchdogJob` (alle 15 min) sucht angenommene Anträge,
deren Aufnahme nicht gestartet ist (Kulanz 10 min, Fenster 24 h), oder die
seit über einer Stunde ohne Fortschritt hängen, und meldet sie.

## Stopps

Jeder Fehler, bei dem die App nicht sicher weiß, was passiert ist, setzt
`processing_error` und **hält an**. Es gibt keine automatische Wiederholung.

- Benachrichtigung `application_stopped_admin` mit Grund an die Gruppe
  `admin`, `application_stopped` an den Vorstand.
- Typische Gründe: geänderte Beitragsgruppe, Beitragsbeginn in der
  Vergangenheit, Konto mit gleicher E-Mail mehrfach vorhanden, unklare
  Mailzustellung (`invitation_pending` ohne Bestätigung).
- Ein **Admin** prüft die Ursache, behebt sie und klickt auf der
  Detailseite „Stopp aufheben“. Danach läuft die Aufnahme ab dem letzten
  Checkpoint weiter.
- „Einladung erneut senden“ (Admin) erzeugt einen neuen Passwort-Link; ältere
  Links werden ungültig.

## Aufnahmeplan

Beim Schritt `validated` wird alles, was später gebraucht wird, im Feld
`admission_plan` eingefroren, damit spätere Änderungen an Einstellungen die
laufende Aufnahme nicht unbemerkt verändern:

`planVersion`, `applicationId`, Stimmen, `membershipType`, `country`,
`contributionGroupId`/`Name`, `monthlyAmountCents`, `intervalMonths`,
`nextcloudGroup`, `accountAction` (`create_new` / `use_existing`),
`existingNcUserId`, `joinedAt`, `contributionStart`, `plannedNcUserId`,
`plannedAt`.

Vor dem Anlegen prüft `AdmissionConfigurationValidator` erneut: Beitragsbeginn
nicht in der Vergangenheit (Zeitzone Berlin), Beitragsgruppe unverändert und
aktiv, Betrag nicht unter dem Mindestbetrag, Intervall erlaubt, Zielgruppe
noch erlaubt. Geänderte Standardbeträge blockieren nicht; eine geänderte
Gruppen-ID schon.

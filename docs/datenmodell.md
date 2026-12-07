# Datenmodell

Eigene Tabellen (mit Nextcloud-Präfix `oc_`), angelegt durch die Migrationen
in `lib/Migration/`.

```mermaid
erDiagram
    va_applications ||--o{ va_tokens : "Bestätigung / Passwort"
    va_applications ||--o{ va_votes : "Stimmen"
    va_applications {
        int id
        string status
        string email
        string membership_type
        json eligible_voters
        json admission_plan
        string member_number
        string integration_step
        string processing_error
        bool test_application
    }
    va_tokens {
        int application_id
        string purpose
        string token_hash
        int expires_at
        int used_at
    }
    va_votes {
        int application_id
        string voter_uid
        string decision
        int voted_at
    }
    va_member_seq {
        int year
        int last_number
    }
    va_submission_locks {
        string email_hash
    }
```

Das Diagramm zeigt nur die wichtigsten Felder; maßgeblich sind die
Migrationen und `lib/Db/`.

## `va_applications`

Antragsdaten (Name, Anschrift, Kontakt, Art, Erklärungen, Einwilligung),
Status, eingefrorene Wahlberechtigte, Aufnahmeplan und die Ergebnisse der
Aufnahme: `member_number`, `joined_at`, `account_action`,
`planned_nc_user_id`, `member_id`, `assignment_id`, `nc_user_id`,
`integration_step`, `processing_error`, `processing_attempts`,
Zeitstempel.

## Weitere Tabellen

| Tabelle | Inhalt |
| --- | --- |
| `va_tokens` | Bestätigungs- und Passwort-Token, nur als Hash |
| `va_votes` | eine Stimme je Wahlberechtigtem und Antrag |
| `va_member_seq` | letzte vergebene Mitgliedsnummer je Jahr |
| `va_submission_locks` | Sperre gegen doppeltes Absenden |

Am Konto: Benutzerwert `vereinsaufnahme/application_id` markiert Konten,
die die App angelegt hat.

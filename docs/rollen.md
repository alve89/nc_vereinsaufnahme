# Rollen und Rechte

| Rolle | Wer | Darf |
| --- | --- | --- |
| Interessent | jeder, ohne Konto | Antrag stellen, E-Mail bestätigen |
| Neues Mitglied | Empfänger der Willkommensmail | Passwort einmalig über den Link setzen |
| Vorstand | Gruppe `Vorstand`, mindestens 3 aktive Mitglieder | Übersicht und Detailseiten sehen, abstimmen; im Testmodus zusätzlich für andere abstimmen und unbearbeitete Test-Anträge löschen |
| Admin | Gruppe `admin` | Einstellungen, „Aufnahme starten“, „Stopp aufheben“, „Einladung erneut senden“, Testdaten löschen |

Der Vorstand braucht **keine** Admin- oder Gruppenadmin-Rechte. Die App
vergibt nie Admin-Rechte; `admin`, `Vorstand` und Gruppen mit dem Präfix
`admin_` sind als Zielgruppe für neue Mitglieder gesperrt.

Admin-Aktionen sind gesperrt, solange ein Admin per Impersonate als ein
anderer Benutzer angemeldet ist.

## App-Zugang

In den Einstellungen lässt sich für `vereinsaufnahme` und
`vereinsbuchhaltung` festlegen, welche Gruppen die App sehen (gleiche
Einstellung wie „Auf Gruppen beschränken“ in der App-Verwaltung).
`admin` und `Vorstand` behalten immer Zugang.

- Antragsformular, Bestätigungs- und Passwort-Link funktionieren immer ohne
  Anmeldung.
- Neue Mitglieder brauchen Zugang zur Vereinsbuchhaltung für den
  Self-Service (SEPA-Mandat). Ohne Zugang enthält ihre Willkommensmail statt
  des Links den Hinweis, dass sich der Vorstand meldet.

# Tests

| Art | Befehl | Wo |
| --- | --- | --- |
| Unit-Tests (ca. 1800) | `composer test -- --display-phpunit-notices` | überall, ohne Datenbank |
| Integrationstests (21) | `VA_INTEGRATION=1 vendor/bin/phpunit -c phpunit.integration.xml` | **nur Staging**, verweigert auf live |
| Ende-zu-Ende mit echter Mail | `bash e2e.sh` im Ordner `test.cloud.dlhg.org/e2e` | nur Staging |

Die Abdeckung je Klasse und bekannte Lücken stehen in `TESTING.md` im
Repository. Vor neuen Tests dort nachsehen und danach aktualisieren.

## Ende-zu-Ende-Test

Schaltet SMTP auf Staging nur für die Laufzeit ein und prüft:

1. Antrag absenden, Bestätigungsmail per IMAP abholen, Link öffnen.
2. Zwei Testvorstände stimmen mit Ja (Mindestzahl 2 von 3).
3. Aufnahme bis `completed` (Mitgliedsnummer, Konto).
4. Willkommensmail abholen, Passwort setzen, anmelden, Gruppe prüfen.
5. Testdaten und Testmails löschen, SMTP wieder aus.

## Vor jedem Commit

1. `php -l` für geänderte Dateien
2. vollständige Unit-Suite
3. `git diff --check`
4. nur ausdrücklich genannte Dateien stagen

# Vereinsaufnahme

Nextcloud-App für Mitgliedsanträge des Vereins: öffentliches Antragsformular,
Bestätigung der E-Mail-Adresse, Abstimmung im Vorstand und – wenn
eingeschaltet – die automatische Aufnahme in Vereinsbuchhaltung und
Nextcloud.

Diese Doku ist die **technische** Beschreibung für Betreuer der App. Die
Anleitung für den Vorstand liegt in Nextcloud Collectives.

## Auf einen Blick

```mermaid
flowchart LR
    A[Interessent<br>füllt Formular aus] --> B[Bestätigungsmail<br>Link 48 h gültig]
    B --> C[Abstimmung<br>Vorstand, mindestens 3]
    C -->|Mindestzahl Ja erreicht| D[angenommen]
    C -->|nicht mehr erreichbar| E[abgelehnt]
    D -->|Automatikmodus an| F[Aufnahme:<br>Mitglied, Beitrag,<br>Konto, Gruppe]
    F --> G[Willkommensmail<br>mit Passwort-Link]
    D -->|Automatikmodus aus| H[Aufnahme von Hand<br>in Vereinsbuchhaltung]
```

| Thema | Seite |
| --- | --- |
| Status eines Antrags, Abstimmungsregeln, Fristen | [Ablauf](ablauf.md) |
| Die einzelnen Aufnahmeschritte, Stopps und Wiederaufnahme | [Aufnahme](aufnahme.md) |
| Wer darf was | [Rollen und Rechte](rollen.md) |
| Alle Einstellungen | [Konfiguration](konfiguration.md) |
| Vereinsbuchhaltung, Konten, Gruppen | [Integration](integration.md) |
| Tabellen und Felder | [Datenmodell](datenmodell.md) |
| Hintergrundjobs, Updates, Staging | [Betrieb](betrieb.md) |
| Unit-, Integrations- und E2E-Tests | [Tests](tests.md) |

## Eckdaten

| | |
| --- | --- |
| App-ID | `vereinsaufnahme` |
| Nextcloud | 33 bis 35 (Vorgabe der Vereinsbuchhaltung) |
| PHP | ab 8.3 (Server: 8.5) |
| Abhängigkeit | App `vereinsbuchhaltung` (fremde App aus dem App Store, wird nur über ihre PHP-Services genutzt) |
| Öffentliche Seiten | `/apps/vereinsaufnahme/antrag`, `/verify`, `/passwort` |
| Interne Seiten | `/apps/vereinsaufnahme/` (Übersicht), `/applications/{id}` (Detail), Verwaltung → Vereinsaufnahme |

!!! warning "Aktueller Betriebszustand"
    Testmodus an, Automatikmodus aus, E-Mail an den Vorstand aus. Anträge
    werden abgestimmt, die Aufnahme selbst geschieht noch von Hand. Den
    Echtbetrieb (Testmodus aus, Automatik an) erst nach ausdrücklicher
    Freigabe einschalten.

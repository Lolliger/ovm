# OMUN Kennungen

Das Programm erzeugt die persönlichen Kennungen, mit denen sich Teilnehmende auf der Website anmelden.

- **Namen und Schulen bleiben auf dem eigenen Computer.** Kennung, Name, Datum, „Für“ und Schule stehen in `OMUN-Kennungen.csv` auf dem Schreibtisch (mit Excel/Numbers zu öffnen). Mit **Speicherort ändern …** im Programm zieht die Liste in einen anderen Ordner um; das Programm merkt sich den Ort.
- **An die Website gehen nur die Kennungen** – sofort beim Erzeugen, wenn die Verbindung eingerichtet ist.
- **Für Delegierte oder fürs Team:** Vor dem Erzeugen wählt man, für wen die Kennungen sind. Das steht in der Liste in der Spalte „Für“ und geht mit an die Website; der Zähler unter *Admin → Zuteilung* zählt nur die Kennungen für Delegierte. Ältere Kennungen markiert man im Admin unter *Kennungen* (Knopf „→ Team“ / „→ Delegierte“) – oder man trägt in der Liste in der Spalte „Für“ `Delegierte` bzw. `Team` ein und klickt „Alle Kennungen der Liste an die Website senden“.
- **Schule (Pflicht):** Vor jedem Erzeugen trägt man die Schule ein; sie gilt für alle Kennungen dieses Durchgangs und steht in der Spalte „Schule“. Bei älteren Kennungen kann man sie in Excel/Numbers nachtragen (Liste dabei nicht offen lassen, während man Kennungen erzeugt). Die Schule geht nie an die Website.
- **Übersicht als Excel:** Nach dem Herausgeben der Zuteilung erstellt der Knopf „Übersicht als Excel erstellen“ eine Datei `OMUN-Uebersicht-<Datum>.xlsx` mit Kennung, Name, Schule, E-Mail, Teilnahme, Status, Gremium und Land (sortiert nach Schule und Name) plus ein Blatt mit den Zahlen je Schule. Name und Schule kommen aus der lokalen Liste, E-Mail und Zuteilung von der Website (Verbindung nötig). Die Datei enthält personenbezogene Daten: nur lokal speichern.
- Keine Kennung wird doppelt vergeben: vor jedem Erzeugen liest das Programm die Liste neu.

## Starten

| System | So geht's |
| --- | --- |
| **Mac** | `dist/OMUN-Kennungen-Mac.zip` entpacken und **OMUN Kennungen** öffnen. Beim ersten Mal: Rechtsklick → „Öffnen“ (das Programm ist nicht von Apple beglaubigt). Erscheint stattdessen „kann nicht geöffnet werden“: Systemeinstellungen → Datenschutz & Sicherheit → „Dennoch öffnen“. |
| **Windows** | Den ganzen Ordner `kennungen-generator` kopieren und `windows/OMUN Kennungen.cmd` doppelklicken. Der Browser öffnet sich; zum Beenden das schwarze Fenster schließen. Es muss nichts installiert werden. |

## Mit der Website verbinden (einmalig)

1. Auf der Website: **Admin → Kennungen → „Schlüssel erzeugen“** und den Schlüssel kopieren (er wird nur einmal angezeigt).
2. Im Programm unter **Verbindung zur Website** die Adresse (z. B. `https://omun.eu`) und den Schlüssel eintragen, „Speichern und Verbindung testen“.

Ohne Verbindung funktioniert das Programm trotzdem; die Kennungen lädt man dann als TXT-Datei im Admin hoch.

## Weitergeben (z. B. an das Team im nächsten Jahr)

- Mac-Zip bzw. den Ordner weitergeben – **nicht** die Datei `OMUN-Kennungen.csv` (sie enthält Namen) und nicht den Schlüssel.
- Die neue Person erzeugt im Admin einen eigenen Schlüssel; der alte gilt dann nicht mehr.
- Neues Jahr = neue Liste: die alte `OMUN-Kennungen.csv` wegräumen oder mit **Speicherort ändern …** einen neuen, leeren Ordner wählen (oder löschen, wenn sie nicht mehr gebraucht wird).

## Für Entwickler

| Datei | Zweck |
| --- | --- |
| `app/index.html` | Die Oberfläche (für Mac und Windows dieselbe) |
| `mac/main.swift`, `mac/List.swift`, `mac/build.sh` | Mac-App: Fenster mit der Oberfläche, Zugriff auf Liste/Einstellungen/Drucken. Bauen: `./mac/build.sh` (braucht `xcode-select --install`) → `dist/` |
| `windows/OMUN-Kennungen.ps1`, `windows/OMUN Kennungen.cmd` | Windows: kleiner lokaler Helfer (PowerShell, nur 127.0.0.1) + Start-Datei |
| Website: `lib/codes_api.php` | Gegenstück: `POST /api/codes` mit `Authorization: Bearer <Schlüssel>`; Kennungen als Text oder `{code, type}` (`delegate`/`team`). `GET /api/codes?view=overview` liefert für die Excel-Übersicht je Kennung E-Mail, Teilnahme, Status und – erst nach dem Herausgeben – Gremium und Land |

Einstellungen (Adresse + Schlüssel): Mac `~/Library/Application Support/OMUN Kennungen/settings.json`, Windows `%APPDATA%\OMUN Kennungen\settings.json`.

# Architektur – OMUN-Website

Überblick für Troubleshooting. Stand: September 2026 (inkl. Teilnehmer-Bereich).
Bei größeren Änderungen am Code bitte die Diagramme mit anpassen.

Das System besteht aus drei klar getrennten Teilen, die sich einen gemeinsamen Datenspeicher teilen:

1. **Öffentliche Website:** `index.php`, `templates/`, `assets/`
2. **Admin-Bereich:** `admin/`, `lib/admin.php`, `lib/totp.php`
3. **Datenspeicher:** JSON-Dateien in `data/` und hochgeladene Dateien in `uploads/`

Es gibt **keine Datenbank, kein Framework und keine externen Bibliotheken zur Laufzeit** (einzige Ausnahme: `admin/qrcode.js`, lokal eingebunden).

---

## 1. Gesamtbild: Wer spricht mit wem?

```mermaid
flowchart LR
    subgraph EXT["Außerhalb des Servers"]
        B["Browser<br/>Besucher"]
        A["Browser<br/>Admin"]
        APP["Authenticator-App<br/>auf dem Handy"]
        SFTP["SFTP / Zip-Upload"]
        MAILBOX["E-Mail-Postfach<br/>Orga-Team"]
    end

    subgraph STRATO["Strato Webhosting · Apache + PHP 8"]
        HT["⚠ .htaccess<br/>Routing, HTTPS, Sperren"]
        PUB["Öffentliche Website<br/>index.php + templates/"]
        ADM["Admin-Bereich<br/>admin/index.php"]
        CORE["Kern-Bibliothek<br/>lib/bootstrap.php"]
        STATIC["Statische Dateien<br/>assets/"]
        MTA["Strato Mailserver<br/>PHP mail()"]
    end

    subgraph STORE["Datenspeicher (Dateisystem)"]
        DATA[("⚠ data/<br/>JSON-Dateien")]
        UP[("uploads/<br/>Bilder, PDFs")]
    end

    B -->|HTTPS| HT
    A -->|HTTPS| HT
    HT -->|"alle Seiten-URLs"| PUB
    HT -->|"/admin"| ADM
    HT -->|"echte Dateien"| STATIC
    HT -->|"echte Dateien"| UP
    HT -. "403 für data/, lib/, templates/" .-x DATA

    PUB --> CORE
    ADM --> CORE
    CORE <-->|lesen/schreiben| DATA
    ADM -->|Upload/Löschen| UP
    PUB -->|Anmeldung| MTA
    MTA --> MAILBOX
    APP -. "6-stelliger Code<br/>(vom Admin abgetippt)" .-> A
    SFTP -->|Deployment| STRATO

    classDef risk fill:#fee4e2,stroke:#d92d20,color:#7a271a
    classDef ext fill:#f2f4f7,stroke:#98a2b3,color:#344054
    class HT,DATA risk
    class B,A,APP,SFTP,MAILBOX ext
```

| Knoten | Was es tut | Wo im Code |
| --- | --- | --- |
| **.htaccess** | Leitet auf HTTPS um, schickt alle URLs ohne echte Datei an `index.php` und sperrt interne Ordner. | `.htaccess`, `data/.htaccess`, `lib/.htaccess`, `templates/.htaccess`, `uploads/.htaccess` |
| **Öffentliche Website** | Router, der für jede URL das passende Template mit Inhalten rendert. | `index.php`, `templates/*.php` |
| **Admin-Bereich** | Login, 2FA und alle Bearbeitungsfunktionen: Controller und Views in einer Datei. | `admin/index.php` (+ `admin.css`, `admin.js`, `qrcode.js`) |
| **Kern-Bibliothek** | Pfade, JSON lesen und schreiben, Inhalte laden, Sessions, CSRF, Rate-Limit, Hilfsfunktionen. | `lib/bootstrap.php` |
| **Statische Dateien** | CSS, JavaScript (Countdown, Menü), lokal gehostete Schriften, OMUN-Emblem in Lila (hell), Blau (Dark Mode) und Gold (dunkle Flächen, Druck), Favicon. Eingebunden über `emblem()` und `icon_links()` in `lib/bootstrap.php`. | `assets/` |
| **data/** | Alle Live-Daten: Inhalte, Passwort und 2FA, Anmeldungen, Versionen, Rate-Limits. | `data/` (siehe Abschnitt 4) |
| **uploads/** | Hochgeladene Bilder und Dokumente, öffentlich abrufbar, ohne Skriptausführung. | `uploads/` |
| **Strato Mailserver** | Verschickt die Benachrichtigung bei neuen Anmeldungen. | Aufruf in `lib/registration.php` → `notify_registration()` |
| **Authenticator-App** | Erzeugt die 2FA-Codes. Es gibt keine Netzverbindung zum Server, nur die gleiche Uhrzeit und ein geteilter Schlüssel. | Prüfung in `lib/totp.php` |

---

## 2. Öffentliche Website: Weg eines Seitenaufrufs

```mermaid
flowchart TD
    REQ["HTTP-Request<br/>z. B. /committees/security-council"] --> HT[".htaccess<br/>keine echte Datei → index.php"]
    HT --> ROUTER["Router<br/>index.php"]
    ROUTER --> PURGE["Tägliche Auto-Löschung<br/>purge_registrations_daily()"]
    ROUTER --> BOOT["⚠ Inhalte laden<br/>lib/bootstrap.php · content()"]
    BOOT --> SCHEMA["Schema + Markdown<br/>lib/schema.php · lib/markdown.php"]
    BOOT <--> CONTENT[("data/content.json")]
    BOOT -. "fehlende Felder / Erststart" .-> DEF[("lib/defaults.json")]
    ROUTER --> LAYOUT["Layout + Navigation<br/>templates/layout.php · render()"]
    LAYOUT --> TPL["Seiten-Template<br/>templates/*.php"]
    TPL --> HTML["HTML-Antwort"]

    ROUTER -->|"POST /register"| REG["Anmeldung prüfen & speichern<br/>lib/registration.php"]
    REG --> RL["Rate-Limit<br/>rate_limited()"]
    REG --> REGS[("data/registrations.json")]
    REG --> MAIL["Benachrichtigung + Bestätigung<br/>⚠ lib/mailer.php · send_mail()"]
    ROUTER -->|"/login/*"| PORTAL["Login + Teilnehmer-Bereich<br/>lib/portal.php"]
    SUB["conference.omun.eu<br/>(gleicher Ordner)"] -->|"on_portal_host()"| PORTAL
    PORTAL --> TOK[("data/login-tokens.json<br/>data/accounts.json")]
    PORTAL --> REGS
    PORTAL --> PAPERS[("data/papers/")]
    PORTAL --> MAIL
    REG -->|"303 Redirect"| DONE["/register?done=1"]
    PURGE --> REGS

    classDef risk fill:#fee4e2,stroke:#d92d20,color:#7a271a
    class BOOT,MAIL risk
```

| Knoten | Was es tut | Wo im Code |
| --- | --- | --- |
| **Router** | Zerlegt die URL und wählt Template und Titel aus. Unbekannte URLs werden als Zusatzseite gesucht, sonst gibt es 404. | `index.php` (`switch ($route)`) |
| **Tägliche Auto-Löschung** | Löscht höchstens einmal pro Tag alte Anmeldungen. Gesteuert über die Datei `data/purge-check`. | `lib/registration.php` → `purge_registrations_daily()` |
| **Inhalte laden** | Liest `content.json` einmal pro Request, füllt fehlende Schlüssel aus `defaults.json` und legt die Datei beim ersten Start an. | `lib/bootstrap.php` → `content()`, `c()` |
| **Schema + Markdown** | Das Schema beschreibt alle Felder, der Markdown-Renderer wandelt Admin-Texte sicher in HTML um. | `lib/schema.php`, `lib/markdown.php` → `md()` |
| **Layout + Navigation** | Rahmen jeder Seite: Head, Farben aus dem Admin, Header mit OMUN mittig (links feste Links Conference/Committees/Team/Downloads + Menü „More“ für alle übrigen Seiten mit Inhalt, rechts Login/Register), Footer. | `templates/layout.php` → `render()`, `main_nav()`, `more_nav()`, `secondary_nav()` |
| **Seiten-Template** | Eine Datei pro Seitentyp, gemeinsame Bausteine stehen in `_pagehead.php` und `_files.php`. | `templates/` |
| **Anmeldung** | Kennung prüfen (Rate-Limit pro IP), Passwort wählen, Validierung, Honeypot, Mindestzeit, Rate-Limit, Speichern, Mail und danach ein Redirect. Keine Namen, keine Schule. | `lib/registration.php` → `handle_registration()` |
| **Mailversand** | Einziger Weg für E-Mails (Benachrichtigung, Bestätigung, Login-Links). Lokal (`php -S`) landen Mails in `data/mail-outbox/`. | `lib/mailer.php` → `send_mail()` |
| **Resolution Editor** | Ein Dokument pro Gremium mit Status draft/debate/closed, Amendments (1. und 2. Grades), Speakers List; Rechte aus Zuteilung + `is_chair` bzw. Admin-Session; Rolle `viewer` (nur lesen, alle Gremien) für bestätigte Conference Manager (`is_manager`) und das feste Konto `laptops` (`data/staff-accounts.json`). Chair-/Manager-Anmeldungen tragen `role_pending`, bis sie im Admin bestätigt sind. Live-Updates per Polling (`?view=state`, liefert HTML-Teile nur bei geänderter `rev`). | `lib/resolution.php` → `resolution_route()`, `res_handle_post()`, `res_chair_action()`; `templates/resolution*.php`; `assets/js/resolution.js` |
| **Portal-Subdomain** | Läuft `conference.omun.eu` auf demselben Ordner, erkennt `index.php` die Subdomain und zeigt dort nur den Teilnehmer-Bereich; alles andere wird auf die Hauptseite umgeleitet. Das Session-Cookie gilt für die ganze Domain, damit der Login von omun.eu/login dort ankommt. | `lib/portal.php` → `on_portal_host()`, `portal_host_route()`, `session_cookie_domain()`; Einstellung *Teilnehmer-Bereich → Adresse* |
| **Kennungen** | **Datenschutz: Namen und Schulen werden nirgends gespeichert.** Jede Person bekommt vorab eine persönliche Kennung (8 Zeichen, z. B. `K7QF-M3XP`), erzeugt offline mit `tools/kennungen-generator.html`; die Zuordnung Kennung ↔ Person führt das Orga-Team außerhalb der Website. Gültige Kennungen stehen in `data/codes.json` (Admin → Kennungen), `claim_code()` vergibt jede nur einmal. Alte Anmeldungen mit Namen werden im Admin unter Anmeldungen in 4 Schritten umgestellt. | `lib/codes.php`, `admin/index.php` → `view_codes()`, `legacy_box()` |
| **Einteilung der Delegierten** | Gremien haben eine Länderliste (ein Land = ein Platz). Delegierte wählen bei der Anmeldung zwei Gremien und je zwei Länder. Admin → Zuteilung zeigt klare/umkämpfte Erstwünsche und berechnet die bestmögliche Verteilung (Ungarische Methode, Kosten siehe `ALLOC_COSTS`; bei Gleichstand gewinnt die frühere Anmeldung; „fest“ und bereits herausgegebene Zeilen bleiben). **Delegierte sehen ihre Einteilung erst nach „Einteilung herausgeben“** (Feld `released` an der Anmeldung, `alloc_visible()`), das auch die E-Mails verschickt. | `lib/allocation.php`, `admin/index.php` → `view_allocation()`, `case 'alloc_*'` |
| **Position Papers** | Abgabe im Teilnehmer-Bereich (erst nach der Einteilung). Abgegebene Papers sind für Delegierte und Chairs desselben Gremiums sichtbar (Download unter dem Ländernamen), die Chairs bekommen eine E-Mail. | `lib/portal.php` → `store_paper()`, `lib/allocation.php` → `committee_papers()`, `notify_paper()` |
| **Team-Profile** | Admin → Zuteilung verknüpft eine Team-Anmeldung mit einem Eintrag der Team-Seite (`team_profile`); die Person bearbeitet Foto (wird schwarz-weiß gespeichert) und Kurzvorstellung selbst im Teilnehmer-Bereich. | `lib/allocation.php` → `save_team_profile()` |
| **Resolution abgeben und freigeben** | Chairs: „Submit resolution“ speichert die Resolution als fertig (`review: pending`), startet eine neue und mailt an alle MUN Coordinators (`is_coordinator`) und `portal.resolution_notify_email`. Coordinator überarbeitet unter `/portal/resolutions?…&view=review` und gibt frei (`review: released`): danach für alle im Teilnehmer-Bereich lesbar, als PDF (Druckansicht) und Word-Datei (.docx, per ZipArchive erzeugt). | `lib/review.php`, `templates/resolution-review.php` |
| **Admin aus dem Teilnehmer-Bereich** | Anmeldungen mit `is_site_admin` (Admin → Zuteilung) wechseln per Button in den Admin, ohne Admin-Passwort. Wurde die Teilnehmer-Anmeldung mit dem eigenen Passkey/der eigenen App bestätigt (`$_SESSION['portal']['mfa']`, gesetzt von `portal_login(…, true)`), entfällt der gemeinsame 2FA-Code des Admin-Bereichs; nach einer Anmeldung nur mit Kennung + Passwort wird er weiter abgefragt. | `lib/portal.php` → `portal_route()` (`admin`) |
| **Kennungen-Generator ↔ Website** | Das Programm unter `tools/kennungen-generator/` schickt neue Kennungen an `POST /api/codes` (Bearer-Schlüssel aus Admin → Kennungen, nur als Hash in `data/generator.json`; CORS offen, weil der Schlüssel das Geheimnis ist). Übertragen werden nur Kennungen. | `lib/codes_api.php` |
| **E-Mail-Versand** | `send_mail()`: mit eingerichtetem Postfach (Admin → Sicherheit & Backup, `data/smtp.json`) per SMTP über den Mailserver des Anbieters (signiert, landet seltener im Spam), sonst `mail()`. Delegierte und Team bekommen unterschiedliche Bestätigungs-Mails. | `lib/mailer.php` → `smtp_send()` |
| **Test-Delegierte** | Vier Delegierte ohne E-Mail mit festen Kennungen (`TEST_CODES`), Admin → Kennungen; in Listen mit „TEST“ markiert. | `lib/codes.php` → `create_test_delegates()` |
| **Teilnehmer-Bereich** | Login mit persönlicher Kennung + selbst gewähltem Passwort (im Anmeldeformular). „Passwort vergessen“: Kennung eingeben → Einmal-Link an die E-Mail-Adresse der Anmeldung (30 min; erst der Klick auf den Button verbraucht ihn). Übersicht der eigenen Anmeldung, Paper-Upload, Passwort ändern. Zertifikat: Name wird auf der Zertifikatsseite eingetippt und nicht gespeichert. | `lib/portal.php` → `portal_route()`, `portal_account()`, `send_confirmation()`, `templates/portal*.php` |

---

## 3. Admin-Bereich: Login und Bearbeiten

```mermaid
flowchart TD
    REQ["Request an /admin"] --> SETUP{"auth.json<br/>vorhanden?"}
    SETUP -->|nein| FIRST["⚠ Ersteinrichtung<br/>Passwort setzen"]
    SETUP -->|ja| LOGGED{"Session<br/>gültig?"}
    LOGGED -->|nein| PW["Passwort prüfen<br/>+ Rate-Limit"]
    PW -->|"2FA aktiv"| TOTP["Code prüfen<br/>lib/totp.php"]
    PW -->|"ohne 2FA"| SESS["Session starten"]
    TOTP --> SESS
    LOGGED -->|ja| CSRF{"⚠ POST?<br/>CSRF-Token ok?"}
    SESS --> CSRF

    CSRF -->|"GET"| VIEWS["Seiten rendern<br/>view_*() in admin/index.php"]
    CSRF -->|"POST ok"| ACT["Aktion ausführen<br/>switch ($action)"]

    VIEWS --> FORMS["Formulare aus Schema<br/>lib/admin.php · field_html()"]
    ACT --> SAVE["Inhalte speichern<br/>save_content()"]
    ACT --> MEDIA["Uploads<br/>store_upload() + GD"]
    ACT --> REGADM["Anmeldungen<br/>löschen / CSV-Export"]
    ACT --> SEC["Passwort, 2FA-Geräte,<br/>Notfall-Codes"]

    SAVE --> HIST[("data/history/<br/>letzte 50 Stände")]
    SAVE --> CONTENT[("⚠ data/content.json")]
    MEDIA --> UP[("uploads/")]
    REGADM --> REGS[("⚠ data/registrations.json")]
    SEC --> AUTH[("⚠ data/auth.json")]
    PW --> AUTH
    FIRST --> AUTH

    classDef risk fill:#fee4e2,stroke:#d92d20,color:#7a271a
    class FIRST,CSRF,CONTENT,REGS,AUTH risk
```

| Knoten | Was es tut | Wo im Code |
| --- | --- | --- |
| **Ersteinrichtung** | Solange `data/auth.json` fehlt, darf jeder Besucher von /admin ein Passwort setzen. | `admin/index.php` (Block `if (!is_setup())`) |
| **Passwort prüfen** | Prüft den bcrypt-Hash, erlaubt 8 Versuche in 15 Minuten pro IP und leitet danach zur 2FA oder direkt in die Session. | `admin/index.php` (Block `if (!is_logged_in())`), `lib/admin.php` → `check_password()` |
| **Code prüfen (2FA)** | Prüft TOTP-Codes (±30 s) aller Geräte, verhindert die Wiederverwendung eines Codes und akzeptiert alternativ Notfall-Codes. | `lib/totp.php`, `lib/admin.php` → `verify_second_factor()` |
| **Session** | Cookie `omun_sid`, 3 h Inaktivitäts-Timeout. Ein Passwortwechsel macht alle Sessions ungültig (über `v` in auth.json). | `lib/bootstrap.php` → `start_session()`, `lib/admin.php` → `is_logged_in()`, `login_session()` |
| **CSRF-Prüfung** | Jeder POST braucht ein gültiges Token aus der Session. | `lib/bootstrap.php` → `csrf_check()` |
| **Seiten rendern** | Übersicht, Bereichs-Formulare, Listen, Anmeldungen, Mediathek, Versionen, Sicherheit. | `admin/index.php` → `view_*()` |
| **Formulare aus Schema** | Erzeugt Eingabefelder aus `schema()` und liest sie beim Speichern wieder aus (inkl. Uploads und Wiederholzeilen). | `lib/admin.php` → `field_html()`, `field_value()`, `repeater_row()` |
| **Inhalte speichern** | Sichert den alten Stand in `data/history/` und schreibt dann `content.json` atomar. | `lib/admin.php` → `save_content()`, `snapshot_content()` |
| **Uploads** | Prüft Endung und MIME-Typ, vergibt eindeutige Namen, verkleinert und dreht Fotos (falls GD verfügbar). | `lib/admin.php` → `store_upload()`, `optimize_image()` |
| **Anmeldungen** | Liste, Suche, CSV-Export (mit BOM und Schutz vor Formeln), einzelne oder alle löschen. | `admin/index.php` → `view_registrations()` und `case 'reg_*'` |
| **Sicherheit** | Passwortwechsel, 2FA-Geräte hinzufügen und entfernen, Notfall-Codes, Backup-Export und -Import. | `admin/index.php` → `view_settings()`, `view_2fa()` |
| **Update** | Nimmt eine Update-Zip entgegen (Passwort nötig), prüft alle Pfade, sichert die laufende Version und ersetzt die Programmdateien. `data/` und `uploads/` werden übersprungen. | `lib/updater.php` → `apply_update()`, `admin/index.php` → `view_update()` |
| **Update von GitHub** | Lädt den Branch aus `lolliger/ovm` von codeload.github.com (fest im Code, Branch im Admin einstellbar) und installiert ihn über `apply_update()`. Update-Sperre (`data/update.lock`), Protokoll `data/update-log.json`, Sicherung zurückspielen. | `lib/deploy.php` → `github_fetch()`, `github_install()`, `restore_code_backup()` |
| **Hub-API** | `/api/hub/{health,stats,audit,admins,errors}` + `Authorization: Bearer`. Nur GET, JSON, für das externe Admin-Dashboard; gibt keine Hashes, Schlüssel, Namen, E-Mails oder Kennungen aus. Token unter Admin → Update → Hub-API (nur SHA-256 in `data/deploy.json`) oder Umgebungsvariable `HUB_TOKEN`; 30 Anfragen/min pro IP. Siehe `HUB_API.md`. | `lib/hub.php` → `hub_handle()`; Route in `index.php` |
| **Audit-Log** | `audit()` / `audit_error()` an den wichtigsten Admin-Aktionen und bei fehlgeschlagenen Logins (Admin, Portal, MCP, Hub). Ohne Personendaten und IPs. Fehler beim Schreiben werden verschluckt. | `lib/audit.php` (geladen von `lib/bootstrap.php`) |
| **MCP-Endpunkt** | `/mcp/<schlüssel>` oder `/mcp` + `Authorization: Bearer`. JSON-RPC (MCP Streamable HTTP, nur JSON-Antworten). Tools: `status`, `check_github`, `install_update` (braucht `expected_version`, ältere Version nur mit `allow_older`), `list_backups`, `restore_backup`. Standardmäßig aus; Schlüssel nur als SHA-256 in `data/deploy.json`; 10 Fehlversuche/15 min pro IP. | `lib/mcp.php` → `mcp_handle()`; Route in `index.php` |

---

## 4. Datenspeicher: Welche Datei wird von wem benutzt?

```mermaid
flowchart LR
    PUB["Öffentliche Website"]
    ADM["Admin-Bereich"]

    CONTENT[("data/content.json<br/>alle Inhalte")]
    DEF[("lib/defaults.json<br/>Startinhalte")]
    HIST[("data/history/*.json<br/>Versionen")]
    REGS[("data/registrations.json<br/>Anmeldungen")]
    AUTH[("data/auth.json<br/>Passwort-Hash, 2FA, Notfall-Codes")]
    RL[("data/ratelimit-*.json<br/>Login- & Formular-Limits")]
    MARK[("data/purge-check<br/>Zeitstempel")]
    UP[("uploads/*<br/>Dateien")]

    PUB -->|lesen| CONTENT
    PUB -->|"lesen (Fallback)"| DEF
    PUB -->|"anhängen, löschen"| REGS
    PUB -->|lesen/schreiben| RL
    PUB -->|touch| MARK
    PUB -->|"Links darauf"| UP

    ADM -->|lesen/schreiben| CONTENT
    ADM -->|schreiben/lesen| HIST
    ADM -->|"lesen, löschen"| REGS
    ADM -->|lesen/schreiben| AUTH
    ADM -->|lesen/schreiben| RL
    ADM -->|"hochladen, löschen"| UP
```

| Datei | Inhalt | Geschrieben von | Wenn sie fehlt oder kaputt ist … |
| --- | --- | --- | --- |
| `data/content.json` | Alle Texte, Listen, Einstellungen | `write_json()` (atomar), Admin | … wird sie aus `defaults.json` neu erzeugt. Ist sie **kaputt**, zeigt die Seite ohne Warnung die Standardinhalte (siehe R2). |
| `lib/defaults.json` | Startinhalte, Liegt im Code, nicht in `data/` | nur Entwickler | … fehlen Standardwerte, und neue Felder bleiben leer. |
| `data/history/*.json` | Stand **vor** jeder Änderung, maximal 50 | `snapshot_content()` | … ist nur kein Zurücksetzen möglich, sonst keine Folgen. |
| `data/registrations.json` | Anmeldungen inkl. Kennung, Status, Zuteilung, Paper-Infos (keine Namen/Schulen) | nur über `update_json()` (mit Lock) | … gilt die Liste als leer. |
| `data/codes.json` | Ausgegebene Kennungen → Anmeldung, die sie verwendet (oder frei) | `add_codes()`, `claim_code()`, `release_unused_codes()` | … kann sich niemand mehr neu anmelden; Kennungen im Admin erneut hochladen. |
| `data/login-tokens.json` | Gehashte Login-Links mit Ablaufzeit | `lib/portal.php` | … sind offene Login-Links ungültig, sonst harmlos. |
| `data/resolutions/<slug>.json` | Resolution eines Gremiums: Klauseln, Amendments (mit Snapshot des Originaltexts), Speakers List, `rev` | `res_update()` (mit Lock) | … startet das Gremium mit einem leeren Entwurf. |
| `data/accounts.json` | Teilnehmer-Konten: Kennung → Passwort-Hash | `set_account_password()`, aufgeräumt von `delete_orphan_accounts()` | … kann sich niemand mehr ins Portal einloggen; im Admin „Neue Zugangsdaten senden“. |
| `data/papers/` | Hochgeladene Position Papers (nicht öffentlich) | `store_paper()` | … zeigt der Download „File not found“. |
| `data/auth.json` | Passwort-Hash, Session-Version `v`, 2FA-Geräte, Notfall-Codes | Admin | … ist die **Ersteinrichtung wieder offen** (siehe R3). |
| `data/audit-log.json`, `data/error-log.json` | Audit-Log und fehlgeschlagene Logins für die Hub-API (je max. 500, neueste zuerst) | `audit()`, `audit_error()` | … beginnt das Protokoll neu, sonst keine Folgen. |
| `data/ratelimit-*.json` | Zeitstempel der Versuche pro IP-Hash | `rate_limited()` | … ist das harmlos und wird neu angelegt. |
| `data/purge-check` | Nur das Änderungsdatum zählt | `purge_registrations_daily()` | … läuft die Löschprüfung beim nächsten Aufruf erneut. |

---

## 5. Bekannte Fehlerquellen & Troubleshooting

Die folgenden Punkte sind beim Lesen des Codes aufgefallen. Ⓡ = echtes Risiko im Code, Ⓑ = Betriebs- bzw. Konfigurationsfalle.

### Risiken im Code

| # | Stelle | Problem | Symptom |
| --- | --- | --- | --- |
| ~~R1~~ ✅ | Anmeldungen | **Behoben:** Alle Schreibzugriffe auf `registrations.json` laufen über `update_json()` mit gemeinsamer Lock-Datei. | – |
| **R2** Ⓡ | `lib/bootstrap.php` → `content()` / `read_json()` | Ist `content.json` beschädigt (z. B. halb hochgeladen per SFTP), liefert `read_json()` still `[]`, und die Seite zeigt komplett die Standardinhalte. Speichert danach jemand im Admin, werden diese Standardinhalte zum neuen Stand. | Die Website zeigt plötzlich wieder die Platzhalter-Texte. **Nichts im Admin speichern**, sondern unter *Versionen* den letzten guten Stand wiederherstellen. |
| **R3** Ⓡ | `admin/index.php` → Ersteinrichtung | Fehlt `data/auth.json` (gelöscht, nicht hochgeladen, Rechte-Problem), kann **jeder** Besucher unter /admin ein neues Passwort setzen. | Unbekanntes Passwort, der eigene Login funktioniert nicht mehr. |
| **R4** Ⓡ | `lib/bootstrap.php` → `rate_limited()` | Lesen, Ändern, Schreiben ohne Lock: Bei vielen **gleichzeitigen** Login-Versuchen gehen Zählungen verloren. Das Limit von 8 Versuchen lässt sich so teilweise umgehen. | Nicht sichtbar. Relevant nur bei gezielten Angriffen, 2FA fängt das ab. |
| **R5** Ⓡ | `lib/admin.php` → `save_content()` | Speichern zwei Personen gleichzeitig, gewinnt die letzte, ohne Warnung. Der überschriebene Stand liegt aber in *Versionen*. | Änderungen einer Person sind „weg“. |
| **R6** Ⓡ | `lib/mailer.php` → `send_mail()` | `@mail()` unterdrückt Fehler. Nur „Login-Link erneut senden“ im Admin zeigt einen Fehlschlag an, nach der Anmeldung nicht. Login-Links hängen komplett am Mailversand. | Keine Bestätigungs- oder Login-Mails: im Admin „Login-Link erneut senden“ testen, Spam-Ordner prüfen, Absender `noreply@<domain>` im Strato-Mailmenü prüfen (ggf. SPF). |
| **R7** Ⓡ | `index.php` / `lib/bootstrap.php` → `write_json()` | Ist `data/` nicht beschreibbar, wirft schon der erste Seitenaufruf eine Exception, ohne eigene Fehlerseite. | Weiße Seite oder Fehler 500 direkt nach dem Hochladen. Rechte von `data/` auf 755 setzen. |

### Betriebsfallen

| # | Stelle | Problem | Symptom / Lösung |
| --- | --- | --- | --- |
| **B1** Ⓑ | `.htaccess` | Die gesamte Sicherheit von `data/` hängt davon ab, dass Apache die `.htaccess` beachtet. Ohne `mod_rewrite` funktionieren außerdem keine Unterseiten. | Unterseiten liefern 404, oder `/data/auth.json` ist lesbar. **Nach jedem Deployment testen:** `/data/auth.json` muss 403 liefern. |
| **B2** Ⓑ | PHP-Einstellung `post_max_size` | Ist ein Upload größer als `post_max_size`, verwirft PHP den ganzen POST, also auch das CSRF-Token. | Die irreführende Meldung **„Sitzung abgelaufen“** beim Hochladen großer Dateien. Datei verkleinern oder das Limit im Strato-Menü erhöhen. |
| **B3** Ⓑ | PHP-Einstellung `session.gc_maxlifetime` | Der Code erlaubt 3 h Inaktivität, PHP löscht Sessions aber evtl. schon nach dem Server-Standard (oft 24 min). | Man wird nach ca. 20–30 Minuten abgemeldet. |
| **B4** Ⓑ | `lib/totp.php` | Die Codes hängen von der Uhrzeit ab (±30 s Toleranz), und derselbe Code gilt nur einmal. | „Code falsch“: Uhrzeit am Handy auf automatisch stellen oder auf den nächsten Code warten. |
| **B5** Ⓑ | Deployment | Wer den Webspace-Ordner löscht oder `data/`/`uploads/` überschreibt, verliert Inhalte, Passwort und Anmeldungen. Updates deshalb nur über **Admin → Update**. | Alles ist wieder auf Standard. Code-Sicherungen liegen in `data/code-backups/`, Inhalte nur im Backup. |
| **B9** Ⓑ | Subdomain `conference.omun.eu` | Zeigt die Subdomain bei Strato auf einen anderen Ordner oder hat kein SSL, landet man nach dem Login auf einer leeren/fehlerhaften Seite. | Subdomain auf denselben Ordner wie omun.eu stellen, SSL aktivieren – oder im Admin die Adresse leeren (dann /portal). |
| **B6** Ⓑ | `lib/bootstrap.php` → `BASE`, `.htaccess` → `RewriteBase /` | Der Code unterstützt Unterordner, die `.htaccess` ist aber fest auf das Hauptverzeichnis eingestellt. | In einem Unterordner (z. B. `/test/`) funktionieren die Unterseiten nicht. `RewriteBase` anpassen. |
| **B7** Ⓑ | `lib/admin.php` → `optimize_image()`, `store_upload()` | Die Bildverkleinerung braucht die PHP-Erweiterung GD, die MIME-Prüfung braucht fileinfo. Fehlen sie, wird der Schritt **still übersprungen**. | Riesige Handy-Fotos, langsame Seite. |
| **B8** Ⓑ | Kopplung `lib/schema.php` ↔ `lib/defaults.json` ↔ `templates/` | Ein neues Feld muss an drei Stellen eingetragen werden. `content()` ergänzt fehlende Werte nur eine Ebene tief, also nicht in Listeneinträgen. | Ein neues Feld erscheint im Admin, aber nicht auf der Seite (Template vergessen) oder umgekehrt. |

### Schnell-Checkliste bei Problemen

1. **Weiße Seite / 500:** Sind `data/` und `uploads/` beschreibbar? Ist PHP ≥ 8.1 eingestellt? (R7)
2. **Unterseiten 404, Startseite geht:** Wird `.htaccess` beachtet, ist `mod_rewrite` aktiv? (B1, B6)
3. **Platzhalter-Texte statt echter Inhalte:** `data/content.json` beschädigt oder überschrieben. Unter *Versionen* wiederherstellen, **vorher nicht speichern**. (R2, B5)
4. **„Sitzung abgelaufen“ beim Speichern:** Datei zu groß (B2) oder Session abgelaufen (B3). Seite neu laden und nochmal versuchen.
5. **Login geht nicht:** 15 Minuten warten (Rate-Limit), Uhrzeit am Handy prüfen (B4), notfalls `data/auth.json` per SFTP löschen **und sofort** neu einrichten (R3).
6. **Keine E-Mails bei Anmeldungen:** Adresse unter *Anmeldung* eingetragen? Mailversand im Strato-Paket aktiv? (R6)

# 0.13.1 – Transactional imports and correction history

Add explicitly enabled, scoped imports with atomic batches, persistent request hashes, replay protection, encrypted before/after revisions and provenance. Refuse stale source observations and ambiguous device/day records. Serialize manual entries and device exchanges with imports. Add manager history/ledger pagination and Python 3.8 Synology tools for verified database-only reconstruction of weekly chunk snapshots and subsequent monthly-register imports.

# 0.13.0 – Read-only meter API preflight

Add a strictly scoped application-password-only validation endpoint and management configuration for independent meter sources. Require HTTPS, explicit building/device mappings, bounded JSON batches, exact decimals and measurement timestamps. Reject foreign devices, unsupported fields, wrong dates and existing-value conflicts. No measurement writes or source uploads. Machine accounts cannot use other REST routes, browser login or XML-RPC. Add plaintext/encrypted integration and real HTTP authentication tests.

# 0.12.1 – Document counter

Restore numbered numeric placeholders in the localized document counter; add server/browser format-contract regression coverage and remove duplicate canonical-shortcode checks.

# 0.12.0 – Clean installation

Canonical plugin entry point, shortcodes and mnvtp_ tables only. Removed prototype aliases, runtime configuration migration and legacy filesystem document reads. Prepared data is transferred by separate operator tooling after a complete authenticated backup; no old-version import code is shipped. MNV1 encryption contexts are independent of the prototype.

# 0.11.0 – Directory review corrections

Distinctive project name and identifiers, idempotent legacy identifier adapter, read-only operator-managed independent keys, encrypted database document storage, enqueued token bootstrap, escaped login labels, bounded meter migration and updated setup documentation. Legacy MNV1 encryption contexts remain unchanged.

# Änderungen

## 0.12.0

- Installationspaket unter `openmieterportal`, passende Textdomain, Übersetzungsfunktionen und POT-Katalog; technische Tabellen und Alt-Shortcodes bleiben kompatibel.
- Englische Verzeichnis-Readme, technische Datenschutzhilfe im WordPress-Assistenten und dokumentierte Einrichtungs-/Verschlüsselungsgrenzen.
- SQL-Bezeichner und dynamische Filterwerte mit WordPress-Platzhaltern binden; Nonces zusätzlich an schreibenden Einstiegspunkten prüfen.
- Styles und Skripte des Einladungsbriefs über WordPress registrieren; Entwicklungstests aus dem Installationspaket ausschließen.
- Offiziellen Plugin Check, frische Installation, Nonce-/Ausgabegrenzen und bestehende Fachtests prüfen.

## 0.9.1

- Verschlüsselte Gebäude- und Wohnungsnamen in der Wohnungsliste mit Zähl-Unterabfragen korrigieren.

## 0.9.0

- Optionaler separater Schlüsselring für AES-256-GCM; eigene sensible Tabellenfelder, Kontoprofile und Portaldateien werden kontextgebunden verschlüsselt.
- Explizite CLI-Migration und Schlüsselrotation; unveränderte IDs und Dokumentprüfsummen.
- Atomare Versuchslimits für Anmeldung, Aktivierung, Schreibzugriffe und Downloads; begrenzte Sitzungen.
- Bankänderungen verlangen das aktuelle Passwort und lösen sofort einen allgemeinen Sicherheitshinweis aus.
- Optionale Zwei-Faktor-Pflicht für Verwaltungszugänge über das unveränderte offizielle Two-Factor-Plugin.
- Verwaltungsdaten, Briefkopf und Vereinbarung sind konfigurierbar; keine Theme-/Widget-Änderungen mehr bei Aktivierung.
- Sicherheitsstatus und dokumentierte Grenzen für WordPress-/SupportCandy-Daten.

## 0.8.1

- Lange Bezeichnungen der Mietbestandteile werden ohne Überlappung dargestellt.

## 0.8.0

- Betriebskosten- und Heizkostenvorauszahlung getrennt ausweisen, ergänzt um optionale Garagenmiete.
- Verwaltung und Vertragsübersicht um die Mietbestandteile und ihre Gültigkeit erweitern.

## 0.7.4

- SupportCandy-Empfänger werden vor der nativen Empfängerprüfung gefiltert. Unterdrückte Test- und Sammelbenachrichtigungen erzeugen keine empfängerlosen SMTP-Aufträge.
- Regressionstest mit 26 Prüfungen gegen SupportCandys eigenen Validierungsablauf.

## 0.7.3

- Optionaler Hinweis auf die Nutzung des Portals statt Antworten auf Benachrichtigungsmails.
- Gemeinsame Mailfunktion für Aktivierung, Kontobestätigung und Benachrichtigungen. SMTP-Zugangsdaten und Absender bleiben außerhalb des Plugin-Codes in der Mailplugin-Konfiguration.

## 0.7.2

- Produktbezeichnung Mietnivo Tenant Portal in der Dokumentation vereinheitlicht.
- Neuer Shortcode `[mietnivo_tenant_portal]`, einschließlich Styles und Schutz-Headern. Bestehende Installationen bleiben kompatibel.

## 0.7.1

- Kontomenü mit Personensymbol, Profil, Einstellungen und Abmelden.
- Vertragsübersicht von persönlichen Kontaktdaten getrennt.
- Sofortige Profilpflege, Pflichtprüfung von Kontoinhaber und IBAN; verschlüsselte Speicherung.
- E-Mail-Änderungen mit aktuellem Passwort und einmaliger Bestätigung, 24 Stunden gültig.
- Sofortige, tägliche und wöchentliche Benachrichtigungen; Wiederholungen fehlgeschlagener Sammelhinweise.
- SupportCandy misst nach dem Öffnen der Nachrichtenkarte die sichtbare Breite neu. Das verhindert eine fälschlich mobile Navigation beim ersten Aufruf.
- Kontomenü-Wechsel werden vor Divis Ankersteuerung verarbeitet.

## 0.6.4

- SHA-256- und Größenprüfung vor jedem PDF-Download.
- Verifizierte Momentaufnahme zur Auslieferung; direkte Schreibrechte für bereitgestellte PDFs entzogen.

## 0.6.3

- Registerkarten mit Tastaturbedienung und direkten Links.
- Browser-Zurück/Vorwärts berücksichtigt die tatsächlich besuchte Registerkarte.
- Kein automatischer Scrollsprung beim Wechseln.

## 0.6.0

- Wohnungen direkt bearbeitbar.
- Feste Messstellen und wechselnde Zählergeräte mit Gültigkeitszeiträumen getrennt.

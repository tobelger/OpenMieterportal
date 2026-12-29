# Sicherheitsbetrieb und Meldungen

Keine Zugangsdaten, Dokumente, Bankdaten oder echten Mieterdaten in öffentliche Issues schreiben. Fehler vertraulich über GitHubs private Sicherheitsmeldung melden, sofern aktiviert; andernfalls zunächst ohne Angriffsdaten um einen vertraulichen Kontaktweg bitten. Diese Prüfungen sind kein unabhängiges Sicherheitsgutachten.

## Zugriff und Grenzen

Alle Portaldownloads benötigen ein angemeldetes, zugangsberechtigtes Konto, einen passenden Nonce und die serverseitige Datensatzzuteilung. Private Dateien haben keinen öffentlichen Upload-Fallback. Vor PDF-Auslieferung werden die entschlüsselten Bytes gegen SHA-256 und Länge geprüft. Bereitgestellte PDFs sind im Portal nicht bearbeitbar oder ersetzbar; Korrekturen sind neue Dokumente. Ein Administrator mit Server-/Datenbankzugriff kann diese Sicherungen grundsätzlich verändern.

Die optionale Verschlüsselung schützt bei einem isolierten Datenbank-/Dateiabzug ohne Schlüssel. Sie schützt nicht vor einem vollständig übernommenen WordPress/PHP-/Hostingkonto, das den Schlüssel lesen und die Anwendung ausführen kann. Ein schreibender Datenbankangreifer kann außerdem Benutzerrechte oder WordPress-Konfiguration manipulieren.

Nach der expliziten Migration verschlüsselt das Plugin:

- eigene Gebäudeanschriften/-bezeichnungen, Wohnungsbezeichnungen, Namen und erwartete Kontaktadresse der Mietparteien;
- Mietbeträge, Dokumenttitel/-dateinamen, Zählerstandswerte sowie eigene alte Nachrichtentexte/-betreffzeilen;
- Kontoprofile mit Anschrift, Telefon und Bankangaben;
- PDFs und Fotos im eigenen privaten Dokumentenspeicher.

**Nicht vollständig verschlüsselt:** native WordPress- und SupportCandy-E-Mail-Adressen, native SupportCandy-Ticketbetreffzeilen/-texte/-anhänge, Vertragsreferenzen, Geräte-/Messstellendaten, IDs, Zuordnungen, Zeitpunkte und Ablauf-/Einwilligungsmetadaten. SupportCandy bleibt unverändert. WordPress-/SMTP-Protokolle, fremde Plugins, alte Backups und externe Brief-PDFs benötigen eigene Schutz- und Aufbewahrungsregeln. Bei der Migration werden verknüpfte WordPress-/SupportCandy-Anzeigenamen pseudonymisiert; die fachliche Namensanzeige im Portal bleibt erhalten.

## Saubere Einrichtung und Schlüssel

Diese Fassung verwendet ausschließlich mnvtp_-Tabellen und Optionen, MNVTP_-Konstanten sowie die Shortcodes [mietnivo_tenant_portal] und [mnvtp_admin_login]. Es gibt keine automatische Übernahme alter Plugins, Aliasse oder Dateispeicher-Fallbacks. Die einmalige Übernahme der vorbereiteten Betreiber-Daten erfolgt getrennt vom installierbaren Plugin nach vollständiger Sicherung.

Der Schlüsselring wird vom Betreiber außerhalb WordPress bereitgestellt und vom Plugin ausschließlich gelesen. MNVTP_KEY_FILE wird in der Serverkonfiguration vor wp-settings.php definiert. Verzeichnis 0700, Datei 0600, keine Symlinks und kein Zugriff über irgendeinen Hosting-Alias. Schema: {"active":"16 hex characters","keys":{"same key id":"base64 encoded random 32 byte key"}}. IDs und 32-Byte-Schlüssel mit einem vertrauenswürdigen Offline-Werkzeug erzeugen. Keine WordPress-Salts verwenden oder speichern. Plugin-Dateien müssen nicht bearbeitet werden.

Dokumente und Fotos liegen ausschließlich als verschlüsselte Datenbank-Blobs ohne Medien-URL vor. Für 15-MB-PDFs mit Base64/JSON-Overhead wird max_allowed_packet mindestens 64 MB empfohlen. Schreibfehler brechen den Upload ohne Klartext-Fallback ab. PDF-Integrität wird vor Auslieferung gegen Länge und SHA-256 geprüft. Korrekturen sind neue Dokumente.

Datenbanksicherung und Schlüssel getrennt und offline verwahren; Wiederherstellung testen. Ohne Schlüssel können verschlüsselte Daten nicht wiederhergestellt werden. Eine gemeinsame lokale Ablage ist keine getrennte Offline-Sicherung.

Für Rotation offline einen neuen zufälligen Schlüssel ergänzen und als aktiv markieren. Alte Datenschlüssel bleiben für vorhandene Daten und Backups erhalten. Datei außerhalb WordPress atomar mit Modus 0600 ersetzen; im Wartungsmodus kann `wp mietnivo security-reencrypt` den Bestand mit dem aktiven Schlüssel neu verschlüsseln. Das Plugin schreibt keine Schlüsseldatei. Nach dem Wechsel den vollständigen Ring separat sichern und Wiederherstellung prüfen.

MNV1 verwendet AES-256-GCM mit zufälligen 96-Bit-Nonces, 128-Bit-Tags und authentifiziertem Kontext Mietnivo/v1/, der Datentyp, ID beziehungsweise Dateischlüssel bindet. Vertauschte Daten, Manipulation und fehlende Schlüssel werden abgewiesen.

## Anmeldung und Änderungen

Anmeldung, Aktivierung, schreibende Portalaktionen und Downloads werden zusätzlich zu vorhandenen WordPress-Schutzplugins begrenzt. Das begrenzt automatisierte Angriffe; es ist keine Zusage, Angriffe anhand ihres KI-Einsatzes zu erkennen. Sitzungen sind begrenzt. Bankänderungen benötigen das aktuelle Passwort und lösen sofort einen allgemeinen Sicherheitshinweis ohne Bankdaten aus. E-Mail-Wechsel benötigt Passwort und Bestätigung der neuen Adresse.

Optional das kostenlose offizielle Plugin [Two Factor](https://wordpress.org/plugins/two-factor/) installieren und aktivieren, valide Verwaltungsadressen und Mailzustellung prüfen und `wp option update mnvtp_manager_2fa_required 1` setzen. Dann ist mindestens dessen E-Mail-Einmalcode für `mnvtp_manage`-Konten vorgeschrieben. Authenticator/Backupcodes können im Standard-WordPress-Profil eingerichtet werden. Ein geprüfter Wiederherstellungszugang muss bestehen. Der öffentliche Kontoname oder eine versteckte Login-URL ist kein Sicherheitsfaktor.

Regelmäßige Updates, getestete verschlüsselte Backups, sparsame Protokollierung und Prüfung der Drittplugins bleiben notwendig.


## Zählerdaten-API (0.13.1)

Native WordPress-Anwendungspasswörter über HTTPS, exakt eingeschränkte Quellenrolle und eine ausdrückliche Quelle-/Gebäude-/Gerätefreigabe sind Pflicht. Andere REST-Routen und Browser-/XML-RPC-Anmeldung bleiben für Quellen gesperrt. Validierung und Schreiben sind getrennt; Importe brauchen eine zusätzliche Freigabe und einen lesbaren unabhängigen Datenschlüssel. Kein SQLite-Upload, keine frei wählbare Abruf-URL oder serverseitige Ausführung von Eingabetexten.

Eingaben sind in Größe, Menge, Typ, Zeichenmenge, Einheit und Zeitangaben begrenzt. Ausgaben enthalten nur feste Statuscodes und Indizes. SQL-Werte/Bezeichner sind gebunden; Verwaltungsausgaben escaped, Änderungen nonce- und berechtigungsgeprüft. Antworten sind no-store/private, nosniff und restriktiv per CSP. Die Begrenzung auf 30 Anfragen/Benutzer und 60/IP je Minute ersetzt keine hostingseitige Abwehr von Authentifizierungsversuchen oder übergroßen Requests.

Reale Importe verwenden InnoDB-Transaktionen und gemeinsame Messstellen-Sperren mit manuellen Einträgen und Gerätewechseln. Ablesung, Historie, Paketreservierung und Herkunftsprotokoll werden gemeinsam bestätigt oder zurückgerollt. Ein Paket ist an seinen kanonischen HMAC gebunden (eigener HKDF-Kontext des unabhängigen Schlüsselrings, kein einfacher Klartext-Prüfhash der Messwerte); Wiederholungen verändern nichts, Wiederverwendung einer ID für andere Inhalte wird abgewiesen. Neuere Quelldaten können einen Stichtagswert korrigieren. Vorheriger vollständiger Datensatz und Ersatzwert werden mit unabhängigem Schlüssel und Historien-ID als authentifiziertem Kontext verschlüsselt. Ältere Quellenbeobachtungen setzen neuere Revisionen nicht zurück. Mehrdeutige vorhandene Ablesungen oder Vertragszuordnungen stoppen das Paket.

Historienwerte sind nur über eine zusätzliche mnvtp_manage-Prüfung lesbar. Keine öffentlichen Historienrouten. IDs, Verknüpfungen, Zeitangaben, Herkunft, Geräte-/Paket-Hashes und Zählerstände-Maßeinheiten bleiben als Metadaten abfragbar; Werte und Historien-Snapshots sind verschlüsselt. Ein vollständig übernommener Server oder schreibender Datenbankadministrator kann weiterhin Inhalte oder Rechte ändern. Diese Historie ist keine unabhängige unveränderbare Archivierung.

Prüfläufe schreiben keine fachlichen Daten, Historie oder Importprotokolle. Native Anwendungskennwort-Nutzungsmetadaten, atomare Sicherheitszähler und gegebenenfalls Begrenzungsereignisse sind ausgenommen. Zugangsdaten niemals in URLs, Skriptargumenten, öffentlichen Issues oder Logs ablegen.

Die separaten NAS-Werkzeuge rekonstruieren nur die SQLite-Datei aus einem abgeschlossenen Wochenmanifest und verifizieren jeden benötigten Block. Die Originaldaten, Rohlogs und das Delta-Repository bleiben unverändert. Unvollständige oder korrupte Pakete werden verworfen. Dauerhafte Skripte/Konfiguration/Status/Zugangsdaten liegen in einer geschützten Synology-Freigabe (0700/0600), die vorübergehende Arbeitskopie wird entfernt. HTTPS-Zertifikate werden geprüft, Weiterleitungen abgewiesen und Ausgaben auf Status/Statistik beschränkt. Datenschutz und bestehende Grenzen nativer WordPress-/SupportCandy-Daten gelten weiterhin. Einrichtung, Formate und genaue Grenzen: [API.md](https://github.com/tobelger/OpenMieterportal/blob/main/API.md).

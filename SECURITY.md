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

## Schlüssel und Bestand

Der Schlüsselring ist eine ausschließlich vom Betreiber bereitgestellte, **nur gelesene** Serverkonfiguration außerhalb aller öffentlichen Webverzeichnisse. Das Plugin erzeugt, ersetzt oder rotiert dort keine Dateien. `MNVTP_KEY_FILE` wird vor wp-settings.php gesetzt; alte `BPM_KEY_FILE`-Konfigurationen werden über einen expliziten Kompatibilitätsadapter übernommen. Keine Plugin-Dateien müssen bearbeitet werden.

Eine neue JSON-Datei (0600, übergeordneter Ordner 0700, keine Symlinks) enthält nur `{"active":"16 hex characters","keys":{"same key id":"base64 encoded random 32 byte key"}}`. Zufällige IDs und 32-Byte-Schlüssel mit einem vertrauenswürdigen Offline-Werkzeug erzeugen. **Keine WordPress-Salts speichern.** Schlüssel und verschlüsselte Daten separat sichern; Wiederherstellung testen.

Neue PDF-/Foto-Uploads werden ausschließlich mit AES-256-GCM verschlüsselt in der eigenen Tabelle `file_blobs` gespeichert. Es gibt keinen Dateipfad und keine öffentliche Medien-URL. Die Datenbank muss Pakete für eine verschlüsselte 15-MB-PDF (Base64/JSON-Overhead beachten, empfohlen mindestens 64 MB max_allowed_packet) aufnehmen können. Ein Fehler bricht den Upload ab, ohne Klartext-Fallback.

Vor der Übernahme einer alten Installation Datenbank, Dateien und Schlüssel verschlüsselt sichern und Wartungsmodus aktivieren. Alte v1-Kontoprofile müssen **vor dem Upgrade** mit der bisherigen Version in das unabhängige OMP2-Format migriert werden. Die neue Version verwendet keine Authentifizierungssalts, auch nicht als Fallback. Erst wenn alle Profile OMP2 sind, `legacy_auth_salt` aus dem Betreiber-Schlüsselring entfernen; die getrennt geschützte Wiederherstellungssicherung enthält weiterhin den alten Stand. Keine Salts aus Sicherungen in die neue Konfiguration zurückkopieren.

`wp openmieterportal security-migrate` bleibt als kompatibler CLI-Einstieg bestehen: verschlüsselt eigene Felder und Profile und übernimmt Bestandsdateien aus dem optionalen alten Privatverzeichnis in die verschlüsselte Datenbankablage. Diese Dateien werden nur gelesen, niemals dort verändert oder gelöscht. Prüfsummen und Länge werden vor und nach der Übernahme kontrolliert. Alte Dateikopien nach separater Sicherung und Bestandsprüfung vom Betreiber bereinigen. Neue Installationen benötigen keinen Dokumentenordner. Verschlüsselung bei neuer Installation vor der ersten Nutzung konfigurieren; bestehende Klartext-Daten werden nicht automatisch bei einem Seitenaufruf migriert.

Für Schlüsselrotation offline einen neuen zufälligen Schlüssel zum bestehenden Ring hinzufügen und als aktiv markieren; alte Datenschlüssel für bestehende Datensätze und Sicherungen behalten. Datei außerhalb WordPress atomar mit Modus 0600 ersetzen, dann im Wartungsmodus `wp openmieterportal security-migrate` ausführen. Der alte CLI-Befehl security-rotate meldet nur die Offline-Anleitung und verändert keine Schlüsseldatei.

AES-256-GCM verwendet zufällige 96-Bit-Nonces und 128-Bit-Tags. Der authentifizierte Kontext bleibt für ältere OMP2-Daten stabil und bindet Tabellenname/ID, Benutzer-ID oder Dateischlüssel. Manipulierte oder vertauschte Daten und fehlende Schlüssel werden abgewiesen. PDF-Auslieferung erfolgt erst nach Berechtigungs- und Integritätsprüfung aus dem Arbeitsspeicher.

Datenbank, ggf. ältere Privatdateien, Konfiguration und Schlüssel gehören zu einer Wiederherstellung. Eine reine Rückkehr zu alten PHP-Dateien ist keine Rücknahme der Datenmigration. Wiederherstellung und eigene/fremde Downloads mit synthetischen Konten prüfen. Sicherungen mit Schlüsseln getrennt offline verwahren; eine gemeinsame lokale Ablage ist keine getrennte Offline-Sicherung.

## Alte technische Kennungen

Klassen, neue Optionen, Metadaten, Aktionen, Rollen, Ressourcen und Tabellen tragen das eindeutige Präfix MNVTP_/mnvtp_. Bei alten Installationen bleiben physische bpm_-Tabellennamen wegen bestehender Datensätze und Zuordnungen erhalten. Ein einmaliger Adapter übernimmt Optionen und Profil-Metadaten idempotent; Legacy-Shortcodes und Konfigurationskonstanten bleiben ausdrücklich lesekompatibel. Diese Altkennungen werden bei Neuinstallationen nicht neu angelegt. Die verschlüsselten Kontextstrings bleiben absichtlich unverändert; eine Umbenennung würde Altbestände unlesbar machen.

## Anmeldung und Änderungen

Anmeldung, Aktivierung, schreibende Portalaktionen und Downloads werden zusätzlich zu vorhandenen WordPress-Schutzplugins begrenzt. Das begrenzt automatisierte Angriffe; es ist keine Zusage, Angriffe anhand ihres KI-Einsatzes zu erkennen. Sitzungen sind begrenzt. Bankänderungen benötigen das aktuelle Passwort und lösen sofort einen allgemeinen Sicherheitshinweis ohne Bankdaten aus. E-Mail-Wechsel benötigt Passwort und Bestätigung der neuen Adresse.

Optional das kostenlose offizielle Plugin [Two Factor](https://wordpress.org/plugins/two-factor/) installieren und aktivieren, valide Verwaltungsadressen und Mailzustellung prüfen und `wp option update mnvtp_manager_2fa_required 1` setzen. Dann ist mindestens dessen E-Mail-Einmalcode für `mnvtp_manage`-Konten vorgeschrieben. Authenticator/Backupcodes können im Standard-WordPress-Profil eingerichtet werden. Ein geprüfter Wiederherstellungszugang muss bestehen. Der öffentliche Kontoname oder eine versteckte Login-URL ist kein Sicherheitsfaktor.

Regelmäßige Updates, getestete verschlüsselte Backups, sparsame Protokollierung und Prüfung der Drittplugins bleiben notwendig.

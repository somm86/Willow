# Willow Symcon

Eigenständiges, inoffizielles PHP-Modul für IP-Symcon (Ziel: 9.1, Mindestversion in den Metadaten: 8.1). Es verwendet die Willow Cloud direkt. Home Assistant wird beim empfohlenen Anmeldeweg nur zur einmaligen Einrichtung bzw. bei einer erneuten Autorisierung benötigt; für den laufenden Datenabruf ist keine zusätzliche Software erforderlich. Für jeden Sensor wird eine Instanz mit eigener HTMLBox und Statusvariablen angelegt. Alle Cloud-Zugriffe laufen über ein Gateway. Die Sensorinstanzen übernehmen dessen Cache minütlich; sie erzeugen keine eigenen Cloud-Anfragen.

## Installation

**Empfohlen für SymBox:** In der Symcon-Verwaltungskonsole unter Kerninstanzen → Module Control → Hinzufügen die Repository-URL `https://github.com/somm86/Willow` eingeben.

1. Im Objektbaum eine Instanz `WillowGateway` (Alias `Willow Gateway`) erstellen.
2. Anmelden wie unten beschrieben. Der erste Sensorabruf erfolgt automatisch.
3. `WillowConfigurator` (Alias `Willow Konfigurator`) erstellen. Das vorhandene Gateway im Instanzauswahldialog auswählen und übernehmen.
4. Die gewünschten Pflanzen in der Konfiguratorliste erstellen. Alternativ `WillowSensor` manuell anlegen und Gateway und Sensor-ID eintragen.
5. Pro Sensor optional die Archivierung und automatische Benennung aktivieren. Die Variable `Pflanzenvisualisierung` als HTMLBox in der Visualisierung verwenden. Darstellung in IPSView muss am Client geprüft werden.

## Anmeldung – Schritt für Schritt

Der integrierte Einrichtungsassistent im Willow Gateway erklärt den bereits auf einem Zielsystem erfolgreich erprobten Access-Token-Import. Der Token muss zum eigenen Willow-Konto gehören. Die folgenden Schritte sind bei einer bereits funktionierenden Anmeldung nicht erneut erforderlich.

### 1. Willow in Home Assistant hinzufügen

Voraussetzungen: Home Assistant ab 2026.10, Willow-Konto und mindestens ein in der Willow-App gekoppelter Sensor.

- [Willow direkt hinzufügen](https://my.home-assistant.io/redirect/config_flow_start/?domain=willow) oder Einstellungen → Geräte & Dienste → Integration hinzufügen → Willow.
- Auf der Willow-Anmeldeseite mit dem eigenen Konto anmelden und den Zugriff bestätigen.
- Bei My Home Assistant die richtige Instanzadresse kontrollieren, auf **Link account** klicken und die Einrichtung abschließen. Erst fortfahren, wenn die Willow-Sensoren in Home Assistant angezeigt werden.

### 2. File Editor vorbereiten

Unter Home Assistant OS: Einstellungen → Apps (früher Add-ons) → File Editor. Bei Bedarf installieren. In der Konfiguration von File Editor unter `ignore_pattern` nur den Eintrag `.storage` entfernen, speichern und File Editor neu starten. Bei anderen Installationsarten einen lokalen Dateizugriff auf das eigene Home-Assistant-Konfigurationsverzeichnis nutzen.

### 3. Willow Access-Token kopieren

Im File Editor die Datei `.storage/core.config_entries` öffnen (auf Home Assistant OS üblicherweise `/config/.storage/core.config_entries`).

Nach `"domain": "willow"` suchen und im zugehörigen Eintrag unter `data → token → access_token` ausschließlich den Wert von `access_token` kopieren. Keine Anführungszeichen, keinen Home-Assistant-API-Token und keine anderen Zugangsdaten übernehmen. Die Datei nicht verändern oder weitergeben. Den Ordner danach wieder in File Editor ausblenden.

### 4. Token importieren

Im Willow Gateway Schritt 4 öffnen und den Token in das maskierte Feld **Willow Access-Token (aus Home Assistant)** einfügen. **Token importieren und Sensoren abrufen** anklicken. Der Token wird über die Willow-Profil-API geprüft, danach startet automatisch die Sensorabfrage. Bei erfolgreichem Abruf werden Verbindungsstatus und Sensoranzahl angezeigt. Das Formular kann bei Bedarf erneut geöffnet werden.

Client-ID, Client-Secret und Redirect-URI sind für diesen Weg nicht erforderlich. Das Abfrageintervall ist auf 15 Minuten voreingestellt. Bereits gespeicherte Einstellungen und Tokens bleiben bei Modulupdates unverändert.

### 5. Pflanzen anlegen

Eine Instanz **Willow Konfigurator** erstellen. Ist genau ein Willow Gateway vorhanden, wird dieses bei einer neuen Konfiguratorinstanz vorausgewählt; andernfalls das passende Gateway auswählen und übernehmen. Pflanzen in der Liste auswählen und erstellen. Name und Sensor-ID werden übernommen. Optional Archivierung und Gießhinweis konfigurieren.

Symcon fragt nun die Willow Cloud direkt ab. Home Assistant muss für die laufenden Datenabfragen nicht erreichbar sein; die dortige Verknüpfung nicht widerrufen, solange Symcon den zugehörigen Token nutzt. Bei HTTP 401/403 erneut autorisieren und einen gültigen Token importieren. Der reine Tokenimport enthält keinen Refresh-Token. Eine unbegrenzte Gültigkeit kann nicht garantiert werden.

### Alternative: eigene OAuth-Anwendung (Experten)

Nur für eine von Willow für Symcon freigegebene eigene Anwendung: Client-ID, ggf. Client-Secret und exakt registrierte HTTPS-Rücksprungadresse eingeben und übernehmen. Unter **Erweiterte Anmeldung** die OAuth-Anmelde-URL erzeugen, im Browser öffnen und nach der Autorisierung die vollständige Rücksprungadresse mit code und state lokal einfügen. Nur eine kontrollierte Rücksprungadresse verwenden; der State ist einmalig und zehn Minuten gültig.

Die Home-Assistant-Rücksprungadresse `https://my.home-assistant.io/redirect/oauth` ist **nicht** für die direkte Symcon-Anmeldung geeignet (Invalid state). Deshalb werden keine Home-Assistant-Anwendungsdaten als Symcon-OAuth-Konfiguration vorausgefüllt.

Tokens mit einer von Willow angegebenen Ablaufzeit werden bei vorhandenem Refresh-Token erneuert; ohne Ablaufzeit erfolgt ein Refresh erst bei HTTP 401/403. Ohne Refresh-Token ist erneute Anmeldung erforderlich. Keine Secrets werden in Debug-Ausgaben geschrieben. Zugangsdaten/Token liegen in Symcon-Eigenschaften bzw. -Attributen, nicht im Repository. Backups und administrative Zugänge schützen. Abmelden löscht lokale Tokens, widerruft aber keine Tokens bei Willow. Für ein anderes Konto ein separates Gateway anlegen, um alte Archivdaten nicht zu vermischen.

## Messwerte und Automationen

| Ident | Name | Einheit |
|---|---|---|
| Temperature | Temperatur | °C |
| Humidity | Luftfeuchtigkeit | % |
| Moisture | Bodenfeuchtigkeit | % |
| Light | Lichtintensität | lx |
| Battery | Batteriestand | % (gerundet) |
| Plant | Pflanzenname | Text |
| Location | Standort | Text |
| DeviceID | Sensor-ID | Text |
| Firmware | Firmware | Text |
| LastReading | Letzte Messung | Unix-Zeit |
| Online | Messwerte aktuell | Boolean |
| NeedsWater | Gießen empfohlen | Boolean |
| Info | Messstatus | Text |
| Dashboard | Pflanzenvisualisierung | HTMLBox |

Der Gießhinweis wird bei einer aktuellen, vollständigen Messung unterhalb des konfigurierbaren Grenzwerts (standardmäßig 30 %) aktiviert. Das ist ein frei einstellbarer Richtwert, keine artspezifische Willow-Empfehlung. `Online` ist eine abgeleitete Aussage über die Aktualität der Daten (standardmäßig maximal sechs Stunden alt), kein vom Gerät gemeldeter Online-Status. Bei fehlenden Feldern und API-Ausfällen bleiben vorhandene Werte erhalten. Noch nie empfangene Statusvariablen können in Symcon initial 0 anzeigen; `Online` ist dann false und die HTMLBox zeigt einen Strich. Vor Automationen immer `Online` prüfen. Historische Daten der Willow Cloud werden nicht importiert; der Archive Handler zeichnet lokale Wertänderungen ab Aktivierung auf. Das Archiv-Optionsfeld aktiviert die Protokollierung; ein späteres Deaktivieren der Option schaltet bereits eingerichtetes Logging nicht automatisch ab (im Archive Handler ändern).

**Archiv-Verdichtung:** Wenn die Archivierung aktiviert ist, kann pro Sensor zusätzlich „Verdichten: Werte nach 6 Monaten löschen“ aktiviert werden. Die Option ist standardmäßig aus, um bei Modulupdates keine vorhandenen Archivdaten ungefragt zu löschen. Sie setzt im Archive Handler für alle fünf Messwerte eine Löschregel mit Monatsversatz 6 und Typ 7. Bereits vorhandene ältere Archivdaten sind ebenfalls betroffen; die Reaggregation startet bei einer Regeländerung. Andere Monatsversätze bleiben unverändert. Beim Abwählen der Option (oder der Archivierung) wird eine vom Modul gesetzte Regel zurückgenommen und gegebenenfalls die zuvor vorhandene Regel am selben Monatsversatz wiederhergestellt. Manuell vorhandene, identische Löschregeln werden nicht entfernt. Gelöschte Daten können hierdurch nicht zurückgeholt werden. Keine automatische Bewässerungssteuerung.

## Prüfung und Grenzen

PHP-Lint und lokale Tests mit synthetischen API-Antworten: `php libs/tests/check.php`. Keine echte Symcon-Installation oder Willow-Konto in der Testumgebung. OAuth-Registrierung, Live-API, Instanzerstellung, Archivierung und IPSView-Darstellung müssen auf dem Zielsystem verifiziert werden. Keine automatische Cloud-Historie, keine lokale Sensoranbindung.

Referenzen: https://www.home-assistant.io/integrations/willow/ ; https://github.com/PlantWithWillow/pywillow ; https://github.com/home-assistant/core/tree/dev/homeassistant/components/willow ; https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/ . Eigenständige PHP-Implementierung anhand des öffentlich dokumentierten API-Vertrags. Nicht mit Willow oder Symcon verbunden.

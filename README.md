# Willow Symcon

Eigenständiges, inoffizielles PHP-Modul für IP-Symcon (Ziel: 9.1, Mindestversion in den Metadaten: 8.1). Es verwendet die Willow Cloud direkt. Home Assistant wird beim empfohlenen Anmeldeweg nur zur einmaligen Einrichtung bzw. bei einer erneuten Autorisierung benötigt; für den laufenden Datenabruf ist keine zusätzliche Software erforderlich. Für jeden Sensor wird eine Instanz mit eigener HTMLBox und Statusvariablen angelegt. Alle Cloud-Zugriffe laufen über ein Gateway. Die Sensorinstanzen übernehmen dessen Cache minütlich; sie erzeugen keine eigenen Cloud-Anfragen.

## Installation

**Empfohlen für SymBox:** In der Symcon-Verwaltungskonsole unter Kerninstanzen → Module Control → Hinzufügen die Repository-URL `https://github.com/somm86/Willow` eingeben.

1. Im Objektbaum eine Instanz `WillowGateway` (Alias `Willow Gateway`) erstellen.
2. Anmelden wie unten beschrieben. Der erste Sensorabruf erfolgt automatisch.
3. `WillowConfigurator` (Alias `Willow Konfigurator`) erstellen. Das vorhandene Gateway im Instanzauswahldialog auswählen und übernehmen.
4. Die gewünschten Pflanzen in der Konfiguratorliste erstellen. Alternativ `WillowSensor` manuell anlegen und Gateway und Sensor-ID eintragen.
5. Pro Sensor optional die Archivierung und automatische Benennung aktivieren. Die Variable `Pflanzenvisualisierung` als HTMLBox in der Visualisierung verwenden. Darstellung in IPSView muss am Client geprüft werden.
6. Für die gemeinsame Anzeige aller Pflanzen die Variable **Pflanzenübersicht** unter dem Willow Gateway als HTMLBox in die Visualisierung aufnehmen. Sie wird automatisch angelegt und aktualisiert; keine zusätzliche Instanz erforderlich.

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

## Zentrale Pflanzenübersicht

Ab Build 7 besitzt jedes Willow Gateway automatisch eine HTMLBox-Variable **Pflanzenübersicht** (Ident `PlantsOverview`). Sie zeigt alle in diesem Willow-Konto gekoppelten Pflanzen, einschließlich noch nicht in Symcon angelegter Sensoren.

- Pflanze, Standort, Bodenfeuchtigkeit, Temperatur, Luftfeuchtigkeit, Lichtintensität, Batteriestand, letzte Messung und Status.
- Übersichtszähler für Pflanzen, Gießhinweise, niedrigen Batteriestand und nicht aktuelle bzw. unvollständige Messungen.
- Pflanzen mit aktuellen Warnwerten zuerst, danach Pflanzen mit unvollständigen oder veralteten Daten, anschließend alphabetisch. Die Schwellen werden von zugeordneten WillowSensor-Instanzen übernommen (ohne Sensorinstanz: 30 % Bodenfeuchtigkeit, 20 % Batterie und sechs Stunden maximale Messwertalterung).
- Farbige Balken für Bodenfeuchtigkeit und Batterie; der kleine Grenzstrich markiert die jeweilige Warnschwelle. Die Übersicht löst selbst keine Push-Meldungen aus.
- Fehlende oder ungültige aktuelle Felder erscheinen als Strich (nicht als 0). Bei fehlender Cloud-Verbindung oder veralteten Messungen werden zuletzt im Gateway-Cache verfügbare Werte als nicht aktuell dargestellt und keine Warnwerte gezählt.
- Automatische Aktualisierung aus dem vorhandenen Gateway-Cache nach dem Cloud-Abruf und einmal pro Minute. Keine zusätzliche Willow-API-Abfrage; Änderungen der Sensor-Grenzwerte werden beim nächsten Abgleich sichtbar. Die Darstellung verwendet eine kompakte Tabelle mit Mobilansicht, soweit der jeweilige HTMLBox-Client das CSS unterstützt.

Ab Build 8 wird die Übersicht nach Instanzerstellung, Modulreload oder Systemstart verzögert aufgebaut. Solange der Symcon-Kernel noch nicht bereit ist, erfolgt kein Zugriff auf andere Sensorinstanzen. Noch nicht verfügbare Sensorinstanzen werden übersprungen; ihre individuellen Schwellen werden beim nächsten Abgleich übernommen. Der erste Aufbau wird zehn Sekunden nach dem Übernehmen der Einstellungen versucht (bei längerem Systemstart entsprechend später). Ein zusätzlicher Lifecycle-Regressionstest liegt unter `php libs/tests/startup.php`.

Zum Einrichten einfach Modul aktualisieren, unter dem Gateway die Variable **Pflanzenübersicht** öffnen oder in IPSView bzw. die Symcon-Visualisierung als HTMLBox einfügen. Bestehende einzelne Pflanzenvisualisierungen, Warnungen und Archivierung bleiben unverändert. Bei mehreren Willow-Konten wird je Gateway eine eigene Übersicht angelegt.

## Interaktive Archivdiagramme (ab Build 9)

In der Einzelvisualisierung und der zentralen Pflanzenübersicht auf einen der fünf Messwerte klicken bzw. tippen. Das Diagramm öffnet sich innerhalb der jeweiligen HTMLBox.

* 24 Stunden (15-Minuten-Mittelwerte), 7 Tage (Stundenmittelwerte), 30 Tage und 6 Monate (Tagesmittelwerte).
* Mit +/− bzw. Mausrad oder Zweifingergeste zoomen; mit Pfeil-Schaltflächen im Diagramm oder durch Ziehen verschieben. Ein Punkt zeigt bei Berührung/Überfahren Datum und Archivmittelwert. „Zeitraum“ setzt den Zoom zurück.
* Die individuell eingestellten Bodenfeuchte- und Batterieschwellen werden als gestrichelte Linie angezeigt. Fehlende Messintervalle werden nicht durch Nullen ersetzt.
* Die Archivierung kann pro Sensor aktiviert werden. Auch bereits manuell im Archive Handler aktiviertes Logging wird genutzt. Bei keinem Logging, fehlenden Daten oder ungültigem Archivtyp erscheint ein Hinweis. Bereits durch die Verdichtung gelöschte Werte sind nicht wiederherstellbar.
* Keine externen Chart-Bibliotheken, keine zusätzlichen Willow-Cloud-Abfragen, keine WebHooks. Archivdaten werden nach dem Modulstart verzögert (10–29 Sekunden, erst im ready-Zustand) und anschließend alle 15 Minuten in einer versteckten Sensorvariable zwischengespeichert. Die HTMLBoxen übernehmen den Cache beim nächsten minütlichen Abgleich. Nur konfigurierte Symcon-Sensoren können eine Archivhistorie haben.
* In IPSView bei beiden HTMLBoxen **HTML Renderer → Browser des Clients** auswählen. Die Diagramme verwenden JavaScript im HTML-Inhalt. Die Ansicht versucht, beim Aktualisieren der HTMLBox den zuletzt geöffneten Graphen und Zoom über den Sitzungsspeicher wiederherzustellen (sofern vom jeweiligen Client unterstützt). Die tatsächliche Ausführung im IPSView-Client muss geprüft werden.

Regressionstests: `php libs/tests/history.php` (Archiv-Mock), `php libs/tests/check.php`, `php libs/tests/startup.php` und `node libs/tests/charts.js` (JavaScript mit simuliertem DOM).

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
| BatteryLow | Batterie schwach | Boolean |
| Info | Messstatus | Text |
| Dashboard | Pflanzenvisualisierung | HTMLBox |

Der Gießhinweis wird bei einer aktuellen, vollständigen Messung unterhalb des konfigurierbaren Grenzwerts (standardmäßig 30 %) aktiviert. Das ist ein frei einstellbarer Richtwert, keine artspezifische Willow-Empfehlung. `Online` ist eine abgeleitete Aussage über die Aktualität der Daten (standardmäßig maximal sechs Stunden alt), kein vom Gerät gemeldeter Online-Status. Bei fehlenden Feldern und API-Ausfällen bleiben vorhandene Werte erhalten. Noch nie empfangene Statusvariablen können in Symcon initial 0 anzeigen; `Online` ist dann false und die HTMLBox zeigt einen Strich. Vor Automationen immer `Online` prüfen. Historische Daten der Willow Cloud werden nicht importiert; der Archive Handler zeichnet lokale Wertänderungen ab Aktivierung auf. Das Archiv-Optionsfeld aktiviert die Protokollierung; ein späteres Deaktivieren der Option schaltet bereits eingerichtetes Logging nicht automatisch ab (im Archive Handler ändern).

### Push-Benachrichtigungen pro Pflanze

1. Die jeweilige **Willow Sensor**-Instanz öffnen und den Abschnitt **Benachrichtigungen** ausklappen.
2. Grenzwerte setzen: Bodenfeuchtigkeit (standardmäßig 30 %; bestehende Einstellung bleibt erhalten) und Batteriestand (standardmäßig 20 %). Beide Warnungen lassen sich unabhängig voneinander aktivieren.
3. Unter **Empfänger-Visualisierung** die Kachel- oder WebFront-Visualisierung auswählen, der das Smartphone in der Symcon-Kerninstanz **Notification Control** zugeordnet ist. Eine gültige Symcon-Subskription und die Registrierung der mobilen App sind Voraussetzung.
4. Änderungen übernehmen und auf **Testbenachrichtigung senden** klicken. Den tatsächlichen Empfang auf dem Smartphone überprüfen.

Beispiel: „Willow: Gießen — Monstera: Bodenfeuchtigkeit 24,0 % (Grenzwert 30 %). Bitte gießen.“ Die Meldungen enthalten den Pflanzennamen, aktuellen Messwert und Grenzwert.

Eine Meldung wird je Warnung und Sensor nur einmal pro Unterschreitung angefordert, auch wenn der Wert bei der Aktivierung schon unter dem Grenzwert liegt. Erst eine gültige Messung am oder über dem Grenzwert setzt die Warnung zurück. Der Zustand bleibt bei Neustarts erhalten. Ein fehlgeschlagener Versand wird bei weiterhin gültigen und zu niedrigen Messwerten frühestens nach 15 Minuten erneut versucht. Fehlende, unplausible, veraltete oder ältere Messwerte lösen keine Meldung aus und setzen keine Warnung zurück. Der Batteriestand wird wie die Anzeige auf ganze Prozent gerundet. Die Variable `BatteryLow` ist bei einem gültigen, aktuellen Batteriestand unterhalb des Grenzwertes true; sie ist unabhängig von der Push-Aktivierung. Bei fehlendem oder veraltetem Messwert ist sie false. Für Automationen immer die Aktualität der Daten berücksichtigen. Keine zusätzlichen Cloud-Abfragen; die Prüfung erfolgt beim bestehenden minütlichen Sensorabgleich mit dem Gateway-Cache.

Beide Push-Warnungen sind nach der Installation bzw. dem Update zunächst deaktiviert, bis sie gezielt aktiviert und ein Empfänger gewählt wurde. Die Testnachricht beeinflusst die Warnzustände nicht. Symcon übergibt die Nachrichten an die für die gewählte Visualisierung registrierten Geräte; die tatsächliche Zustellung hängt von der App und dem Push-Dienst ab.

**Archiv-Verdichtung:** Wenn die Archivierung aktiviert ist, kann pro Sensor zusätzlich „Verdichten: Werte nach 6 Monaten löschen“ aktiviert werden. Die Option ist standardmäßig aus, um bei Modulupdates keine vorhandenen Archivdaten ungefragt zu löschen. Sie setzt im Archive Handler für alle fünf Messwerte eine Löschregel mit Monatsversatz 6 und Typ 7. Bereits vorhandene ältere Archivdaten sind ebenfalls betroffen; die Reaggregation startet bei einer Regeländerung. Andere Monatsversätze bleiben unverändert. Beim Abwählen der Option (oder der Archivierung) wird eine vom Modul gesetzte Regel zurückgenommen und gegebenenfalls die zuvor vorhandene Regel am selben Monatsversatz wiederhergestellt. Manuell vorhandene, identische Löschregeln werden nicht entfernt. Gelöschte Daten können hierdurch nicht zurückgeholt werden. Keine automatische Bewässerungssteuerung.

## Prüfung und Grenzen

PHP-Lint und lokale Tests mit synthetischen API-Antworten: `php libs/tests/check.php`. Keine echte Symcon-Installation oder Willow-Konto in der Testumgebung. OAuth-Registrierung, Live-API, Instanzerstellung, Archivierung und IPSView-Darstellung müssen auf dem Zielsystem verifiziert werden. Keine automatische Cloud-Historie, keine lokale Sensoranbindung.

Referenzen: https://www.home-assistant.io/integrations/willow/ ; https://github.com/PlantWithWillow/pywillow ; https://github.com/home-assistant/core/tree/dev/homeassistant/components/willow ; https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/ . Eigenständige PHP-Implementierung anhand des öffentlich dokumentierten API-Vertrags. Nicht mit Willow oder Symcon verbunden.

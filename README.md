# Willow Symcon

Eigenständiges, inoffizielles PHP-Modul für IP-Symcon (Ziel: 9.1, Mindestversion in den Metadaten: 8.1). Es verwendet die Willow Cloud direkt, ohne Home Assistant, Python oder Docker. Für jeden Sensor wird eine Instanz mit eigener HTMLBox und Statusvariablen angelegt. Alle Cloud-Zugriffe laufen über ein Gateway. Die Sensorinstanzen übernehmen dessen Cache minütlich; sie erzeugen keine eigenen Cloud-Anfragen.

## Installation

**Empfohlen für SymBox:** In der Symcon-Verwaltungskonsole unter Kerninstanzen → Module Control → Hinzufügen die Repository-URL `https://github.com/somm86/Willow` eingeben.

1. Im Objektbaum eine Instanz `WillowGateway` (Alias `Willow Gateway`) erstellen.
2. Anmelden wie unten beschrieben. Der erste Sensorabruf erfolgt automatisch.
3. `WillowConfigurator` (Alias `Willow Konfigurator`) erstellen. Das vorhandene Gateway im Instanzauswahldialog auswählen und übernehmen.
4. Die gewünschten Pflanzen in der Konfiguratorliste erstellen. Alternativ `WillowSensor` manuell anlegen und Gateway und Sensor-ID eintragen.
5. Pro Sensor optional die Archivierung und automatische Benennung aktivieren. Die Variable `Pflanzenvisualisierung` als HTMLBox in der Visualisierung verwenden. Darstellung in IPSView muss am Client geprüft werden.

## OAuth2 / Anmeldung – wichtiger offener Punkt

Willow benötigt eine registrierte OAuth-Anwendung. Das Home-Assistant-Projekt hat eigene Client-Zugangsdaten; diese werden hier bewusst nicht mitgeliefert. Eine für Symcon freigegebene Client-ID, ggf. ein Client-Secret und eine exakt passende HTTPS-Redirect-URI müssen vom Anbieter bereitgestellt bzw. genehmigt werden. Ob und wie Willow dies für Drittanwendungen anbietet, ist noch nicht bestätigt. Ansprechpartner: https://plantwithwillow.com/ . Die normale Willow-E-Mail und das Passwort sind allein nicht ausreichend.

* Client-ID, Client-Secret (falls erforderlich) und registrierte HTTPS-Rücksprungadresse eintragen und übernehmen.
* **Bei Willow anmelden** auswählen. Symcon öffnet die Willow-Anmeldeseite im Browser. Scope: `read`.
* Die vollständige zurückgeleitete URL mit `code` und `state` aus der Browseradressleiste in das Feld **Vollständige Rücksprungadresse** einfügen und **Anmeldung abschließen und Sensoren abrufen** wählen. Es wird kein öffentlich erreichbarer Symcon-Webhook benötigt; die registrierte Redirect-URI muss aber gültig sein und darf den Code nicht an unbeteiligte Dritte senden. Keine Rücksprungadresse verwenden, die man nicht kontrolliert. Der State ist einmalig und zehn Minuten gültig.
* Alternativ einen rechtmäßig erhaltenen gültigen Willow-Access-Token lokal über **Token importieren** eingeben. Der Token wird über die Profil-API geprüft. Beim reinen Tokenimport gibt es keinen Refresh-Token; bei Ablauf erneut importieren.
* Nach erfolgreichem Login oder Tokenimport startet der erste Sensorabruf automatisch. Bei Bedarf **Daten jetzt aktualisieren** verwenden. Standardintervall 15 Minuten (min. 5 Minuten).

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

Der Gießhinweis wird bei einer aktuellen, vollständigen Messung unterhalb des konfigurierbaren Grenzwerts (standardmäßig 30 %) aktiviert. Das ist ein frei einstellbarer Richtwert, keine artspezifische Willow-Empfehlung. `Online` ist eine abgeleitete Aussage über die Aktualität der Daten (standardmäßig maximal sechs Stunden alt), kein vom Gerät gemeldeter Online-Status. Bei fehlenden Feldern und API-Ausfällen bleiben vorhandene Werte erhalten. Noch nie empfangene Statusvariablen können in Symcon initial 0 anzeigen; `Online` ist dann false und die HTMLBox zeigt einen Strich. Vor Automationen immer `Online` prüfen. Historische Daten der Willow Cloud werden nicht importiert; der Archive Handler zeichnet lokale Wertänderungen ab Aktivierung auf. Das Archiv-Optionsfeld aktiviert die Protokollierung; ein späteres Deaktivieren der Option schaltet bereits eingerichtetes Logging nicht automatisch ab (im Archive Handler ändern). Keine automatische Bewässerungssteuerung.

## Prüfung und Grenzen

PHP-Lint und lokale Tests mit synthetischen API-Antworten: `php libs/tests/check.php`. Keine echte Symcon-Installation oder Willow-Konto in der Testumgebung. OAuth-Registrierung, Live-API, Instanzerstellung, Archivierung und IPSView-Darstellung müssen auf dem Zielsystem verifiziert werden. Keine automatische Cloud-Historie, keine lokale Sensoranbindung.

Referenzen: https://www.home-assistant.io/integrations/willow/ ; https://github.com/PlantWithWillow/pywillow ; https://github.com/home-assistant/core/tree/dev/homeassistant/components/willow ; https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/ . Eigenständige PHP-Implementierung anhand des öffentlich dokumentierten API-Vertrags. Nicht mit Willow oder Symcon verbunden.

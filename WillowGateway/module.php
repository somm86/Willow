<?php
require_once __DIR__.'/../libs/Willow.php';
require_once __DIR__.'/../libs/Overview.php';
class WillowGateway extends IPSModule
{
    public function Create() {
        parent::Create();
        $this->RegisterPropertyInteger('Interval', 15);
        $this->RegisterPropertyString('ClientID', '');
        $this->RegisterPropertyString('ClientSecret', '');
        $this->RegisterPropertyString('RedirectURI', '');
        foreach (['Token','Pending','Snapshot','AccountID'] as $p) $this->RegisterAttributeString($p, '');
        $this->RegisterVariableBoolean('CloudOK','Cloud erreichbar','~Switch',10);
        $this->RegisterVariableString('Account','Willow-Konto','',20);
        $this->RegisterVariableInteger('Count','Sensoren','',30);
        $this->RegisterVariableInteger('LastUpdate','Letzter erfolgreicher Abruf','~UnixTimestamp',40);
        $this->RegisterVariableString('Info','Status','',50);
        $this->RegisterVariableString('PlantsOverview','Pflanzenübersicht','~HTMLBox',60);
        $this->RegisterTimer('Poll',0,'WILLOWG_Update($_IPS["TARGET"]);');
        $this->RegisterTimer('Overview',0,'WILLOWG_RunOverviewTimer($_IPS["TARGET"]);');
    }
    public function ApplyChanges() {
        parent::ApplyChanges();
        $this->SetTimerInterval('Poll', $this->ReadAttributeString('Token') === '' ? 0 : max(5,min(1440,$this->ReadPropertyInteger('Interval')))*60000);
        if ($this->ReadAttributeString('Token') === '') { $this->SetValue('CloudOK',false); $this->SetValue('Info','Anmeldung erforderlich'); $this->SetStatus(201); }
        else { $this->SetStatus(102); }
        // ApplyChanges is also called while other module interfaces are being created.
        // Never access other sensor instances synchronously here, even on a module reload.
        $this->SetTimerInterval('Overview',10000);
    }
    private function locked(callable $fn) {
        $key = 'WillowGateway_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($key,1000)) throw new RuntimeException('Willow verarbeitet bereits eine Anfrage.');
        try { return $fn(); } finally { IPS_SemaphoreLeave($key); }
    }
    private function config(): array {
        $id = trim($this->ReadPropertyString('ClientID')); $secret = $this->ReadPropertyString('ClientSecret'); $redirect = trim($this->ReadPropertyString('RedirectURI'));
        $u = parse_url($redirect);
        if ($id === '' || !is_array($u) || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['fragment']) || isset($u['user']) || isset($u['pass'])) throw new RuntimeException('Client-ID und registrierte HTTPS-Rücksprungadresse eintragen und übernehmen.');
        return ['client_id'=>$id,'client_secret'=>$secret,'redirect_uri'=>$redirect];
    }
    public function StartLogin(): string {
        return $this->locked(function(){
            $cfg = $this->config(); $state = bin2hex(random_bytes(32));
            $this->WriteAttributeString('Pending',WillowSupport::json(['state'=>$state,'until'=>time()+600,'configHash'=>hash('sha256',WillowSupport::json($cfg))]));
            return WillowSupport::BASE.'/oauth/authorize/?'.http_build_query(['client_id'=>$cfg['client_id'],'redirect_uri'=>$cfg['redirect_uri'],'response_type'=>'code','scope'=>'read','state'=>$state], '', '&', PHP_QUERY_RFC3986);
        });
    }
    public function CompleteLogin(string $callback): string {
        $result = $this->locked(function() use ($callback) {
            $cfg = $this->config(); $pending = WillowSupport::decode($this->ReadAttributeString('Pending') ?: '{}');
            $parts = parse_url(trim($callback)); $expected = parse_url($cfg['redirect_uri']);
            if (!is_array($parts)) throw new RuntimeException('Ungültige Rücksprungadresse');
            foreach (['scheme','host','port','path'] as $k) if (($parts[$k] ?? '') !== ($expected[$k] ?? '')) throw new RuntimeException('Rücksprungadresse stimmt nicht überein');
            parse_str($parts['query'] ?? '',$q); parse_str($expected['query'] ?? '',$expectedQuery);
            foreach ($expectedQuery as $k=>$v) if (($q[$k] ?? null) !== $v) throw new RuntimeException('Rücksprungadresse stimmt nicht überein');
            if (!is_string($q['state'] ?? null) || !is_string($pending['state'] ?? null) || !hash_equals($pending['state'],$q['state']) || ($pending['until'] ?? 0)<time() || ($pending['configHash'] ?? '') !== hash('sha256',WillowSupport::json($cfg))) throw new RuntimeException('OAuth-State fehlt, ist abgelaufen oder ungültig. Anmeldung neu starten.');
            $this->WriteAttributeString('Pending','');
            if (!is_string($q['code'] ?? null) || $q['code']==='') throw new RuntimeException('Willow hat keinen Autorisierungscode geliefert');
            $t = WillowSupport::request('/oauth/token/','',$cfg+['grant_type'=>'authorization_code','code'=>$q['code']]);
            $this->acceptToken($this->normalizeToken($t));
            return 'Anmeldung erfolgreich.';
        });
        return $result.' '.$this->Update();
    }
    public function ImportToken(string $token): string {
        $result = $this->locked(function() use ($token){ $this->acceptToken($this->normalizeToken(['access_token'=>trim($token)])); return 'Token geprüft und gespeichert.'; });
        return $result.' '.$this->Update();
    }
    private function normalizeToken(array $t, array $old=[]): array {
        if (!is_string($t['access_token'] ?? null) || trim($t['access_token']) === '') throw new RuntimeException('Kein Access-Token erhalten');
        return ['access_token'=>$t['access_token'],'refresh_token'=>is_string($t['refresh_token'] ?? null)?$t['refresh_token']:($old['refresh_token'] ?? ''),'expires_at'=>isset($t['expires_in']) && is_numeric($t['expires_in']) ? time()+max(0,(int)$t['expires_in']) : 0];
    }
    private function acceptToken(array $t): void {
        $p = WillowSupport::request('/api/v1/profiles/short/',$t['access_token']);
        if (!isset($p['id'])) throw new RuntimeException('Willow-Profil ohne Konto-ID');
        $old = $this->ReadAttributeString('AccountID');
        if ($old !== '' && $old !== (string)$p['id']) throw new RuntimeException('Anderes Willow-Konto. Bitte separates Gateway anlegen.');
        $this->WriteAttributeString('AccountID',(string)$p['id']);
        $this->WriteAttributeString('Token',WillowSupport::json($t));
        $this->SetValue('Account',(string)($p['username'] ?? 'Willow'));
        $this->SetValue('Info','Angemeldet – Datenabruf ausstehend'); $this->SetTimerInterval('Poll',max(5,min(1440,$this->ReadPropertyInteger('Interval')))*60000); $this->SetStatus(102);
    }
    private function refresh(array $t): array {
        if (empty($t['refresh_token'])) throw new RuntimeException('Erneute Anmeldung erforderlich',401);
        $cfg = $this->config(); unset($cfg['redirect_uri']);
        $new = $this->normalizeToken(WillowSupport::request('/oauth/token/','',$cfg+['grant_type'=>'refresh_token','refresh_token'=>$t['refresh_token']]),$t);
        $this->WriteAttributeString('Token',WillowSupport::json($new)); return $new;
    }
    public function Logout(): void {
        $this->locked(function(){ $this->WriteAttributeString('Token',''); $this->WriteAttributeString('Pending',''); $this->SetTimerInterval('Poll',0); $this->SetValue('CloudOK',false); $this->SetValue('Info','Abgemeldet – letzte Messwerte bleiben erhalten'); $this->SetStatus(201); });
        $this->RefreshOverview();
    }
    public function Update(): string {
        try { return $this->locked(function(){
            try {
                $t = WillowSupport::decode($this->ReadAttributeString('Token') ?: '{}');
                if (empty($t['access_token'])) throw new RuntimeException('Anmeldung erforderlich',401);
                $refreshed = false;
                if ($t['expires_at'] > 0 && $t['expires_at'] <= time()+60) { $t = $this->refresh($t); $refreshed = true; }
                try { $rows = WillowSupport::request('/api/v1b/sensor/paired/',$t['access_token']); }
                catch (RuntimeException $e) { if (!in_array($e->getCode(),[401,403],true) || $refreshed || empty($t['refresh_token'])) throw $e; $t = $this->refresh($t); $rows = WillowSupport::request('/api/v1b/sensor/paired/',$t['access_token']); }
                $devices = WillowSupport::normalize($rows);
                $this->WriteAttributeString('Snapshot',WillowSupport::json(['devices'=>$devices,'fetched'=>time()]));
                $this->SetValue('Count',count($devices)); $this->SetValue('LastUpdate',time()); $this->SetValue('CloudOK',true); $this->SetValue('Info','Daten erfolgreich aktualisiert'); $this->SetStatus(102);
                return 'Aktualisiert: '.count($devices).' Sensor(en)';
            } catch (Throwable $e) {
                $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Interner Fehler beim Datenabruf';
                $this->SetValue('CloudOK',false); $this->SetValue('Info',$msg); $this->SetStatus(in_array($e->getCode(),[401,403],true)?201:202); return $msg;
            }
        }); } catch (Throwable $e) { return 'Eine Aktualisierung läuft bereits.'; }
        finally { $this->RefreshOverview(); }
    }
    public function GetSnapshot(): string {
        $s = WillowSupport::decode($this->ReadAttributeString('Snapshot') ?: '{}');
        $s['cloud'] = GetValue($this->GetIDForIdent('CloudOK')) && (time()-($s['fetched'] ?? 0) <= max(900, $this->ReadPropertyInteger('Interval')*120+120));
        return WillowSupport::json($s);
    }
    public function RunOverviewTimer(): void {
        // Keep retrying at the initial interval until all kernel components are initialized.
        if (IPS_GetKernelRunlevel() !== KR_READY) return;
        $this->SetTimerInterval('Overview',60000);
        $this->RefreshOverview();
    }
    // Render cache only: no extra network calls, even when threshold settings change.
    public function RefreshOverview(): string {
        if (IPS_GetKernelRunlevel() !== KR_READY) return 'Pflanzenübersicht wird nach dem Systemstart aktualisiert.';
        try {
            $settings = [];
            $instances = IPS_GetInstanceListByModuleID(WillowSupport::SENSOR);
            sort($instances,SORT_NUMERIC);
            foreach ($instances as $instance) {
                try {
                    if (!IPS_InstanceExists($instance)) continue;
                    $info = @IPS_GetInstance($instance);
                    if (!is_array($info) || !isset($info['InstanceStatus'])
                        || in_array($info['InstanceStatus'],[IS_CREATING,IS_DELETING,IS_NOTCREATED],true)) continue;
                    // During a library reload an otherwise registered instance can still lack
                    // its interface. Read defensively, and try again on the next timer tick.
                    $raw = @IPS_GetConfiguration($instance);
                    if (!is_string($raw) || $raw === '') continue;
                    $cfg = WillowSupport::decode($raw);
                    if ((int)($cfg['GatewayID'] ?? 0) !== $this->InstanceID) continue;
                    $sensor = (string)($cfg['SensorID'] ?? '');
                    if ($sensor === '' || isset($settings[$sensor])) continue;
                    // Configuration of the corresponding sensor overrides the defaults.
                    // Do not associate a cached history from an instance whose sensor assignment changed.
                    if (($info['InstanceStatus'] ?? null) === 203) continue;
                    $settings[$sensor] = ['water'=>$cfg['WaterThreshold'] ?? 30, 'battery'=>$cfg['BatteryThreshold'] ?? 20, 'maxAge'=>$cfg['MaxAgeHours'] ?? 6, 'configured'=>true];
                    $historyID = @IPS_GetObjectIDByIdent('HistoryData',$instance);
                    if (is_int($historyID) && $historyID > 0) {
                        $history = @GetValue($historyID);
                        if (is_string($history)) $settings[$sensor]['history'] = WillowHistory::cache($history,$this->InstanceID.':'.$sensor);
                    }
                } catch (Throwable $e) { /* A missing sensor instance must not prevent the overview. */ }
            }
            $snapshot = WillowSupport::decode($this->GetSnapshot());
            $html = WillowOverview::render($snapshot,$settings,time(),$this->ReadAttributeString('Token') !== '','gateway_'.$this->InstanceID);
            if (GetValue($this->GetIDForIdent('PlantsOverview')) !== $html) $this->SetValue('PlantsOverview',$html);
            return 'Pflanzenübersicht aktualisiert.';
        } catch (Throwable $e) {
            $this->SendDebug('Pflanzenübersicht','Darstellung fehlgeschlagen: '.$e->getMessage(),0);
            $this->SetValue('PlantsOverview','<div style="padding:12px;color:#e5bb83">Pflanzenübersicht konnte nicht aktualisiert werden.</div>');
            return 'Pflanzenübersicht konnte nicht aktualisiert werden.';
        }
    }
    public function ReloadSetup(): void { $this->ReloadForm(); }
    public function GetConfigurationForm(): string {
        $ready = false;
        try { $this->config(); $ready = true; } catch (Throwable $e) { /* Optional own OAuth application. */ }
        $loggedIn = $this->ReadAttributeString('Token') !== '';
        $cloud = $loggedIn && (bool)GetValue($this->GetIDForIdent('CloudOK'));
        $count = (int)GetValue($this->GetIDForIdent('Count'));
        $status = $cloud ? 'Verbunden – '.$count.' Sensor(en) beim letzten erfolgreichen Abruf' : ($loggedIn ? 'Token gespeichert – Verbindung prüfen' : 'Noch nicht angemeldet');
        $label = static fn(string $caption): array => ['type'=>'Label','caption'=>$caption];
        $haLink = 'https://my.home-assistant.io/redirect/config_flow_start/?domain=willow';
        $fileEditorLink = 'https://my.home-assistant.io/redirect/supervisor_addon/?addon=core_configurator';
        return WillowSupport::json(['elements'=>[
            $label('Willow Cloud | '.$status),
            $label('Empfohlene Einrichtung: Willow einmal in Home Assistant anmelden und den eigenen Access-Token lokal in Symcon importieren. Danach fragt Symcon die Willow-Cloud direkt ab.'),
            ['type'=>'NumberSpinner','name'=>'Interval','caption'=>'Abfrageintervall (Minuten)','minimum'=>5,'maximum'=>1440],
            ['type'=>'ExpansionPanel','caption'=>'Eigene OAuth-Anwendung (optional / Experten)','expanded'=>false,'items'=>[
                $label('Nur verwenden, wenn Willow eine eigene OAuth-Anwendung für Symcon freigegeben hat. Für den empfohlenen Token-Import bleiben diese Felder leer.'),
                ['type'=>'ValidationTextBox','name'=>'ClientID','caption'=>'Eigene OAuth Client-ID'],
                ['type'=>'PasswordTextBox','name'=>'ClientSecret','caption'=>'Eigenes OAuth Client-Secret'],
                ['type'=>'ValidationTextBox','name'=>'RedirectURI','caption'=>'Eigene registrierte HTTPS Redirect-URI'],
                $label('Home Assistant verwendet eine eigene Rücksprungadresse (https://my.home-assistant.io/redirect/oauth). Diese nicht für eine direkte Symcon-Anmeldung verwenden: Invalid state.')
            ]]
        ],'actions'=>[
            ['type'=>'ExpansionPanel','caption'=>'1. Willow in Home Assistant einrichten','expanded'=>!$loggedIn,'items'=>[
                $label('Voraussetzungen: Home Assistant ab 2026.10, eigenes Willow-Konto, mindestens ein bereits in der Willow-App gekoppelter Sensor.'),
                ['type'=>'Button','caption'=>'Willow in Home Assistant hinzufügen','link'=>true,'onClick'=>'echo '.var_export($haLink,true).';'],
                $label('Alternativ: Home Assistant öffnen → Einstellungen → Geräte & Dienste → Integration hinzufügen → Willow.'),
                $label('Auf der Willow-Seite mit deinem eigenen Konto anmelden und den Zugriff bestätigen. Danach bei My Home Assistant auf Link account klicken. Die dort angezeigte Instanzadresse muss zu deinem Home Assistant gehören.'),
                $label('Die Einrichtung in Home Assistant abschließen und prüfen, ob die Sensoren angezeigt werden. Wenn Willow bereits eingerichtet ist, direkt mit Schritt 2 fortfahren.')
            ]],
            ['type'=>'ExpansionPanel','caption'=>'2. File Editor vorbereiten','expanded'=>!$loggedIn,'items'=>[
                $label('Bei Home Assistant OS: Einstellungen → Apps (früher Add-ons) → File Editor. Falls noch nicht vorhanden, die App installieren.'),
                ['type'=>'Button','caption'=>'File Editor in Home Assistant öffnen','link'=>true,'onClick'=>'echo '.var_export($fileEditorLink,true).';'],
                $label('Im File Editor auf Konfiguration gehen. Unter ignore_pattern nur den Eintrag .storage entfernen, speichern und den File Editor neu starten.'),
                $label('Bei anderen Home-Assistant-Installationen einen lokalen Dateizugriff auf das eigene Konfigurationsverzeichnis verwenden.'),
                $label('Nach dem Kopieren des Tokens .storage wieder ausblenden. Die Datei selbst niemals bearbeiten oder öffentlich teilen.')
            ]],
            ['type'=>'ExpansionPanel','caption'=>'3. Willow Access-Token finden','expanded'=>!$loggedIn,'items'=>[
                $label('File Editor öffnen → Ordnersymbol → .storage → core.config_entries.'),
                $label('Dateipfad: /config/.storage/core.config_entries (relativ zum Home-Assistant-Konfigurationsordner: .storage/core.config_entries).'),
                $label('Mit Strg+F nach "domain": "willow" suchen. Im selben Willow-Eintrag den Bereich data → token → access_token suchen.'),
                $label('Nur den Wert von access_token kopieren, ohne Anführungszeichen. Nicht den Home-Assistant-API-Token, refresh_token, client_secret oder die gesamte Datei kopieren.'),
                $label('Beispiel: "access_token": "DEIN_WILLOW_TOKEN" → nur DEIN_WILLOW_TOKEN kopieren. Der echte Token bleibt privat.')
            ]],
            ['type'=>'ExpansionPanel','caption'=>'4. Token importieren und Verbindung prüfen','expanded'=>true,'items'=>[
                $label($loggedIn ? 'Ein Token ist bereits gespeichert. Nur bei Bedarf einen neuen Token importieren; die bestehende Anmeldung bleibt bei einer fehlgeschlagenen Prüfung erhalten.' : 'Den kopierten Willow-Access-Token unten einfügen. Client-ID, Client-Secret und Rücksprungadresse sind dafür nicht erforderlich.'),
                ['type'=>'PasswordTextBox','name'=>'TokenInput','caption'=>'Willow Access-Token (aus Home Assistant)'],
                ['type'=>'Button','caption'=>'Token importieren und Sensoren abrufen','onClick'=>'try { echo WILLOWG_ImportToken($id, $TokenInput); WILLOWG_ReloadSetup($id); } catch (Throwable $e) { echo $e->getMessage(); }'],
                $label('Bei Erfolg zeigt der Status Verbunden sowie die Sensoranzahl an. Bei HTTP 401/403 in Home Assistant erneut anmelden und einen gültigen Willow-Token importieren.'),
                ['type'=>'Button','caption'=>'Verbindung / Datenabruf testen','enabled'=>$loggedIn,'onClick'=>'echo WILLOWG_Update($id); WILLOWG_ReloadSetup($id);']
            ]],
            ['type'=>'ExpansionPanel','caption'=>'5. Pflanzen in Symcon anlegen','expanded'=>true,'items'=>[
                $label('Im Symcon-Objektbaum eine Instanz Willow Konfigurator erstellen. Dieses Gateway auswählen und übernehmen.'),
                $label('Die erkannten Pflanzen in der Liste auswählen und mit Erstellen als Sensorinstanzen anlegen. Die Sensor-ID wird automatisch übernommen.'),
                $label('Optional in jeder Sensorinstanz Archivierung, automatische Benennung und Gießwarnung einstellen. Die Pflanzenvisualisierung kann als HTMLBox verwendet werden.'),
                $label('Die Variable Pflanzenübersicht unter diesem Gateway zeigt automatisch alle gekoppelten Pflanzen als HTMLBox. Individuelle Gieß- und Batterieschwellen werden aus den Sensorinstanzen übernommen.'),
                ['type'=>'Button','caption'=>'Pflanzenübersicht aktualisieren','onClick'=>'echo WILLOWG_RefreshOverview($id);'],
                $label('Nach dem Import benötigt der laufende Datenabruf kein Home Assistant. Die Home-Assistant-Verknüpfung nicht widerrufen, solange Symcon deren Token verwendet.')
            ]],
            ['type'=>'ExpansionPanel','caption'=>'Erweiterte Anmeldung mit eigener OAuth-Freigabe','expanded'=>false,'items'=>[
                $label('Nur bei einer für Symcon freigegebenen eigenen Client-ID und passenden registrierten Rücksprungadresse. Oben Anwendungsdaten eintragen und übernehmen.'),
                ['type'=>'Button','caption'=>'OAuth-Anmelde-URL erzeugen','enabled'=>$ready,'onClick'=>'try { echo WILLOWG_StartLogin($id); } catch (Throwable $e) { echo $e->getMessage(); }'],
                $label('Die erzeugte URL im Browser öffnen und die vollständige Rücksprungadresse mit code und state hier lokal einfügen. Nicht an Home Assistant weiterleiten.'),
                ['type'=>'PasswordTextBox','name'=>'CallbackInput','caption'=>'Vollständige Rücksprungadresse'],
                ['type'=>'Button','caption'=>'OAuth-Anmeldung abschließen','enabled'=>$ready,'onClick'=>'try { echo WILLOWG_CompleteLogin($id, $CallbackInput); WILLOWG_ReloadSetup($id); } catch (Throwable $e) { echo $e->getMessage(); }']
            ]],
            ['type'=>'Button','caption'=>'Abmelden (lokalen Token löschen)','enabled'=>$loggedIn,'confirm'=>'Lokale Anmeldedaten löschen?','onClick'=>'WILLOWG_Logout($id); WILLOWG_ReloadSetup($id); echo "Abgemeldet";']
        ],'status'=>[['code'=>201,'icon'=>'error','caption'=>'Anmeldung erforderlich'],['code'=>202,'icon'=>'error','caption'=>'Cloud-Abruf fehlgeschlagen']]]);
    }
}

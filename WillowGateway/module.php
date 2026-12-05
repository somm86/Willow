<?php
require_once __DIR__.'/../libs/Willow.php';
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
        $this->RegisterTimer('Poll',0,'WILLOWG_Update($_IPS["TARGET"]);');
    }
    public function ApplyChanges() {
        parent::ApplyChanges();
        $this->SetTimerInterval('Poll', $this->ReadAttributeString('Token') === '' ? 0 : max(5,min(1440,$this->ReadPropertyInteger('Interval')))*60000);
        if ($this->ReadAttributeString('Token') === '') { $this->SetValue('CloudOK',false); $this->SetValue('Info','Anmeldung erforderlich'); $this->SetStatus(201); }
        else { $this->SetStatus(102); }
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
    }
    public function GetSnapshot(): string {
        $s = WillowSupport::decode($this->ReadAttributeString('Snapshot') ?: '{}');
        $s['cloud'] = GetValue($this->GetIDForIdent('CloudOK')) && (time()-($s['fetched'] ?? 0) <= max(900, $this->ReadPropertyInteger('Interval')*120+120));
        return WillowSupport::json($s);
    }
    public function GetConfigurationForm(): string {
        $ready = false;
        try { $this->config(); $ready = true; } catch (Throwable $e) { /* OAuth registration not configured yet. */ }
        $loggedIn = $this->ReadAttributeString('Token') !== '';
        return WillowSupport::json(['elements'=>[
            ['type'=>'Label','caption'=>'Willow Cloud – '.($loggedIn ? 'Anmeldedaten gespeichert' : ($ready ? 'Bereit zur Anmeldung' : 'OAuth-Freigabe erforderlich'))],
            ['type'=>'NumberSpinner','name'=>'Interval','caption'=>'Abfrageintervall (Minuten)','minimum'=>5,'maximum'=>1440],
            ['type'=>'ExpansionPanel','caption'=>'OAuth-Anwendungsdaten (einmalige Einrichtung)','expanded'=>!$ready && !$loggedIn,'items'=>[
                ['type'=>'Label','caption'=>'Willow muss die Anwendung freigeben. Die normale E-Mail-Adresse ist keine Client-ID. Keine fremden Anwendungsschlüssel verwenden.'],
                ['type'=>'ValidationTextBox','name'=>'ClientID','caption'=>'OAuth Client-ID'],
                ['type'=>'PasswordTextBox','name'=>'ClientSecret','caption'=>'OAuth Client-Secret'],
                ['type'=>'ValidationTextBox','name'=>'RedirectURI','caption'=>'Registrierte HTTPS Redirect-URI']
            ]]
        ],'actions'=>[
            ['type'=>'Label','caption'=>$ready ? 'Bei Willow anmelden, danach die vollständige Rücksprungadresse einfügen. Sensoren werden anschließend automatisch abgerufen.' : 'Zuerst die freigegebenen OAuth-Anwendungsdaten eintragen und übernehmen oder einen gültigen Access-Token importieren.'],
            ['type'=>'Button','caption'=>'Bei Willow anmelden','enabled'=>$ready,'onClick'=>'try { echo WILLOWG_StartLogin($id); } catch (Throwable $e) { echo $e->getMessage(); }'],
            ['type'=>'ValidationTextBox','name'=>'CallbackInput','caption'=>'Vollständige Rücksprungadresse'],
            ['type'=>'Button','caption'=>'Anmeldung abschließen und Sensoren abrufen','enabled'=>$ready,'onClick'=>'try { echo WILLOWG_CompleteLogin($id, $CallbackInput); } catch (Throwable $e) { echo $e->getMessage(); }'],
            ['type'=>'PasswordTextBox','name'=>'TokenInput','caption'=>'Alternativ: vorhandener Access-Token'],
            ['type'=>'Button','caption'=>'Token importieren','onClick'=>'try { echo WILLOWG_ImportToken($id, $TokenInput); } catch (Throwable $e) { echo $e->getMessage(); }'],
            ['type'=>'Button','caption'=>'Daten jetzt aktualisieren','onClick'=>'echo WILLOWG_Update($id);'],
            ['type'=>'Button','caption'=>'Abmelden','confirm'=>'Lokale Anmeldedaten löschen?','onClick'=>'WILLOWG_Logout($id); echo "Abgemeldet";']
        ],'status'=>[['code'=>201,'icon'=>'error','caption'=>'Anmeldung erforderlich'],['code'=>202,'icon'=>'error','caption'=>'Cloud-Abruf fehlgeschlagen']]]);
    }
}

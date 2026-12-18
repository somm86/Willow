<?php
require_once __DIR__.'/../libs/Willow.php';
class WillowSensor extends IPSModule
{
    private const MAP = ['temperature'=>'Temperature','humidity'=>'Humidity','moisture'=>'Moisture','light'=>'Light','battery_life'=>'Battery'];
    public function Create() {
        parent::Create();
        $this->RegisterPropertyInteger('GatewayID',0);
        $this->RegisterPropertyString('SensorID','');
        $this->RegisterPropertyInteger('MaxAgeHours',6);
        $this->RegisterPropertyInteger('WaterThreshold',30);
        $this->RegisterPropertyInteger('BatteryThreshold',20);
        $this->RegisterPropertyBoolean('NotifyWater',false);
        $this->RegisterPropertyBoolean('NotifyBattery',false);
        $this->RegisterPropertyInteger('NotificationID',0);
        $this->RegisterPropertyBoolean('Archive',false);
        $this->RegisterPropertyBoolean('DeleteArchiveAfter6Months',false);
        $this->RegisterPropertyBoolean('AutoName',false);
        $this->RegisterAttributeString('LastData','');
        $this->RegisterAttributeString('Identity','');
        $this->RegisterAttributeString('ManagedRetention','{}');
        $this->RegisterAttributeString('AlertState','{}');
        $this->EnsureProfiles();
        $this->RegisterVariableFloat('Temperature','Temperatur','Willow.Temperature',10);
        $this->RegisterVariableFloat('Humidity','Luftfeuchtigkeit','Willow.Percent',20);
        $this->RegisterVariableFloat('Moisture','Bodenfeuchtigkeit','Willow.Percent',30);
        $this->RegisterVariableFloat('Light','Lichtintensität','Willow.Lux',40);
        $this->RegisterVariableInteger('Battery','Batteriestand','Willow.Battery',50);
        $this->RegisterVariableString('Plant','Pflanzenname','',60);
        $this->RegisterVariableString('Location','Standort','',70);
        $this->RegisterVariableString('DeviceID','Sensor-ID','',80);
        $this->RegisterVariableString('Firmware','Firmware','',90);
        $this->RegisterVariableInteger('LastReading','Letzte Messung','~UnixTimestamp',100);
        $this->RegisterVariableBoolean('Online','Messwerte aktuell','~Switch',110);
        $this->RegisterVariableBoolean('NeedsWater','Gießen empfohlen','~Switch',120);
        $this->RegisterVariableString('Info','Messstatus','',130);
        $this->RegisterVariableBoolean('BatteryLow','Batterie schwach','~Switch',125);
        $this->RegisterVariableString('Dashboard','Pflanzenvisualisierung','~HTMLBox',140);
        $this->RegisterVariableString('HistoryData','Diagrammdaten (intern)','',150);
        IPS_SetHidden($this->GetIDForIdent('HistoryData'),true);
        $this->RegisterTimer('Sync',0,'WILLOWS_Sync($_IPS["TARGET"]);');
        $this->RegisterTimer('History',0,'WILLOWS_RunHistoryTimer($_IPS["TARGET"]);');
    }
    private function EnsureProfiles(): void {
        foreach ([['Willow.Temperature',2,' °C',1],['Willow.Percent',2,' %',1],['Willow.Lux',2,' lx',0],['Willow.Battery',1,' %',0]] as [$name,$type,$suffix,$digits]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name,$type); IPS_SetVariableProfileText($name,'',$suffix); IPS_SetVariableProfileDigits($name,$digits);
                if (in_array($name,['Willow.Percent','Willow.Battery'],true)) IPS_SetVariableProfileValues($name,0,100,0);
            }
        }
    }
    public function ApplyChanges() {
        parent::ApplyChanges();
        $identity = $this->ReadPropertyInteger('GatewayID').':'.$this->ReadPropertyString('SensorID');
        $old = $this->ReadAttributeString('Identity');
        if ($old !== '' && $identity !== $old) {
            $this->SetTimerInterval('History',0); $this->put('HistoryData','');
            $this->SetTimerInterval('Sync',0); $this->SetValue('Online',false); $this->SetValue('NeedsWater',false); $this->SetValue('BatteryLow',false); $this->SetValue('Info','Sensorzuordnung geändert. Neue Instanz anlegen, um Archivdaten nicht zu vermischen.'); $this->SetValue('Dashboard',WillowSupport::dashboard(WillowSupport::decode($this->ReadAttributeString('LastData') ?: '{}'),'Sensorzuordnung geändert',$this->ReadPropertyInteger('WaterThreshold'))); $this->SetStatus(203); return;
        }
        if ($this->ReadPropertyInteger('GatewayID') > 0 && $this->ReadPropertyString('SensorID') !== '') $this->WriteAttributeString('Identity',$identity);
        $this->ConfigureArchive();
        $this->SetTimerInterval('Sync',60000);
        // Archive reads must never run synchronously in ApplyChanges during a module reload.
        $this->SetTimerInterval('History',10000 + ($this->InstanceID % 20)*1000);
        $this->Sync();
    }
    private function ConfigureArchive(): void {
        $enableLogging = $this->ReadPropertyBoolean('Archive');
        $enableRetention = $enableLogging && $this->ReadPropertyBoolean('DeleteArchiveAfter6Months');
        $managed = WillowSupport::decode($this->ReadAttributeString('ManagedRetention') ?: '{}');
        if (!$enableLogging && !$managed) return;

        $a = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if (!$a) return;
        $archiveID = $a[0];
        foreach (self::MAP as $ident) {
            $v = $this->GetIDForIdent($ident);
            $key = $archiveID.':'.$v;
            $changed = false;

            // Enable logging first. Never stop or alter existing logging here.
            if (!AC_GetLoggingStatus($archiveID, $v)) {
                if (!$enableLogging || !AC_SetLoggingStatus($archiveID, $v, true)) continue;
                if (!AC_GetLoggingStatus($archiveID, $v)) continue;
                if (AC_GetAggregationType($archiveID, $v) !== 0) {
                    $changed = AC_SetAggregationType($archiveID, $v, 0);
                }
            }

            // Only manage the 6-month rule; do not touch other month offsets.
            if ($enableRetention || array_key_exists($key, $managed)) {
                $previous = -1;
                foreach (AC_GetCompaction($archiveID, $v) as $entry) {
                    if ((int)$entry['MonthOffset'] === 6) {
                        $previous = (int)$entry['CompactionType'];
                        break;
                    }
                }
                if ($enableRetention && $previous !== 7) {
                    if (AC_SetCompaction($archiveID, $v, 6, 7)) {
                        // Remember a prior manual rule so it can be restored.
                        if (!array_key_exists($key, $managed)) $managed[$key] = $previous;
                        $this->WriteAttributeString('ManagedRetention', WillowSupport::json($managed));
                        $changed = true;
                    } else {
                        IPS_LogMessage('Willow Sensor', 'Löschregel konnte nicht gesetzt werden (Variable '.$v.').');
                    }
                } elseif (!$enableRetention && array_key_exists($key, $managed)) {
                    // Undo only the rule installed by this module, not manual changes.
                    if ($previous !== 7 || AC_SetCompaction($archiveID, $v, 6, (int)$managed[$key])) {
                        unset($managed[$key]);
                        $this->WriteAttributeString('ManagedRetention', WillowSupport::json($managed));
                        if ($previous === 7) $changed = true;
                    } else {
                        IPS_LogMessage('Willow Sensor', 'Löschregel konnte nicht zurückgenommen werden (Variable '.$v.').');
                    }
                }
            }
            // Required by Symcon after changing aggregation or compaction.
            if ($changed && !AC_ReAggregateVariable($archiveID, $v)) {
                IPS_LogMessage('Willow Sensor', 'Reaggregation konnte nicht gestartet werden (Variable '.$v.').');
            }
        }
    }
    public function RunHistoryTimer(): void {
        if (IPS_GetKernelRunlevel() !== KR_READY) return;
        $identity = $this->ReadPropertyInteger('GatewayID').':'.$this->ReadPropertyString('SensorID');
        if ($this->ReadAttributeString('Identity') !== $identity || $this->ReadPropertyInteger('GatewayID') <= 0 || $this->ReadPropertyString('SensorID') === '') {
            $this->SetTimerInterval('History',0);
            return;
        }
        // Cache locally once per quarter hour, never request cloud history or rights-changing operations.
        $this->SetTimerInterval('History',900000);
        try {
            $ids=[];
            foreach (self::MAP as $key=>$ident) $ids[$key]=$this->GetIDForIdent($ident);
            $cache=WillowHistory::collect($ids,$identity,time());
            $this->put('HistoryData',WillowSupport::json($cache));
            foreach ($cache['metrics'] as $entry) {
                if (in_array($entry['status'],['Archiv nicht verfügbar','Archivabruf unvollständig','Archivdaten vorübergehend nicht verfügbar'],true)) {
                    $this->SetTimerInterval('History',60000);
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->SendDebug('Archivdiagramme','Archivdaten konnten nicht aktualisiert werden: '.$e->getMessage(),0);
            $this->SetTimerInterval('History',60000);
        }
    }
    private function put(string $ident, $value): void {
        if (GetValue($this->GetIDForIdent($ident)) !== $value) $this->SetValue($ident,$value);
    }
    public function Sync(): string {
        $id = $this->ReadPropertyInteger('GatewayID'); $sensor = $this->ReadPropertyString('SensorID');
        $old = WillowSupport::decode($this->ReadAttributeString('LastData') ?: '{}');
        $d = $old; $status = 'Gateway nicht konfiguriert';
        $alertSample = [];
        if ($this->ReadAttributeString('Identity') !== '' && $this->ReadAttributeString('Identity') !== $id.':'.$sensor) return 'Sensorzuordnung geändert';
        try {
            if ($id > 0 && $sensor !== '' && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === WillowSupport::GATEWAY) {
                $s = WillowSupport::decode(WILLOWG_GetSnapshot($id));
                $new = $s['devices'][$sensor] ?? null;
                if (is_array($new)) {
                    $status = WillowSupport::state($new,(bool)($s['cloud'] ?? false),max(1,$this->ReadPropertyInteger('MaxAgeHours'))*3600,time());
                    // Only use actually reported, timely readings for alerts, never retained values.
                    $now = time();
                    $timestamp = (int)($new['timestamp'] ?? 0);
                    if (($s['cloud'] ?? false) && $timestamp > 0 && $timestamp <= $now + 300
                        && $now - $timestamp <= max(1,$this->ReadPropertyInteger('MaxAgeHours'))*3600
                        && $timestamp >= ($old['timestamp'] ?? 0)) {
                        $alertSample = $new;
                    }
                    // Preserve last real readings if Willow returns null or an older sample.
                    foreach (['name','location','firmware','id'] as $k) $d[$k] = $new[$k];
                    if ($new['timestamp'] > 0 && $new['timestamp'] >= ($old['timestamp'] ?? 0)) {
                        $d['timestamp'] = $new['timestamp'];
                        foreach (['temperature','humidity','moisture','light'] as $k) if ($new[$k] !== null) $d[$k] = $new[$k];
                    } elseif ($new['timestamp'] > 0 && $new['timestamp'] < ($old['timestamp'] ?? 0)) $status = 'Ältere Messung empfangen';
                    if ($new['battery_life'] !== null) $d['battery_life'] = $new['battery_life'];
                } else $status = ($s['cloud'] ?? false) ? 'Sensor nicht mehr zugeordnet' : 'Cloud nicht erreichbar / keine Daten';
            }
        } catch (Throwable $e) { $status = 'Gateway-Daten nicht verfügbar'; $alertSample = []; }
        foreach (self::MAP as $k=>$ident) if (isset($d[$k])) $this->put($ident,$k === 'battery_life' ? (int)round($d[$k]) : (float)$d[$k]);
        foreach (['Plant'=>'name','Location'=>'location','Firmware'=>'firmware'] as $ident=>$k) if (isset($d[$k])) $this->put($ident,(string)$d[$k]);
        $this->put('DeviceID',$sensor);
        if (isset($d['timestamp'])) $this->put('LastReading',(int)$d['timestamp']);
        $fresh = $status === 'Aktuelle Messung';
        $threshold = max(0,min(100,$this->ReadPropertyInteger('WaterThreshold')));
        $this->put('Online',$fresh); $this->put('NeedsWater',$fresh && isset($d['moisture']) && $d['moisture'] < $threshold);
        $this->put('Info',$status);
        $history = WillowHistory::cache((string)GetValue($this->GetIDForIdent('HistoryData')),$id.':'.$sensor);
        $chartPlant = $d;
        $chartPlant['id'] = $sensor;
        if (empty($chartPlant['name'])) $chartPlant['name'] = IPS_GetName($this->InstanceID);
        $this->put('Dashboard',WillowSupport::dashboard($chartPlant,$status,$threshold,$history,$this->Threshold('BatteryThreshold'),'sensor_'.$this->InstanceID));
        $data = WillowSupport::json($d); if ($data !== $this->ReadAttributeString('LastData')) $this->WriteAttributeString('LastData',$data);
        if ($this->ReadPropertyBoolean('AutoName') && !empty($d['name']) && IPS_GetName($this->InstanceID) !== $d['name']) IPS_SetName($this->InstanceID,$d['name']);
        $battery = $this->AlertValue($alertSample,'battery_life');
        $this->put('BatteryLow',$battery !== null && $battery < $this->Threshold('BatteryThreshold'));
        $this->SetStatus($fresh ? 102 : 202);
        $this->ProcessAlerts($alertSample);
        return $status;
    }
    private function Threshold(string $property): int {
        return max(0,min(100,$this->ReadPropertyInteger($property)));
    }
    private function AlertValue(array $sample, string $key): ?float {
        $value = $sample[$key] ?? null;
        if (!is_numeric($value)) return null;
        $value = (float)$value;
        if (!is_finite($value) || $value < 0 || $value > 100) return null;
        // Match the integer battery value shown in Symcon.
        return $key === 'battery_life' ? round($value) : $value;
    }
    private function NotificationPrefix(int $id): string {
        if ($id <= 0 || !IPS_InstanceExists($id)) return '';
        try {
            $module = IPS_GetModule(IPS_GetInstance($id)['ModuleInfo']['ModuleID']);
            $prefix = strtoupper((string)($module['Prefix'] ?? ''));
            return in_array($prefix,['VISU','WFC'],true) ? $prefix : '';
        } catch (Throwable $e) { return ''; }
    }
    private function NotificationOptions(): array {
        $options = [['caption'=>'Bitte auswählen','value'=>0]];
        $selected = $this->ReadPropertyInteger('NotificationID');
        $found = $selected === 0;
        foreach (IPS_GetModuleList() as $moduleID) {
            $module = IPS_GetModule($moduleID);
            $prefix = strtoupper((string)($module['Prefix'] ?? ''));
            if (!in_array($prefix,['VISU','WFC'],true)) continue;
            foreach (IPS_GetInstanceListByModuleID($moduleID) as $id) {
                $options[] = ['caption'=>IPS_GetName($id).' ('.($prefix === 'VISU' ? 'Kachel' : 'WebFront').', '.$id.')','value'=>$id];
                if ($id === $selected) $found = true;
            }
        }
        if (!$found) $options[] = ['caption'=>'Nicht mehr verfügbar ('.$selected.')','value'=>$selected];
        return $options;
    }
    private function PostNotification(int $id, string $title, string $message): bool {
        try {
            switch ($this->NotificationPrefix($id)) {
                case 'VISU':
                    return @VISU_PostNotification($id,$title,$message,'Info',0) !== false;
                case 'WFC':
                    return @WFC_PushNotification($id,$title,$message,'',0) === true;
            }
        } catch (Throwable $e) {
            $this->SendDebug('Benachrichtigung','Versand fehlgeschlagen: '.$e->getMessage(),0);
        }
        return false;
    }
    private function NotificationPlant(array $sample): string {
        $name = trim((string)($sample['name'] ?? ''));
        if ($name === '') $name = IPS_GetName($this->InstanceID);
        // Keep UTF-8 intact and messages below the native API's length limit.
        if (preg_match('/^.{0,35}/us',$name,$match) === 1 && $match[0] !== $name) {
            $name = $match[0].'…';
        }
        return $name;
    }
    private function ProcessAlerts(array $sample): void {
        $lock = 'WillowAlerts_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock,1000)) return;
        try {
            $raw = $this->ReadAttributeString('AlertState');
            $state = WillowSupport::decode($raw ?: '{}');
            $initial = $state;
            $target = $this->ReadPropertyInteger('NotificationID');
            $now = time();
            foreach ([
                ['water','NotifyWater','WaterThreshold','moisture','Willow: Gießen','Bodenfeuchtigkeit'],
                ['battery','NotifyBattery','BatteryThreshold','battery_life','Willow: Batterie','Batteriestand']
            ] as [$key,$enabled,$property,$field,$title,$label]) {
                // Turning off a warning or changing the recipient arms it again.
                if (!$this->ReadPropertyBoolean($enabled) || $target <= 0) {
                    unset($state[$key]);
                    continue;
                }
                $entry = $state[$key] ?? [];
                if (($entry['target'] ?? 0) !== $target) {
                    unset($state[$key]);
                    $entry = [];
                }
                $value = $this->AlertValue($sample,$field);
                if ($value === null) continue;
                $threshold = $this->Threshold($property);
                if ($value >= $threshold) {
                    unset($state[$key]);
                    continue;
                }
                if (!empty($entry['sent'])) continue;
                $attempt = (int)($entry['attempt'] ?? 0);
                if ($attempt > 0 && $now >= $attempt && $now - $attempt < 900) continue;
                $message = $this->NotificationPlant($sample).': '.$label.' '.number_format($value,$field === 'battery_life' ? 0 : 1,',','').' % (Grenzwert '.$threshold.' %). '.($key === 'water' ? 'Bitte gießen.' : 'Bitte Batterie prüfen.');
                $sent = $this->PostNotification($target,$title,$message);
                $state[$key] = ['target'=>$target,'sent'=>$sent,'attempt'=>$now];
                if (!$sent) IPS_LogMessage('Willow Sensor','Push fehlgeschlagen (Instanz '.$this->InstanceID.'). Benachrichtigungsziel und App-Registrierung prüfen.');
            }
            if ($state !== $initial) $this->WriteAttributeString('AlertState',WillowSupport::json($state));
        } finally { IPS_SemaphoreLeave($lock); }
    }
    public function TestNotification(): string {
        $target = $this->ReadPropertyInteger('NotificationID');
        if ($this->NotificationPrefix($target) === '') return 'Bitte eine Kachel- oder WebFront-Visualisierung auswählen und Änderungen übernehmen.';
        $sample = WillowSupport::decode($this->ReadAttributeString('LastData') ?: '{}');
        return $this->PostNotification($target,'Willow: Test',$this->NotificationPlant($sample).': Testbenachrichtigung erfolgreich ausgelöst.')
            ? 'Testnachricht an Symcon übergeben. Bitte Empfang auf dem Smartphone prüfen.'
            : 'Versand fehlgeschlagen. Notification Control, App-Registrierung, Visualisierung und Symcon-Subskription prüfen.';
    }
    public function GetConfigurationForm(): string {
        return WillowSupport::json(['elements'=>[
            ['type'=>'SelectInstance','name'=>'GatewayID','caption'=>'Willow Gateway'],
            ['type'=>'ValidationTextBox','name'=>'SensorID','caption'=>'Willow Sensor-ID'],
            ['type'=>'NumberSpinner','name'=>'MaxAgeHours','caption'=>'Messung veraltet nach (Stunden)','minimum'=>1,'maximum'=>168],
            ['type'=>'ExpansionPanel','caption'=>'Benachrichtigungen','items'=>[
                ['type'=>'NumberSpinner','name'=>'WaterThreshold','caption'=>'Bodenfeuchtigkeit / Gießhinweis unter (%)','minimum'=>0,'maximum'=>100],
                ['type'=>'CheckBox','name'=>'NotifyWater','caption'=>'Push-Nachricht bei zu trockener Erde'],
                ['type'=>'NumberSpinner','name'=>'BatteryThreshold','caption'=>'Batteriestand unter (%)','minimum'=>0,'maximum'=>100],
                ['type'=>'CheckBox','name'=>'NotifyBattery','caption'=>'Push-Nachricht bei niedrigem Batteriestand'],
                ['type'=>'Select','name'=>'NotificationID','caption'=>'Empfänger-Visualisierung','options'=>$this->NotificationOptions()],
                ['type'=>'Label','caption'=>'1. Grenzwerte setzen und gewünschte Warnungen aktivieren. 2. Kachel- oder WebFront-Visualisierung auswählen, der dein Smartphone in Notification Control zugeordnet ist. 3. Änderungen übernehmen und Testbenachrichtigung senden.'],
                ['type'=>'Label','caption'=>'Jede Warnung wird einmal bei Unterschreitung gesendet (auch wenn der Wert beim Aktivieren bereits zu niedrig ist). Erst bei Erholung auf mindestens den Grenzwert wird sie erneut ausgelöst. Fehlende, veraltete oder ungültige Werte lösen keine Meldung aus.']
            ]],
            ['type'=>'CheckBox','name'=>'Archive','caption'=>'Messwerte im Archive Handler protokollieren (aktiviert Logging)'],
            ['type'=>'CheckBox','name'=>'DeleteArchiveAfter6Months','caption'=>'Verdichten: Werte nach 6 Monaten löschen'],
            ['type'=>'Label','caption'=>'Nur zusammen mit der Archivierung aktivieren. Ältere Archivwerte werden dauerhaft gelöscht (auch bereits gespeicherte Werte). Beim Deaktivieren wird die vom Modul gesetzte Löschregel zurückgenommen; bereits gelöschte Werte bleiben verloren. Andere Verdichtungsregeln bleiben bestehen.'],
            ['type'=>'CheckBox','name'=>'AutoName','caption'=>'Instanz automatisch nach Pflanze benennen'],
            ['type'=>'Label','caption'=>'Messwerte bleiben bei Ausfällen erhalten. Automationen sollten zusätzlich Messwerte aktuell prüfen. Sensorzuordnung nach Einrichtung nicht ändern.']
        ],'actions'=>[
            ['type'=>'Button','caption'=>'Messwerte aus Gateway übernehmen','onClick'=>'echo WILLOWS_Sync($id);'],
            ['type'=>'Button','caption'=>'Testbenachrichtigung senden','onClick'=>'echo WILLOWS_TestNotification($id);']
        ], 'status'=>[['code'=>202,'icon'=>'error','caption'=>'Keine aktuelle vollständige Messung'],['code'=>203,'icon'=>'error','caption'=>'Sensorzuordnung geändert']]]);
    }
}

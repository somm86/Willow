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
        $this->RegisterPropertyBoolean('Archive',false);
        $this->RegisterPropertyBoolean('DeleteArchiveAfter6Months',false);
        $this->RegisterPropertyBoolean('AutoName',false);
        $this->RegisterAttributeString('LastData','');
        $this->RegisterAttributeString('Identity','');
        $this->RegisterAttributeString('ManagedRetention','{}');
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
        $this->RegisterVariableString('Dashboard','Pflanzenvisualisierung','~HTMLBox',140);
        $this->RegisterTimer('Sync',0,'WILLOWS_Sync($_IPS["TARGET"]);');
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
            $this->SetTimerInterval('Sync',0); $this->SetValue('Online',false); $this->SetValue('NeedsWater',false); $this->SetValue('Info','Sensorzuordnung geändert. Neue Instanz anlegen, um Archivdaten nicht zu vermischen.'); $this->SetValue('Dashboard',WillowSupport::dashboard(WillowSupport::decode($this->ReadAttributeString('LastData') ?: '{}'),'Sensorzuordnung geändert',$this->ReadPropertyInteger('WaterThreshold'))); $this->SetStatus(203); return;
        }
        if ($this->ReadPropertyInteger('GatewayID') > 0 && $this->ReadPropertyString('SensorID') !== '') $this->WriteAttributeString('Identity',$identity);
        $this->ConfigureArchive();
        $this->SetTimerInterval('Sync',60000);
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
    private function put(string $ident, $value): void {
        if (GetValue($this->GetIDForIdent($ident)) !== $value) $this->SetValue($ident,$value);
    }
    public function Sync(): string {
        $id = $this->ReadPropertyInteger('GatewayID'); $sensor = $this->ReadPropertyString('SensorID');
        $old = WillowSupport::decode($this->ReadAttributeString('LastData') ?: '{}');
        $d = $old; $status = 'Gateway nicht konfiguriert';
        if ($this->ReadAttributeString('Identity') !== '' && $this->ReadAttributeString('Identity') !== $id.':'.$sensor) return 'Sensorzuordnung geändert';
        try {
            if ($id > 0 && $sensor !== '' && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === WillowSupport::GATEWAY) {
                $s = WillowSupport::decode(WILLOWG_GetSnapshot($id));
                $new = $s['devices'][$sensor] ?? null;
                if (is_array($new)) {
                    $status = WillowSupport::state($new,(bool)($s['cloud'] ?? false),max(1,$this->ReadPropertyInteger('MaxAgeHours'))*3600,time());
                    // Preserve last real readings if Willow returns null or an older sample.
                    foreach (['name','location','firmware','id'] as $k) $d[$k] = $new[$k];
                    if ($new['timestamp'] > 0 && $new['timestamp'] >= ($old['timestamp'] ?? 0)) {
                        $d['timestamp'] = $new['timestamp'];
                        foreach (['temperature','humidity','moisture','light'] as $k) if ($new[$k] !== null) $d[$k] = $new[$k];
                    } elseif ($new['timestamp'] > 0 && $new['timestamp'] < ($old['timestamp'] ?? 0)) $status = 'Ältere Messung empfangen';
                    if ($new['battery_life'] !== null) $d['battery_life'] = $new['battery_life'];
                } else $status = ($s['cloud'] ?? false) ? 'Sensor nicht mehr zugeordnet' : 'Cloud nicht erreichbar / keine Daten';
            }
        } catch (Throwable $e) { $status = 'Gateway-Daten nicht verfügbar'; }
        foreach (self::MAP as $k=>$ident) if (isset($d[$k])) $this->put($ident,$k === 'battery_life' ? (int)round($d[$k]) : (float)$d[$k]);
        foreach (['Plant'=>'name','Location'=>'location','Firmware'=>'firmware'] as $ident=>$k) if (isset($d[$k])) $this->put($ident,(string)$d[$k]);
        $this->put('DeviceID',$sensor);
        if (isset($d['timestamp'])) $this->put('LastReading',(int)$d['timestamp']);
        $fresh = $status === 'Aktuelle Messung';
        $threshold = max(0,min(100,$this->ReadPropertyInteger('WaterThreshold')));
        $this->put('Online',$fresh); $this->put('NeedsWater',$fresh && isset($d['moisture']) && $d['moisture'] < $threshold);
        $this->put('Info',$status);
        $this->put('Dashboard',WillowSupport::dashboard($d,$status,$threshold));
        $data = WillowSupport::json($d); if ($data !== $this->ReadAttributeString('LastData')) $this->WriteAttributeString('LastData',$data);
        if ($this->ReadPropertyBoolean('AutoName') && !empty($d['name']) && IPS_GetName($this->InstanceID) !== $d['name']) IPS_SetName($this->InstanceID,$d['name']);
        $this->SetStatus($fresh ? 102 : 202); return $status;
    }
    public function GetConfigurationForm(): string {
        return WillowSupport::json(['elements'=>[
            ['type'=>'SelectInstance','name'=>'GatewayID','caption'=>'Willow Gateway'],
            ['type'=>'ValidationTextBox','name'=>'SensorID','caption'=>'Willow Sensor-ID'],
            ['type'=>'NumberSpinner','name'=>'MaxAgeHours','caption'=>'Messung veraltet nach (Stunden)','minimum'=>1,'maximum'=>168],
            ['type'=>'NumberSpinner','name'=>'WaterThreshold','caption'=>'Gießhinweis unter (%)','minimum'=>0,'maximum'=>100],
            ['type'=>'CheckBox','name'=>'Archive','caption'=>'Messwerte im Archive Handler protokollieren (aktiviert Logging)'],
            ['type'=>'CheckBox','name'=>'DeleteArchiveAfter6Months','caption'=>'Verdichten: Werte nach 6 Monaten löschen'],
            ['type'=>'Label','caption'=>'Nur zusammen mit der Archivierung aktivieren. Ältere Archivwerte werden dauerhaft gelöscht (auch bereits gespeicherte Werte). Beim Deaktivieren wird die vom Modul gesetzte Löschregel zurückgenommen; bereits gelöschte Werte bleiben verloren. Andere Verdichtungsregeln bleiben bestehen.'],
            ['type'=>'CheckBox','name'=>'AutoName','caption'=>'Instanz automatisch nach Pflanze benennen'],
            ['type'=>'Label','caption'=>'Messwerte bleiben bei Ausfällen erhalten. Automationen sollten zusätzlich Messwerte aktuell prüfen. Sensorzuordnung nach Einrichtung nicht ändern.']
        ],'actions'=>[['type'=>'Button','caption'=>'Messwerte aus Gateway übernehmen','onClick'=>'echo WILLOWS_Sync($id);']], 'status'=>[['code'=>202,'icon'=>'error','caption'=>'Keine aktuelle vollständige Messung'],['code'=>203,'icon'=>'error','caption'=>'Sensorzuordnung geändert']]]);
    }
}

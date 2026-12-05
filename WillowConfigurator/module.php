<?php
require_once __DIR__.'/../libs/Willow.php';
class WillowConfigurator extends IPSModule
{
    public function Create() { parent::Create(); $gateways = IPS_GetInstanceListByModuleID(WillowSupport::GATEWAY); $this->RegisterPropertyInteger('GatewayID',count($gateways) === 1 ? (int)$gateways[0] : 0); }
    public function ApplyChanges() { parent::ApplyChanges(); $id=$this->ReadPropertyInteger('GatewayID'); $this->SetStatus($id>0 && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID']===WillowSupport::GATEWAY?102:201); }
    public function GetConfigurationForm(): string {
        $id = $this->ReadPropertyInteger('GatewayID'); $values=[]; $message='Schritt 1: Willow Gateway auswählen und übernehmen. Schritt 2: Pflanzen in der Liste auswählen und Erstellen anklicken.';
        try {
            if ($id>0 && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === WillowSupport::GATEWAY) {
                $s=WillowSupport::decode(WILLOWG_GetSnapshot($id)); $existing=[];
                foreach (IPS_GetInstanceListByModuleID(WillowSupport::SENSOR) as $i) if ((int)IPS_GetProperty($i,'GatewayID')===$id) $existing[(string)IPS_GetProperty($i,'SensorID')]=$i;
                foreach ($s['devices'] ?? [] as $d) {
                    $sid=$d['id']; $row=['name'=>$d['name'],'location'=>$d['location'],'sensor'=>$sid,'instanceID'=>$existing[$sid] ?? 0];
                    if ($s['cloud'] ?? false) $row['create']=['moduleID'=>WillowSupport::SENSOR,'name'=>$d['name'] ?: $sid,'configuration'=>['GatewayID'=>$id,'SensorID'=>$sid]];
                    $values[]=$row; unset($existing[$sid]);
                }
                foreach ($existing as $sid=>$i) $values[]=['name'=>IPS_GetName($i),'location'=>'Nicht in letzter Sensorliste','sensor'=>(string)$sid,'instanceID'=>$i];
                $message=($s['cloud'] ?? false) ? 'Gefundene Sensoren: '.count($s['devices'] ?? []) : 'Keine aktuelle Cloud-Liste. Gateway aktualisieren; vorhandene Instanzen bleiben erhalten.';
            }
        } catch (Throwable $e) { $message='Gateway-Daten konnten nicht gelesen werden.'; }
        return WillowSupport::json(['elements'=>[['type'=>'SelectInstance','name'=>'GatewayID','caption'=>'Willow Gateway'],['type'=>'Label','caption'=>'Bei nur einem vorhandenen Gateway wird dieses bei einer neuen Konfiguratorinstanz automatisch vorausgewählt.'],['type'=>'Label','caption'=>$message],['type'=>'Label','caption'=>'Pflanzenname und Sensor-ID werden beim Erstellen automatisch übernommen. Bestehende Instanzen müssen nicht erneut angelegt werden.']],'actions'=>[['type'=>'Configurator','caption'=>'Willow Pflanzen','rowCount'=>12,'columns'=>[['name'=>'name','caption'=>'Pflanze','width'=>'auto'],['name'=>'location','caption'=>'Standort','width'=>'auto'],['name'=>'sensor','caption'=>'Sensor-ID','width'=>'auto']],'values'=>$values]],'status'=>[['code'=>201,'icon'=>'error','caption'=>'Gateway auswählen']]]);
    }
}

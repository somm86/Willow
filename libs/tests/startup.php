<?php
// Lifecycle regression test. Run in PHP CLI, not in Symcon.
define('KR_READY',10103);
define('IS_CREATING',101);
define('IS_DELETING',103);
define('IS_NOTCREATED',105);
$GLOBALS['runlevel'] = 10102;
$GLOBALS['enumerations'] = 0;
$GLOBALS['configurationReads'] = [];
$GLOBALS['values'] = [];

class IPSModule {
    public $InstanceID = 12345;
    public array $timers = [];
    public array $attributes = ['Token'=>'test-token'];
    public function ApplyChanges() {}
    public function ReadPropertyInteger($name) { return 15; }
    public function ReadAttributeString($name) { return $this->attributes[$name] ?? ''; }
    public function SetTimerInterval($name,$interval) { $this->timers[$name] = $interval; }
    public function SetStatus($status) {}
    public function GetIDForIdent($ident) { return $ident; }
    public function SetValue($ident,$value) { $GLOBALS['values'][$ident] = $value; }
    public function SendDebug($message,$data,$format) {}
}
function IPS_GetKernelRunlevel() { return $GLOBALS['runlevel']; }
function IPS_GetInstanceListByModuleID($id) {
    $GLOBALS['enumerations']++;
    if (IPS_GetKernelRunlevel() !== KR_READY) throw new RuntimeException('Enumeration during startup');
    return [1,2,3,4,5];
}
function IPS_InstanceExists($id) { return $id !== 4; }
function IPS_GetInstance($id) {
    return ['InstanceStatus'=>[1=>IS_CREATING,2=>102,3=>IS_NOTCREATED,5=>102][$id]];
}
function IPS_GetConfiguration($id) {
    $GLOBALS['configurationReads'][] = $id;
    if ($id === 5) { trigger_error('InstanceInterface is not available',E_USER_WARNING); return false; }
    if ($id !== 2) throw new RuntimeException('Unexpected configuration access');
    return json_encode(['GatewayID'=>12345,'SensorID'=>'ready','WaterThreshold'=>45,'BatteryThreshold'=>20,'MaxAgeHours'=>6]);
}
function GetValue($id) { return $GLOBALS['values'][$id] ?? ''; }
function assertStartup($result,$name) {
    if (!$result) throw new RuntimeException('FAIL: '.$name);
    echo 'PASS: '.$name.PHP_EOL;
}

require_once __DIR__.'/../../WillowGateway/module.php';
$gateway = new WillowGateway();
$now = time();
$gateway->attributes['Snapshot'] = WillowSupport::json(['fetched'=>$now,'devices'=>[
    'ready'=>['id'=>'ready','name'=>'Ready plant','location'=>'','timestamp'=>$now,'moisture'=>40,'temperature'=>22,'humidity'=>50,'light'=>1000,'battery_life'=>70]
]]);
$GLOBALS['values']['CloudOK'] = true;
$gateway->ApplyChanges();
assertStartup($GLOBALS['enumerations']===0 && $gateway->timers['Overview']===10000,'ApplyChanges schedules overview instead of accessing sensor interfaces');
$gateway->RunOverviewTimer();
$gateway->RefreshOverview();
assertStartup($GLOBALS['enumerations']===0 && $gateway->timers['Overview']===10000,'both timer and direct refresh wait for kernel readiness');

$GLOBALS['runlevel'] = KR_READY;
$gateway->ApplyChanges();
assertStartup($GLOBALS['enumerations']===0,'module reload also defers cross-instance access while kernel ready');
$gateway->RunOverviewTimer();
assertStartup($gateway->timers['Overview']===60000,'normal timer interval after startup');
assertStartup($GLOBALS['configurationReads']===[2,5],'only available instance statuses queried and disappearing interface handled');
assertStartup(str_contains($GLOBALS['values']['PlantsOverview'] ?? '','Grenze 45 %') && str_contains($GLOBALS['values']['PlantsOverview'] ?? '','Gießen empfohlen'),'overview uses available instance settings despite temporarily unavailable interface');

$GLOBALS['runlevel'] = 10104;
$gateway->RefreshOverview();
assertStartup($GLOBALS['enumerations']===1,'overview does not enumerate during shutdown');

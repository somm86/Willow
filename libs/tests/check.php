<?php
require_once __DIR__.'/../Willow.php';
function check($condition,$name) { if (!$condition) throw new RuntimeException('FAIL: '.$name); echo 'PASS: '.$name.PHP_EOL; }
$now = 1796468400;
$r = ['sensor_id'=>'W-123','user_plant'=>['name'=>'<Monstera>','location'=>'Wohnzimmer'],'version'=>'3','battery_life'=>92,'latest_reading'=>['timestamp'=>gmdate('c',$now-60),'temperature'=>22.4,'humidity'=>56,'moisture'=>0,'light'=>1850]];
$d=WillowSupport::normalize([$r])['W-123'];
check($d['temperature']===22.4 && $d['humidity']===56.0 && $d['light']===1850.0 && $d['battery_life']===92.0,'API field mapping');
check($d['moisture']===0.0,'real zero preserved');
check(WillowSupport::state($d,true,21600,$now)==='Aktuelle Messung','fresh sample');
check(WillowSupport::state($d,false,21600,$now)==='Cloud nicht erreichbar','cloud failure');
check(WillowSupport::state($d,true,21600,$now+22000)==='Messung veraltet','stale sample');
$r['latest_reading']=null; $missing=WillowSupport::normalize([$r])['W-123'];
check($missing['moisture']===null && $missing['timestamp']===0,'missing data not zero');
check(WillowSupport::state($missing,true,21600,$now)==='Keine Messung','missing measurement state');
check(str_contains(WillowSupport::dashboard($d,'Aktuelle Messung',30),'Gießen empfohlen'),'watering hint');
check(!str_contains(WillowSupport::dashboard($d,'Messung veraltet',30),'Gießen empfohlen'),'no stale watering hint');
check(str_contains(WillowSupport::dashboard($d,'Aktuelle Messung',30),'&lt;Monstera&gt;'),'HTML escaping');
check(WillowSupport::normalize([])===[],'empty device list');
try { WillowSupport::normalize(['error'=>'bad']); throw new LogicException('not rejected'); } catch (RuntimeException $e) { check(true,'invalid payload rejected'); }

require_once __DIR__.'/../Overview.php';
$overviewDevices = [
    'normal'=>array_replace($d,['id'=>'normal','name'=>'ZZ normal','moisture'=>40.0,'battery_life'=>80.0]),
    'low'=>array_replace($d,['id'=>'low','name'=>'<Trocken>','location'=>'A & B','battery_life'=>19.4]),
    'stale'=>array_replace($d,['id'=>'stale','name'=>'AA alt','timestamp'=>$now-25000,'moisture'=>1.0,'battery_life'=>1.0]),
    'partial'=>array_replace($d,['id'=>'partial','name'=>'Teilweise','moisture'=>null,'battery_life'=>null]),
    'configured'=>array_replace($d,['id'=>'configured','name'=>'Schwelle','moisture'=>25.0,'battery_life'=>15.0]),
    'invalid'=>array_replace($d,['id'=>'invalid','name'=>'Ungültig','moisture'=>-2.0,'battery_life'=>101.0])
];
$overviewSettings = ['configured'=>['water'=>20,'battery'=>10,'maxAge'=>6]];
$overviewRows = WillowOverview::rows($overviewDevices,$overviewSettings,true,$now);
$byID = array_column($overviewRows,null,'id');
check(count($overviewRows)===6,'overview contains all paired plants, even without configured instances');
check($overviewRows[0]['id']==='low','overview warning plants first');
check($byID['low']['sample']['moisture']===0.0 && $byID['low']['water'] && $byID['low']['battery'],'overview distinguishes real zero and low values');
check(!$byID['stale']['water'] && !$byID['stale']['battery'] && !$byID['stale']['timely'],'overview no stale warnings');
check($byID['partial']['sample']['moisture']===null && !$byID['partial']['water'] && !$byID['partial']['battery'],'overview no warnings on missing readings');
check(!$byID['configured']['water'] && !$byID['configured']['battery'] && $byID['configured']['waterThreshold']===20,'overview uses sensor-specific thresholds');
check($byID['invalid']['sample']['moisture']===null && $byID['invalid']['sample']['battery_life']===null,'overview rejects invalid percentages');
$offlineRows = WillowOverview::rows($overviewDevices,$overviewSettings,false,$now);
check(!in_array(true,array_column($offlineRows,'water'),true) && !in_array(true,array_column($offlineRows,'battery'),true),'overview suppresses warnings while cloud offline');
$equal = WillowOverview::rows(['equal'=>array_replace($d,['id'=>'equal','moisture'=>30.0,'battery_life'=>19.6])],[],true,$now)[0];
check(!$equal['water'] && !$equal['battery'] && $equal['sample']['battery_life']===20.0,'overview battery rounding matches sensor and equality does not warn');
$overviewHTML = WillowOverview::render(['devices'=>$overviewDevices,'cloud'=>true,'fetched'=>$now],$overviewSettings,$now,true);
check(str_contains($overviewHTML,'&lt;Trocken&gt;') && str_contains($overviewHTML,'A &amp; B') && !str_contains($overviewHTML,'<Trocken>'),'overview escapes device metadata');
check(str_contains($overviewHTML,'Gießen empfohlen') && str_contains($overviewHTML,'Batterie schwach') && str_contains($overviewHTML,'Grenze 20 %'),'overview labels and limits');
check(str_contains(WillowOverview::render(['devices'=>[],'cloud'=>true],[],$now,true),'Keine Pflanzen in Willow gekoppelt'),'overview empty state');

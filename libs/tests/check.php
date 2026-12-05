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

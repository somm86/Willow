<?php
require_once __DIR__.'/../Willow.php';
function historyCheck($condition,$name) { if (!$condition) throw new RuntimeException('FAIL: '.$name); echo 'PASS: '.$name.PHP_EOL; }
$GLOBALS['calls'] = [];
function IPS_GetInstanceListByModuleID($id) { return [12345]; }
function AC_GetLoggingStatus($archive,$id) { return $id !== 13; }
function AC_GetAggregationType($archive,$id) { return $id===14?1:0; }
function AC_GetAggregatedValues($archive,$id,$level,$from,$to,$limit) {
    $GLOBALS['calls'][]=[$id,$level,$from,$to,$limit];
    return [['TimeStamp'=>$to-60,'Avg'=>34.3],['TimeStamp'=>$to-3600,'Avg'=>0],['TimeStamp'=>$to-1800,'Avg'=>null],['TimeStamp'=>$to+60,'Avg'=>99]];
}
$now = 1796468400;
$range=WillowHistory::ranges($now);
historyCheck($range['24h']['to']-$range['24h']['from']===86400 && $range['7d']['to']-$range['7d']['from']===604800,'short periods');
historyCheck($range['30d']['data']==='day' && $range['6m']['data']==='day','long periods share daily archive series');
$cache=WillowHistory::collect(['moisture'=>11,'temperature'=>12,'humidity'=>13,'light'=>14,'battery_life'=>15],'23:plant',$now);
historyCheck(count($GLOBALS['calls'])===9,'only logged standard gauge variables read, three aggregate queries per value');
historyCheck($cache['metrics']['humidity']['status']==='Archivierung nicht aktiv' && $cache['metrics']['light']['status']==='Archivtyp ist nicht Standard','archive status guarded');
historyCheck($cache['metrics']['moisture']['quarter']===[[$now-3600,0.0],[$now-60,34.3]],'chronological real zeroes, nulls and out-of-window values rejected');
historyCheck(WillowHistory::points([['TimeStamp'=>$now,'Avg'=>101],['TimeStamp'=>$now,'Avg'=>-1]],'moisture',$now-10,$now)===[],'out of range percentage values rejected');
historyCheck(WillowHistory::cache(WillowSupport::json($cache),'23:other')===[],'cache cannot be inherited by a changed sensor assignment');
$plant=['id'=>'plant','name'=>'<script>alert(1)</script>','moisture'=>34.3];
$series=WillowHistory::series($plant,$cache,30,20);
$waterKey=WillowHistory::key('plant','moisture');
historyCheck($series[$waterKey]['threshold']===30 && $series[WillowHistory::key('plant','battery_life')]['threshold']===20,'individual warning thresholds');
$html=WillowSupport::dashboard($plant,'Aktuelle Messung',30,$cache,20,'sensor_23');
historyCheck(str_contains($html,'data-wh-series="'.$waterKey.'"') && str_contains($html,'class="wh-data"') && str_contains($html,'6 Monate'),'single plant chart triggers and controls');
historyCheck(!str_contains($html,'<script>alert(1)</script>'),'plant name escaped in all chart data');
require_once __DIR__.'/../Overview.php';
$overview=WillowOverview::render(['cloud'=>true,'devices'=>[$plant+['timestamp'=>$now]]],['plant'=>['configured'=>true,'history'=>$cache,'water'=>30,'battery'=>20]],$now,true,'gateway_23');
historyCheck(str_contains($overview,'data-wh-series="'.$waterKey.'"') && str_contains($overview,'class="wh-data"'),'overview chart triggers use the same series');

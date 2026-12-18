<?php
/** Local, read-only archive cache and shared HTML chart renderer. */
final class WillowHistory
{
    private const METRICS = [
        'moisture'=>['Bodenfeuchtigkeit','%','#7db4df',1],
        'temperature'=>['Temperatur','°C','#e0aa81',1],
        'humidity'=>['Luftfeuchtigkeit','%','#80c1bb',1],
        'light'=>['Lichtintensität','lx','#ddc17e',0],
        'battery_life'=>['Batteriestand','%','#a5c699',0]
    ];
    private const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    public static function ranges(int $now): array
    {
        $midnight = strtotime('today',$now);
        return [
            '24h'=>['from'=>$now-86400,'to'=>$now,'data'=>'quarter','step'=>900,'label'=>'15-Minuten-Mittelwerte'],
            '7d'=>['from'=>$now-7*86400,'to'=>$now,'data'=>'hour','step'=>3600,'label'=>'Stundenmittelwerte'],
            '30d'=>['from'=>strtotime('-30 days',$midnight),'to'=>$now,'data'=>'day','step'=>86400,'label'=>'Tagesmittelwerte'],
            '6m'=>['from'=>strtotime('-6 months',$midnight),'to'=>$now,'data'=>'day','step'=>86400,'label'=>'Tagesmittelwerte']
        ];
    }

    /** Normalize chronological actual archive aggregates; no fabricated zeroes or interpolation. */
    public static function points(array $values, string $key, int $from, int $to): array
    {
        $out = [];
        foreach ($values as $row) {
            if (!is_array($row) || !is_numeric($row['TimeStamp'] ?? null) || !is_numeric($row['Avg'] ?? null)) continue;
            $time = (int)$row['TimeStamp']; $value = (float)$row['Avg'];
            if ($time < $from || $time > $to || !is_finite($value)) continue;
            if (in_array($key,['moisture','humidity','battery_life'],true) && ($value<0 || $value>100)) continue;
            if ($key==='light' && $value<0) continue;
            $out[$time] = round($value,2);
        }
        ksort($out,SORT_NUMERIC);
        $points = [];
        foreach ($out as $time=>$value) $points[] = [(int)$time,$value];
        return $points;
    }

    public static function collect(array $ids, string $identity, int $now): array
    {
        $ranges = self::ranges($now);
        $result = ['identity'=>$identity,'at'=>$now,'ranges'=>$ranges,'metrics'=>[]];
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE);
        $archive = (int)($archives[0] ?? 0);
        foreach (self::METRICS as $key=>$metric) {
            $entry = ['status'=>'Archiv nicht verfügbar'];
            $id = (int)($ids[$key] ?? 0);
            try {
                if ($archive > 0 && $id > 0) {
                    $logging = @AC_GetLoggingStatus($archive,$id);
                    if ($logging !== true) $entry['status']='Archivierung nicht aktiv';
                    elseif (@AC_GetAggregationType($archive,$id) !== 0) $entry['status']='Archivtyp ist nicht Standard';
                    else {
                        $entry = ['status'=>'ok'];
                        foreach ([
                            'quarter'=>[8,$ranges['24h']['from'],900,110],
                            'hour'=>[0,$ranges['7d']['from'],3600,180],
                            'day'=>[1,$ranges['6m']['from'],86400,190]
                        ] as $part=>[$level,$from,$step,$limit]) {
                            // Include the nearest enclosing interval, then filter to the selected range client-side.
                            $start = $level===1 ? $from : intdiv($from,$step)*$step;
                            $rows = @AC_GetAggregatedValues($archive,$id,$level,$start,$now,$limit);
                            if (!is_array($rows)) { $entry['status']='Archivabruf unvollständig'; $entry[$part]=[]; }
                            else $entry[$part]=self::points($rows,$key,$start,$now);
                        }
                    }
                }
            } catch (Throwable $e) { $entry=['status'=>'Archivdaten vorübergehend nicht verfügbar']; }
            $result['metrics'][$key] = $entry;
        }
        return $result;
    }

    public static function cache(string $raw, string $identity): array
    {
        try {
            $cache = WillowSupport::decode($raw ?: '{}');
            return ($cache['identity'] ?? null)===$identity && is_array($cache['ranges'] ?? null) && is_array($cache['metrics'] ?? null) ? $cache : [];
        } catch (Throwable $e) { return []; }
    }

    public static function key(string $id, string $metric): string
    {
        return 'w'.substr(hash('sha256',$id),0,20).'_'.$metric;
    }

    public static function series(array $plant, array $cache, int $water, int $battery, string $unavailable='Diagrammdaten werden vorbereitet.'): array
    {
        $id = (string)($plant['id'] ?? 'sensor');
        $name = trim((string)($plant['name'] ?? '')) ?: 'Willow';
        $series = [];
        foreach (self::METRICS as $key=>$metric) {
            [$label,$unit,$color,$digits]=$metric;
            $entry=$cache['metrics'][$key] ?? ['status'=>$unavailable];
            $series[self::key($id,$key)] = [
                'name'=>$name,'label'=>$label,'unit'=>$unit,'color'=>$color,'digits'=>$digits,
                'threshold'=>$key==='moisture' ? max(0,min(100,$water)) : ($key==='battery_life' ? max(0,min(100,$battery)) : null),
                'at'=>(int)($cache['at'] ?? 0),'ranges'=>$cache['ranges'] ?? [],'entry'=>$entry
            ];
        }
        return $series;
    }

    public static function button(string $id, string $metric, string $value, string $color, int $size): string
    {
        return '<button type="button" class="wh-value" data-wh-series="'.WillowSupport::esc(self::key($id,$metric)).'" title="Archivdiagramm öffnen" style="font-size:'.$size.'px;font-weight:650;color:'.$color.'">'.WillowSupport::esc($value).'<span class="wh-mark" aria-hidden="true">⌁</span></button>';
    }

    public static function wrap(string $content, array $series, string $scope): string
    {
        if (!$series) return $content;
        $json = json_encode($series,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        $js = file_get_contents(__DIR__.'/charts.js');
        $css = file_get_contents(__DIR__.'/charts.css');
        return '<div class="willow-history-root" data-wh-scope="'.WillowSupport::esc($scope).'"><style>'.$css.'</style>'
            .$content
            .'<div class="wh-overlay" hidden><div class="wh-dialog" role="dialog" aria-modal="true" aria-label="Archivdiagramm">'
            .'<div class="wh-head"><div><div class="wh-title"></div><div class="wh-sub"></div></div><button type="button" data-wh-action="close" class="wh-close" aria-label="Diagramm schließen">×</button></div>'
            .'<div class="wh-period"><button type="button" data-wh-period="24h">24 Std.</button><button type="button" data-wh-period="7d">7 Tage</button><button type="button" data-wh-period="30d">30 Tage</button><button type="button" data-wh-period="6m">6 Monate</button></div>'
            .'<div class="wh-chart"><svg class="wh-svg" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Verlauf der archivierten Messwerte"></svg><div class="wh-empty" hidden></div></div>'
            .'<div class="wh-controls"><button type="button" data-wh-action="left" aria-label="Nach links verschieben">‹</button><button type="button" data-wh-action="out" aria-label="Verkleinern">−</button><button type="button" data-wh-action="reset">Zeitraum</button><button type="button" data-wh-action="in" aria-label="Vergrößern">+</button><button type="button" data-wh-action="right" aria-label="Nach rechts verschieben">›</button></div>'
            .'<div class="wh-readout" aria-live="polite"></div><div class="wh-foot"></div></div></div>'
            .'<script type="application/json" class="wh-data">'.$json.'</script><script>'.$js.'</script></div>';
    }
}

<?php
require_once __DIR__.'/Willow.php';

final class WillowOverview
{
    private const METRICS = [
        'moisture' => ['Bodenfeuchtigkeit','%',1],
        'temperature' => ['Temperatur','°C',1],
        'humidity' => ['Luftfeuchtigkeit','%',1],
        'light' => ['Licht','lx',0],
        'battery_life' => ['Batterie','%',0]
    ];

    private static function value(string $key, $value): ?float
    {
        if (!is_numeric($value) || !is_finite((float)$value)) return null;
        $value = (float)$value;
        if (in_array($key,['moisture','humidity','battery_life'],true) && ($value < 0 || $value > 100)) return null;
        if ($key === 'light' && $value < 0) return null;
        return $key === 'battery_life' ? round($value) : $value;
    }

    // Work on the actual gateway cache, not default values of uninitialized Symcon variables.
    public static function rows(array $devices, array $settings, bool $cloud, int $now): array
    {
        $rows = [];
        foreach ($devices as $id=>$device) {
            if (!is_array($device)) continue;
            $id = (string)($device['id'] ?? $id);
            $cfg = $settings[$id] ?? [];
            $waterThreshold = max(0,min(100,(int)($cfg['water'] ?? 30)));
            $batteryThreshold = max(0,min(100,(int)($cfg['battery'] ?? 20)));
            $maxAge = max(1,(int)($cfg['maxAge'] ?? 6))*3600;
            $timestamp = (int)($device['timestamp'] ?? 0);
            $timely = $cloud && $timestamp > 0 && $timestamp <= $now+300 && $now-$timestamp <= $maxAge;
            $sample = ['timestamp'=>$timestamp];
            foreach (self::METRICS as $key=>$metric) $sample[$key] = self::value($key,$device[$key] ?? null);
            $status = WillowSupport::state($sample,$cloud,$maxAge,$now);
            if ($status === 'Aktuelle Messung' && $sample['battery_life'] === null) $status = 'Batteriewert fehlt';
            $rows[] = [
                'id'=>$id, 'name'=>trim((string)($device['name'] ?? '')) ?: $id,
                'location'=>(string)($device['location'] ?? ''),
                'sample'=>$sample, 'timely'=>$timely, 'status'=>$status,
                'waterThreshold'=>$waterThreshold, 'batteryThreshold'=>$batteryThreshold,
                'history'=>$cfg['history'] ?? [], 'configured'=>(bool)($cfg['configured'] ?? false),
                'water'=>$timely && $sample['moisture'] !== null && $sample['moisture'] < $waterThreshold,
                'battery'=>$timely && $sample['battery_life'] !== null && $sample['battery_life'] < $batteryThreshold
            ];
        }
        // Warnings first, then missing or outdated readings, then remaining plants alphabetically.
        $priority = static fn(array $row): int => ($row['water'] || $row['battery']) ? 0 : ($row['status'] !== 'Aktuelle Messung' ? 1 : 2);
        usort($rows,static function(array $a,array $b) use ($priority): int {
            return ($priority($a) <=> $priority($b)) ?: (strnatcasecmp($a['name'],$b['name']) ?: strcmp($a['id'],$b['id']));
        });
        return $rows;
    }

    private static function metricCell(array $row, string $key, array $metric, bool $charts): string
    {
        [$label,$unit,$digits] = $metric;
        $value = $row['sample'][$key];
        $low = ($key === 'moisture' && $row['water']) || ($key === 'battery_life' && $row['battery']);
        $threshold = $key === 'moisture' ? $row['waterThreshold'] : ($key === 'battery_life' ? $row['batteryThreshold'] : null);
        $color = !$row['timely'] || $value === null ? '#a4aeb5' : ($low ? '#ffae83' : ($threshold !== null ? '#9bd8aa' : '#eff3f5'));
        $text = $value === null ? '—' : number_format($value,$digits,',','.').' '.$unit;
        $html = '<td data-label="'.WillowSupport::esc($label).'" style="padding:12px 9px;border-bottom:1px solid #303a40;vertical-align:middle;white-space:nowrap">'
            .($charts ? WillowHistory::button($row['id'],$key,$text,$color,15) : '<div style="font-size:15px;font-weight:650;color:'.$color.'">'.WillowSupport::esc($text).'</div>');
        if ($threshold !== null && $value !== null) {
            $width = max(0,min(100,$value));
            $html .= '<div role="presentation" style="height:5px;width:100%;min-width:50px;background:#3d484e;border-radius:4px;position:relative;margin:6px 0 4px">'
                .'<div style="height:5px;background:'.$color.';border-radius:4px;width:'.$width.'%"></div>'
                .'<span style="position:absolute;top:-2px;left:'.max(0,min(99,$threshold)).'%;width:2px;height:9px;background:#d7dfe3"></span></div>';
        }
        if ($threshold !== null) $html .= '<div style="font-size:11px;color:#aab5bc">Grenze '.$threshold.' %</div>';
        return $html.'</td>';
    }

    public static function render(array $snapshot, array $settings, int $now, bool $loggedIn, string $scope = ''): string
    {
        $cloud = $loggedIn && (bool)($snapshot['cloud'] ?? false);
        $devices = $snapshot['devices'] ?? [];
        $rows = self::rows(is_array($devices) ? $devices : [],$settings,$cloud,$now);
        $water = $battery = $incomplete = 0;
        foreach ($rows as $row) {
            if ($row['water']) $water++;
            if ($row['battery']) $battery++;
            if ($row['status'] !== 'Aktuelle Messung') $incomplete++;
        }
        $esc = static fn($value): string => WillowSupport::esc((string)$value);
        $chip = static function(string $label,int $count,string $color) use ($esc): string {
            return '<span style="display:inline-flex;gap:7px;align-items:center;background:#263137;border:1px solid #354249;border-radius:8px;padding:7px 10px;color:#d4dde2;white-space:nowrap"><strong style="font-size:17px;color:'.$color.'">'.$count.'</strong>'.$esc($label).'</span>';
        };
        $fetch = (int)($snapshot['fetched'] ?? 0);
        $cloudStatus = !$loggedIn ? 'Nicht angemeldet' : ($cloud ? 'Cloud erreichbar' : 'Cloud nicht aktuell / nicht erreichbar');
        $html = '<section class="willow-all" style="box-sizing:border-box;font:13px system-ui,Arial,sans-serif;background:#191e22;color:#e5e9ec;border:1px solid #343d43;border-radius:12px;padding:14px;width:100%">'
            .'<style>@media(max-width:720px){.willow-all table,.willow-all tbody{display:block;width:100%!important;min-width:0!important}.willow-all thead{display:none}.willow-all tr{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));border:1px solid #36434a;border-radius:10px;margin-bottom:10px;padding:5px}.willow-all td{display:block;white-space:normal!important;min-width:0}.willow-all td:first-child,.willow-all td:last-child{grid-column:1/-1}.willow-all td[data-label]:before{display:block;content:attr(data-label);font-size:11px;color:#aab5bc;margin-bottom:5px}}</style>'
            .'<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:baseline;gap:8px;margin-bottom:12px"><strong style="font-size:21px;color:#edf4f0">Pflanzenübersicht</strong>'
            .'<span style="font-size:12px;color:'.($cloud ? '#9bd8aa' : '#ffae83').'">'.$esc($cloudStatus).'</span></div>'
            .'<div style="display:flex;flex-wrap:wrap;gap:7px;margin-bottom:12px">'
            .$chip('Pflanzen',count($rows),'#e5e9ec').$chip('Gießen', $water,$water ? '#ffae83' : ($cloud ? '#9bd8aa' : '#a4aeb5'))
            .$chip('Batterie schwach',$battery,$battery ? '#ffae83' : ($cloud ? '#9bd8aa' : '#a4aeb5'))
            .$chip('Daten nicht aktuell / unvollständig',$incomplete,$incomplete ? '#e5bb83' : '#9bd8aa').'</div>';
        if (!$rows) {
            $message = $cloud ? 'Keine Pflanzen in Willow gekoppelt.' : 'Noch keine Pflanzenmesswerte verfügbar. Bitte Gateway-Anmeldung und Datenabruf prüfen.';
            return $html.'<div style="padding:20px 10px;color:#aab5bc">'.$esc($message).'</div></section>';
        }
        $html .= '<div style="overflow-x:auto"><table aria-label="Messwerte aller Willow-Pflanzen" style="width:100%;min-width:810px;border-collapse:collapse;text-align:left;background:#20282d;border-radius:8px">'
            .'<thead><tr style="color:#aab5bc;font-size:11px;background:#263137">';
        foreach (['Pflanze','Bodenfeuchte','Temperatur','Luftfeuchte','Licht','Batterie','Letzte Messung','Status'] as $label) {
            $html .= '<th scope="col" style="padding:10px 9px;white-space:nowrap">'.$esc($label).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        $series = [];
        foreach ($rows as $row) {
            if ($scope !== '') $series += WillowHistory::series($row,$row['history'],$row['waterThreshold'],$row['batteryThreshold'],$row['configured'] ? 'Diagrammdaten werden vorbereitet.' : 'Noch keine Sensorinstanz in Symcon angelegt.');
            $warning = $row['water'] || $row['battery'];
            $html .= '<tr style="background:'.($warning ? '#2b302e' : '#20282d').'">'
                .'<td style="padding:12px 9px;border-bottom:1px solid #303a40;border-left:3px solid '.($warning ? '#ffae83' : ($row['status'] === 'Aktuelle Messung' ? '#78ab89' : '#b5a078')).';min-width:100px;overflow-wrap:anywhere;vertical-align:middle">'
                .'<div style="font-size:15px;font-weight:650;color:#eff3f5">'.$esc($row['name']).'</div>';
            if ($row['location'] !== '') $html .= '<div style="font-size:11px;color:#adb9bf;margin-top:3px">'.$esc($row['location']).'</div>';
            $html .= '</td>';
            foreach (self::METRICS as $key=>$metric) $html .= self::metricCell($row,$key,$metric,$scope !== '');
            $timestamp = $row['sample']['timestamp'];
            $date = $timestamp > 0 ? date('d.m.Y',$timestamp).'<br>'.date('H:i',$timestamp) : '—';
            $html .= '<td data-label="Letzte Messung" style="padding:12px 9px;border-bottom:1px solid #303a40;color:#bac4ca;white-space:nowrap">'.$date.'</td>'
                .'<td style="padding:12px 9px;border-bottom:1px solid #303a40;vertical-align:middle;min-width:100px">';
            if ($row['water']) $html .= '<div style="font-weight:650;color:#ffae83">Gießen empfohlen</div>';
            if ($row['battery']) $html .= '<div style="font-weight:650;color:#ffae83">Batterie schwach</div>';
            if ($row['status'] !== 'Aktuelle Messung') $html .= '<div style="color:#e5bb83">'.$esc($row['status']).'</div>';
            elseif (!$warning) $html .= '<span style="color:#9bd8aa">Keine Warnung</span>';
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table></div><div style="color:#aab5bc;font-size:11px;margin-top:10px">Letzter Cloud-Abruf: '
            .$esc($fetch > 0 ? date('d.m.Y H:i',$fetch) : '—').' · Grenzstrich in den Balken = eingestellter Warnwert.</div></section>';
        return $scope === '' ? $html : WillowHistory::wrap($html,$series,$scope);
    }
}

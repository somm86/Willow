<?php
require_once __DIR__.'/History.php';
final class WillowSupport
{
    const BASE = 'https://api.plantwithwillow.com.au';
    const GATEWAY = '{8F95AD7D-244E-4F39-9E63-22E4A5E8B80A}';
    const SENSOR = '{B3832E47-5249-47F0-A83A-561665EBB10B}';
    public static function json($value): string { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
    public static function decode(string $value): array { $v = json_decode($value, true, 512, JSON_THROW_ON_ERROR); if (!is_array($v)) throw new RuntimeException('Unerwartete JSON-Antwort'); return $v; }
    public static function request(string $path, string $token = '', ?array $post = null): array
    {
        $ch = curl_init(self::BASE . $path);
        $headers = ['Accept: application/json'];
        if ($token !== '') { if (preg_match('/[\r\n]/', $token)) throw new RuntimeException('Ungültiger Token'); $headers[] = 'Authorization: Bearer ' . $token; }
        if ($post !== null) { $headers[] = 'Content-Type: application/x-www-form-urlencoded'; curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post, '', '&', PHP_QUERY_RFC3986)); }
        curl_setopt_array($ch, [CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>25, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2]);
        $body = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_errno($ch); curl_close($ch);
        if ($body === false) throw new RuntimeException('Netzwerkfehler (cURL '.$err.')');
        if ($status < 200 || $status >= 300) throw new RuntimeException('Willow HTTP '.$status, $status);
        return self::decode($body);
    }
    public static function normalize(array $rows): array
    {
        if (!array_is_list($rows)) throw new RuntimeException('Sensorliste entspricht nicht dem erwarteten Format');
        $out = [];
        foreach ($rows as $d) {
            if (!is_array($d) || !isset($d['sensor_id']) || !is_scalar($d['sensor_id'])) throw new RuntimeException('Sensor ohne gültige ID');
            $id = (string)$d['sensor_id']; if ($id === '') throw new RuntimeException('Leere Sensor-ID');
            $p = is_array($d['user_plant'] ?? null) ? $d['user_plant'] : [];
            $r = is_array($d['latest_reading'] ?? null) ? $d['latest_reading'] : [];
            $stamp = is_string($r['timestamp'] ?? null) ? strtotime($r['timestamp']) : false;
            $out[$id] = ['id'=>$id, 'name'=>is_string($p['name'] ?? null) ? $p['name'] : $id, 'location'=>is_string($p['location'] ?? null) ? $p['location'] : '', 'firmware'=>is_scalar($d['version'] ?? null) ? (string)$d['version'] : '', 'timestamp'=>$stamp === false ? 0 : $stamp];
            foreach (['temperature','humidity','moisture','light','battery_life'] as $k) {
                $v = $k === 'battery_life' ? ($d[$k] ?? null) : ($r[$k] ?? null);
                $out[$id][$k] = is_numeric($v) && is_finite((float)$v) ? (float)$v : null;
            }
        }
        return $out;
    }
    public static function state(array $d, bool $cloud, int $maxAge, int $now): string
    {
        if (!$cloud) return 'Cloud nicht erreichbar';
        if (($d['timestamp'] ?? 0) <= 0) return 'Keine Messung';
        if ($d['timestamp'] > $now + 300) return 'Zeitstempel unplausibel';
        if ($now - $d['timestamp'] > $maxAge) return 'Messung veraltet';
        foreach (['temperature','humidity','moisture','light'] as $k) if (!isset($d[$k])) return 'Messwerte unvollständig';
        return 'Aktuelle Messung';
    }
    public static function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public static function dashboard(array $d, string $status, float $threshold, array $history = [], int $batteryThreshold = 20, string $scope = ''): string
    {
        $e = fn($x)=>self::esc((string)$x); $fresh = $status === 'Aktuelle Messung';
        $water = $fresh && isset($d['moisture']) && $d['moisture'] < $threshold;
        $html = '<div style="font:14px system-ui,Arial,sans-serif;background:#191e22;color:#e5e9ec;border:1px solid #343d43;border-radius:16px;padding:14px;box-sizing:border-box"><div style="display:flex;justify-content:space-between;align-items:center;gap:8px"><div><div style="font-size:19px;font-weight:650">'.$e($d['name'] ?? 'Willow').'</div><div style="color:#a6b0b6;font-size:12px">'.$e($d['location'] ?? '').'</div></div><div style="font-size:28px;color:#90b99a">&#127793;</div></div><div style="margin:8px 0 12px;color:'.($fresh ? ($water ? '#e5bb83' : '#9bc4a7') : '#e5bb83').'">'.$e($water ? 'Gießen empfohlen' : $status).'</div><div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">';
        foreach (['moisture'=>['Bodenfeuchtigkeit','%','#7db4df',1], 'temperature'=>['Temperatur','°C','#e0aa81',1], 'humidity'=>['Luftfeuchtigkeit','%','#80c1bb',1], 'light'=>['Licht','lx','#ddc17e',0], 'battery_life'=>['Batterie','%','#a5c699',0]] as $k=>$m) {
            $v = $d[$k] ?? null; $val = $v === null ? '—' : number_format($v, $m[3], ',', '.').' '.$m[1];
            $display = $scope === '' ? '<div style="font-size:20px;font-weight:600;color:'.$m[2].';overflow-wrap:anywhere">'.$e($val).'</div>' : WillowHistory::button((string)($d['id'] ?? 'sensor'),$k,$val,$m[2],20);
            $html .= '<div style="background:#242b30;border-radius:10px;padding:10px;min-width:0"><div style="font-size:11px;color:#a6b0b6">'.$m[0].'</div>'.$display;
            if ($v !== null && $m[1] === '%') $html .= '<div style="height:4px;background:#41494e;border-radius:4px;margin-top:8px"><div style="height:4px;border-radius:4px;background:'.$m[2].';width:'.max(0,min(100,$v)).'%"></div></div>';
            $html .= '</div>';
        }
        $html .= '</div><div style="color:#9ba6ac;font-size:11px;margin-top:10px">Letzte Messung: '.$e(!empty($d['timestamp']) ? date('d.m.Y H:i',$d['timestamp']) : '—').'</div></div>';
        return $scope === '' ? $html : WillowHistory::wrap($html,WillowHistory::series($d,$history,(int)$threshold,$batteryThreshold),$scope);
    }
}

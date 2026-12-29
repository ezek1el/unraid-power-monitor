<?PHP
/*
 * unraid-power-monitor - API-Backend
 * Fragt InfluxDB ab und liefert JSON fuer Kachel, Statusleiste und Verbindungstest.
 *
 * GET-basiert, weil Unraid 7.x/nginx bei POST auf Plugin-Endpunkte zickt.
 * series=0 laesst den Verlauf weg (Statusleiste).
 */
require __DIR__ . '/config.php';

const STALE_AFTER = 300;   // Sekunden ohne neuen Messwert, ab denen die Anzeige als veraltet gilt
const MAX_POINTS  = 288;   // mehr kann der Graph nicht darstellen

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(array $data): never {
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message): never {
    respond(['ok' => false, 'error' => $message]);
}

/* Schickt mehrere Abfragen in einem Aufruf ab. Liefert je Abfrage die Wertezeilen. */
function influxQuery(array $cfg, array $queries): array {
    if (!preg_match('~^https?://~i', $cfg['INFLUX_URL'])) {
        fail('Die InfluxDB-URL muss mit http:// oder https:// beginnen');
    }
    $ch = curl_init(rtrim($cfg['INFLUX_URL'], '/') . '/query?' . http_build_query([
        'db'    => $cfg['INFLUX_DB'],
        'q'     => implode('; ', $queries),
        'epoch' => 'ms',
    ]));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_PROXY          => '',   // sonst liefen Zugangsdaten ueber den "Outgoing Proxy" von Unraid
    ]);
    // Auth nur setzen, wenn konfiguriert - InfluxDB laeuft haeufig ohne
    if ($cfg['INFLUX_USER'] !== '') {
        curl_setopt($ch, CURLOPT_USERNAME, $cfg['INFLUX_USER']);
        curl_setopt($ch, CURLOPT_PASSWORD, $cfg['INFLUX_PASS']);
    }

    $body = curl_exec($ch);
    if ($body === false) fail('Verbindung zu InfluxDB fehlgeschlagen: ' . curl_error($ch));

    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $json = json_decode($body, true);
    if (!is_array($json['results'] ?? null) && !isset($json['error'])) {
        fail("Unter der InfluxDB-URL antwortet keine InfluxDB 1.x (HTTP $code)");
    }

    // Fehler einzelner Abfragen (z.B. unbekannte Datenbank) meldet InfluxDB trotz HTTP 200
    $error = $json['error'] ?? array_column($json['results'] ?? [], 'error')[0] ?? null;

    // Bei mehreren Abfragen ueberschreibt InfluxDB die Ursache mit "not executed"; einzeln kommt sie an
    if ($error === 'not executed' && count($queries) > 1) influxQuery($cfg, [$queries[0]]);

    if ($error !== null || $code !== 200) fail("InfluxDB (HTTP $code): " . ($error ?? 'unbekannter Fehler'));

    return array_map(fn($result) => $result['series'][0]['values'] ?? [], $json['results']);
}

$cfg   = fpm_config();
$hours = $cfg['HISTORY_HRS'];
$step  = (int)ceil($hours * 60 / MAX_POINTS);
$from  = "FROM \"power\" WHERE \"device\"='{$cfg['DEVICE']}' AND time > now() -";

// last() einzeln abfragen: bei zwei Funktionen in einem SELECT liefert InfluxDB als Zeitstempel 0
$queries = [
    "SELECT last(\"watt\") $from 7d",
    "SELECT last(\"celsius\") $from 7d",
    "SELECT mean(\"watt\"), min(\"watt\"), max(\"watt\") $from {$hours}h",
];
if (($_GET['series'] ?? '') !== '0') {
    $queries[] = "SELECT mean(\"watt\") $from {$hours}h GROUP BY time({$step}m) fill(none)";
}
$result = influxQuery($cfg, $queries);

if (!$result[0]) fail("Keine Messwerte fuer '{$cfg['DEVICE']}' in den letzten 7 Tagen");

[$ts, $watt] = $result[0][0];
[, $avg, $min, $max] = $result[2][0] ?? [null, null, null, null];
$celsius = $result[1][0][1] ?? null;
$age     = max(0, time() - intdiv($ts, 1000));

// Aus dem Mittel hochrechnen: mit dem Momentanwert springen die Jahreskosten bei jeder Lastspitze
$kwhYear = ($avg ?? $watt) * 24 * 365 / 1000;

$round = fn($value, $digits) => $value === null ? null : round((float)$value, $digits);

respond([
    'ok'       => true,
    'device'   => $cfg['DEVICE'],
    'age'      => $age,
    'stale'    => $age > STALE_AFTER,
    'watt'     => $round($watt, 2),
    'celsius'  => $round($celsius, 1),
    'avg'      => $round($avg, 2),
    'min'      => $round($min, 2),
    'max'      => $round($max, 2),
    'kwh_year' => $round($kwhYear, 1),
    'eur_year' => $round($kwhYear * $cfg['PRICE_KWH'], 2),
    'hours'    => $hours,
    'step'     => $step,
    'price'    => $cfg['PRICE_KWH'],
    'series'   => array_map(fn($p) => ['t' => $p[0], 'w' => $round($p[1], 2)], $result[3] ?? []),
]);

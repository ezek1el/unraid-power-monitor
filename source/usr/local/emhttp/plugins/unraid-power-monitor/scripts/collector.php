<?PHP
/*
 * unraid-power-monitor - Collector
 * Liest FRITZ!Smart Energy Steckdosen aus und schreibt die Messwerte nach InfluxDB.
 *
 * Aufruf: php collector.php [-c CONFIG] [-v] [-n]
 *   -c  absoluter Pfad zur Konfiguration
 *   -v  geschriebene Zeilen ausgeben
 *   -n  nur auslesen und anzeigen, nichts nach InfluxDB schreiben
 */
if (PHP_SAPI !== 'cli') exit;   // liegt im Webverzeichnis, ist aber nur fuer Cron gedacht

require __DIR__ . '/../include/config.php';

const CONFIG         = '/mnt/cache/appdata/fritzpower/config';
const STATE_DIR      = '/var/run/unraid-power-monitor';   // im RAM und nur fuer root zugaenglich
const TIMEOUT        = 10;        // Sekunden je HTTP-Anfrage
const SID_TTL        = 19 * 60;   // die Box haelt eine SID 20 min, jeder Zugriff verlaengert sie
const MAX_BLOCK_WAIT = 15;        // so lange wird eine Login-Sperre der Box abgewartet
const RETRY_AFTER    = 300;       // Pause nach abgelehntem Login
const NO_SID         = '0000000000000000';

/* Erwartbarer Fehler: wird als eine Zeile gemeldet. */
class CollectorError extends Exception {}

/* Liefert [Statuscode, Antwort]. Weiterleitungen folgt cURL von sich aus nicht. */
function http(string $url, ?string $body = null, array $options = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, $options + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT,
        CURLOPT_PROXY          => '',   // sonst liefen Zugangsdaten ueber den "Outgoing Proxy" von Unraid
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,   // cURL beherrscht auch file://, und Cron laeuft als root
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);

    $answer = curl_exec($ch);
    if ($answer === false) {
        throw new CollectorError(parse_url($url, PHP_URL_HOST) . ' nicht erreichbar: ' . curl_error($ch));
    }
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer];
}

/* Adresse des Standardgateways, im Heimnetz ist das die FRITZ!Box. */
function defaultGateway(string $table): string {
    $routes = [];
    foreach (array_slice(explode("\n", trim($table)), 1) as $line) {
        [, $target, $gateway, , , , $metric, $mask] = preg_split('/\s+/', $line);
        if (hexdec($target) === 0 && hexdec($mask) === 0 && hexdec($gateway) !== 0) {
            $routes[(int)$metric] = $gateway;
        }
    }
    if (!$routes) throw new CollectorError('Kein Standardgateway gefunden, bitte FB_HOST in der Config setzen');

    // Der Kernel gibt die Adresse hexadezimal und mit dem letzten Byte zuerst aus
    return implode('.', array_map('hexdec', array_reverse(str_split($routes[min(array_keys($routes))], 2))));
}

function loadConfig(string $path): array {
    $text = @file_get_contents($path);
    if ($text === false) throw new CollectorError("Config $path ist nicht lesbar");

    $cfg = [];
    foreach (explode("\n", $text) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (preg_match('/^(["\'])(.*)\1$/', $value, $quoted)) $value = $quoted[2];   // KEY="wert" ist erlaubt
        $cfg[$key] = $value;
    }

    $missing = array_diff(['FB_USER', 'FB_PASS', 'INFLUX_URL', 'INFLUX_DB'], array_keys($cfg));
    if ($missing) throw new CollectorError("In $path fehlt: " . implode(', ', $missing));

    if (($cfg['FB_HOST'] ?? '') === '') $cfg['FB_HOST'] = defaultGateway(file_get_contents('/proc/net/route'));
    return $cfg;
}

function saveState(string $name, string $value): void {
    if (!is_dir(STATE_DIR)) mkdir(STATE_DIR, 0700, true);
    file_put_contents(STATE_DIR . "/$name", $value);
}

/* Antwort auf die Challenge der Box: PBKDF2 ab FRITZ!OS 7.24, sonst MD5. */
function loginResponse(string $challenge, string $password): string {
    if (preg_match('/^2\$(\d+)\$((?:[0-9a-f]{2})+)\$(\d+)\$((?:[0-9a-f]{2})+)$/i', $challenge, $m)) {
        [, $iterations1, $salt1, $iterations2, $salt2] = $m;
        $hash = hash_pbkdf2('sha256', $password, hex2bin($salt1), (int)$iterations1, 0, true);
        return $salt2 . '$' . hash_pbkdf2('sha256', $hash, hex2bin($salt2), (int)$iterations2);
    }
    if (str_contains($challenge, '$')) throw new CollectorError("Unbekanntes Challenge-Format der FRITZ!Box: $challenge");

    // MD5-Verfahren aelterer Boxen: Zeichen ausserhalb von ISO-8859-1 zaehlen als "."
    $legacy = preg_replace('/[^\x{00}-\x{FF}]/u', '.', $password);
    return "$challenge-" . md5(mb_convert_encoding("$challenge-$legacy", 'UTF-16LE', 'UTF-8'));
}

/* Liefert [SID, Challenge, Sperrzeit in Sekunden] aus der Antwort von login_sid.lua. */
function sessionInfo(string $xml): array {
    $info = @simplexml_load_string($xml);
    if ($info === false || !isset($info->SID)) throw new CollectorError('Unerwartete Antwort von login_sid.lua');
    return [(string)$info->SID, (string)$info->Challenge, (int)$info->BlockTime];
}

function pauseLogin(int $seconds, string $reason): never {
    saveState('pause', (string)(time() + $seconds));
    throw new CollectorError("$reason - naechster Versuch ab " . date('H:i:s', time() + $seconds));
}

/* Nach einem abgelehnten Login nicht jede Minute erneut bei der Box anklopfen. */
function checkLoginPause(string $configPath): void {
    $file = STATE_DIR . '/pause';
    if (!is_file($file) || filemtime($configPath) > filemtime($file)) return;   // Zugangsdaten seither geaendert

    $until = (int)file_get_contents($file);
    if (time() < $until) {
        throw new CollectorError('Login pausiert bis ' . date('H:i:s', $until) . ", Config aendern oder $file loeschen hebt das auf");
    }
}

function newSid(array $cfg, string $configPath): string {
    checkLoginPause($configPath);
    $url = "http://{$cfg['FB_HOST']}/login_sid.lua?version=2";

    [$sid, $challenge, $block] = sessionInfo(http($url)[1]);
    if ($sid !== NO_SID) return $sid;   // Box verlangt im Heimnetz keine Anmeldung
    if ($block > MAX_BLOCK_WAIT) pauseLogin($block, "FRITZ!Box sperrt Anmeldungen noch $block s");
    sleep($block);

    [$sid, , $block] = sessionInfo(http($url, http_build_query([
        'username' => $cfg['FB_USER'],
        'response' => loginResponse($challenge, $cfg['FB_PASS']),
    ]))[1]);
    if ($sid === NO_SID) pauseLogin(max($block, RETRY_AFTER), 'Login abgelehnt, FB_USER/FB_PASS pruefen');
    return $sid;
}

/* Holt die Geraeteliste mit der gemerkten SID, bei Bedarf nach einer neuen Anmeldung. */
function deviceList(array $cfg, string $configPath): string {
    $url  = "http://{$cfg['FB_HOST']}/webservices/homeautoswitch.lua?switchcmd=getdevicelistinfos&sid=";
    $file = STATE_DIR . '/sid';
    $sid  = is_file($file) && time() - filemtime($file) < SID_TTL ? file_get_contents($file) : '';

    $code = 403;
    if (preg_match('/^[0-9a-f]{16}$/', $sid)) [$code, $xml] = http($url . $sid);
    if ($code === 403) {
        $sid = newSid($cfg, $configPath);
        [$code, $xml] = http($url . $sid);
        if ($code === 403) {
            throw new CollectorError("Anmeldung ok, aber kein Zugriff: dem FRITZ!Box-Benutzer fehlt das Recht 'Smart Home'");
        }
    }
    if ($code !== 200) throw new CollectorError("FRITZ!Box antwortet mit HTTP $code");

    saveState('sid', $sid);   // auch bei bekannter SID: der Zugriff hat sie auf der Box verlaengert
    return $xml;
}

/* Messwert als Zahl. null, wenn er fehlt oder "inval" drinsteht. */
function number(?SimpleXMLElement $value, int $divisor): ?float {
    return preg_match('/^-?\d+$/', (string)$value) ? (int)$value / $divisor : null;
}

/* Baut je verbundener Steckdose eine Zeile im Line Protocol von InfluxDB. */
function lineProtocol(string $xml): string {
    $list = @simplexml_load_string($xml);
    if ($list === false) throw new CollectorError('Antwort der FRITZ!Box ist kein gueltiges XML');

    $lines = [];
    foreach ($list->device as $device) {
        if (!isset($device->powermeter) || (string)$device->present !== '1') continue;

        $values = array_filter([
            'watt'      => number($device->powermeter->power, 1000),
            'volt'      => number($device->powermeter->voltage, 1000),
            'energy_wh' => number($device->powermeter->energy, 1),
            'celsius'   => number($device->temperature->celsius, 10),
        ], fn($value) => $value !== null);

        // Nur unkritische Zeichen, Komma oder Leerzeichen wuerden die Zeile zerlegen
        $ain  = preg_replace('/[^A-Za-z0-9:_-]/', '', (string)$device['identifier']);
        $name = fpm_slug((string)$device->name);
        if (!$values || $ain === '') continue;

        foreach ($values as $field => $value) $values[$field] = "$field=" . var_export((float)$value, true);
        $lines[] = 'power,device=' . ($name === '' ? $ain : $name) . ",ain=$ain " . implode(',', $values);
    }
    return implode("\n", $lines);
}

function writeInflux(array $cfg, string $lines): void {
    $login = ($cfg['INFLUX_USER'] ?? '') === '' ? [] : [
        CURLOPT_USERNAME => $cfg['INFLUX_USER'],
        CURLOPT_PASSWORD => $cfg['INFLUX_PASS'] ?? '',
    ];
    $query = http_build_query(['db' => $cfg['INFLUX_DB'], 'precision' => 's']);
    [$code, $answer] = http(rtrim($cfg['INFLUX_URL'], '/') . "/write?$query", $lines, $login);
    if ($code !== 204) {
        $reason = json_decode($answer, true)['error'] ?? 'Antwort stammt nicht von einer InfluxDB';
        throw new CollectorError("InfluxDB lehnt den Schreibvorgang ab (HTTP $code): $reason");
    }
}

ini_set('memory_limit', '64M');   // eine Geraeteliste hat wenige KB, das stoppt Antworten ohne Ende
$options = getopt('c:vn');

try {
    $path  = $options['c'] ?? CONFIG;
    $cfg   = loadConfig($path);
    $lines = lineProtocol(deviceList($cfg, $path));
    if ($lines === '') throw new CollectorError('Keine Messwerte gefunden (keine Steckdose verbunden?)');

    if (!isset($options['n'])) writeInflux($cfg, $lines);
    if (isset($options['n']) || isset($options['v'])) echo "$lines\n";
} catch (CollectorError $e) {
    // Fehlertexte enthalten Antworten der Gegenstelle, und User Scripts zeigt Ausgaben als HTML an
    fwrite(STDERR, 'collector: ' . strtr($e->getMessage(), '<>', '()') . "\n");
    exit(1);
}

<?PHP
/*
 * unraid-power-monitor - gemeinsame Konfiguration
 * Einzige Stelle, an der settings.cfg gelesen und geprueft wird.
 */

/* Macht aus dem Namen in der FRITZ!Box den Tag-Wert in InfluxDB: Steckdose Küche -> steckdose_kueche */
function fpm_slug(string $name): string {
    $name = strtr(mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    return preg_replace('/[^a-z0-9_]/u', '_', $name);
}

function fpm_config(): array {
    $cfg = [
        'INFLUX_URL'  => 'http://127.0.0.1:8086',
        'INFLUX_DB'   => 'fritzbox',
        'INFLUX_USER' => '',
        'INFLUX_PASS' => '',
        'DEVICE'      => 'steckdose_fileserver',
        'PRICE_KWH'   => '0.2656',
        'HISTORY_HRS' => '6',
        'REFRESH'     => '30',
        'WARN_WATT'   => '60',
        'HIGH_WATT'   => '100',
    ];

    // Unraids update.php schreibt KEY="wert" ohne Maskierung. parse_ini_file() verwirft bei einem "
    // im Kennwort die ganze Datei und ersetzt ${...}, deshalb hier zeilenweise lesen.
    $text = (string)@file_get_contents('/boot/config/plugins/unraid-power-monitor/settings.cfg');
    preg_match_all('/^[ \t]*(\w+)[ \t]*=[ \t]*"?(.*?)"?[ \t\r]*$/m', $text, $lines, PREG_SET_ORDER);
    foreach ($lines as [, $key, $value]) {
        if (isset($cfg[$key])) $cfg[$key] = $value;
    }

    foreach (['PRICE_KWH', 'WARN_WATT', 'HIGH_WATT'] as $key) {
        $cfg[$key] = max(0.0, (float)str_replace(',', '.', $cfg[$key]));
    }
    $cfg['HISTORY_HRS'] = max(1, min(168, (int)$cfg['HISTORY_HRS']));
    $cfg['REFRESH']     = max(10, min(300, (int)$cfg['REFRESH']));

    // Uebrig bleiben nur a-z, 0-9 und _, damit ist der Wert auch in der Abfrage unbedenklich
    $cfg['DEVICE'] = fpm_slug(trim($cfg['DEVICE']));

    return $cfg;
}

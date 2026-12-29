# Unraid Power Monitor

Unraid-Plugin, das den Stromverbrauch einer FRITZ!Smart Energy Steckdose im
Dashboard anzeigt. Die Daten kommen aus einer InfluxDB, die von einem
Collector-Script befüllt wird.

![Version](https://img.shields.io/badge/version-2026.12.29a-blue)
![Unraid](https://img.shields.io/badge/unraid-%3E%3D6.12-orange)

## Was es zeigt

- Aktuelle Leistung in Watt, farbcodiert nach frei wählbaren Schwellen
- Alter des Messwerts, veraltete Werte erscheinen grau
- Sparkline über den gewählten Zeitraum
- Mittel-, Min- und Maximalwert
- Temperatur der Steckdose
- Hochrechnung auf kWh und Euro pro Jahr, berechnet aus dem Mittelwert

## Voraussetzungen

- InfluxDB 1.x, erreichbar vom Unraid-Server
- Plugin *User Scripts*, das den mitgelieferten Collector jede Minute startet
- FRITZ!Box mit mindestens einer FRITZ!Smart Energy Steckdose

## Installation

In Unraid unter **Plugins → Install Plugin** folgende URL eintragen:

```
https://raw.githubusercontent.com/ezek1el/unraid-power-monitor/main/unraid-power-monitor.plg
```

Anschließend unter **Settings → Power Monitor** konfigurieren.
Der Button *Verbindung testen* prüft mit den gespeicherten Einstellungen, ob
InfluxDB antwortet und Daten für das angegebene Gerät vorliegen.

## Datenformat

Das Plugin erwartet ein Measurement `power` mit einem Tag `device` und
den Feldern `watt` sowie optional `celsius`:

```
power,device=steckdose_fileserver,ain=116300000000 watt=41.05,volt=237.0,energy_wh=2046608,celsius=21.5
```

## Collector

Der Collector liest die Steckdosen aus der FRITZ!Box und schreibt die Messwerte in
die InfluxDB. Er wird mit dem Plugin installiert und läuft mit dem PHP von Unraid.

Konfiguration nach `/mnt/cache/appdata/fritzpower/config`:

```ini
FB_USER=<username>
FB_PASS=<password>
INFLUX_URL=http://127.0.0.1:8086
INFLUX_DB=fritzbox
```

| Schlüssel | Bedeutung |
|---|---|
| `FB_HOST` | Adresse der FRITZ!Box. Ohne Angabe wird das Standardgateway verwendet |
| `FB_USER`, `FB_PASS` | FRITZ!Box-Benutzer. Die Berechtigung *Smart Home* genügt |
| `INFLUX_URL` | `http://127.0.0.1:8086`, wenn InfluxDB auf demselben Server läuft |
| `INFLUX_USER`, `INFLUX_PASS` | Nur bei InfluxDB mit Anmeldung |

Die Konfiguration enthält ein Kennwort im Klartext, deshalb darf nur root an den
Ordner:

```bash
chown -R root:root /mnt/cache/appdata/fritzpower
chmod 700 /mnt/cache/appdata/fritzpower
chmod 600 /mnt/cache/appdata/fritzpower/config
```

Datenbank anlegen:

```bash
docker exec -it Influxdb influx -execute "CREATE DATABASE fritzbox"
```

Probelauf, der nur anzeigt und nichts schreibt:

```bash
php /usr/local/emhttp/plugins/unraid-power-monitor/scripts/collector.php -n
```

Als User-Script mit Cron `* * * * *` einrichten:

```bash
#!/bin/bash
php /usr/local/emhttp/plugins/unraid-power-monitor/scripts/collector.php
```

Das Script nicht nach `appdata` kopieren: Wer dort schreiben darf, könnte es
austauschen, und Cron führt es als root aus. In den Plugin-Ordner schreibt nur root.

## InfluxDB absichern

InfluxDB 1.x läuft ohne weitere Einstellung ohne Anmeldung: Jedes Gerät im Netz
kann Daten lesen, ändern und löschen. Greifen nur Dienste auf dem Server selbst
zu, genügt es, den Port an den Server zu binden: Im Docker-Template den Port
8086 entfernen und unter *Extra Parameters* `-p 127.0.0.1:8086:8086` eintragen.
Container im selben Docker-Netz erreichen die Datenbank weiterhin über ihren Namen.
Collector und Plugin müssen dafür `http://127.0.0.1:8086` als URL verwenden. Vor
Docker 28.0.0 bleibt der Port trotz der Bindung für Geräte im selben Netzsegment
erreichbar.

Sollen andere Geräte zugreifen, erst getrennte Benutzer anlegen und danach die
Anmeldung mit der Umgebungsvariable `INFLUXDB_HTTP_AUTH_ENABLED=true` einschalten:

```sql
CREATE USER admin WITH PASSWORD '<password>' WITH ALL PRIVILEGES
CREATE USER collector WITH PASSWORD '<password>'
GRANT WRITE ON fritzbox TO collector
CREATE USER dashboard WITH PASSWORD '<password>'
GRANT READ ON fritzbox TO dashboard
```

`collector` gehört in die Konfiguration des Collectors, `dashboard` in die
Einstellungen des Plugins.

## Lizenz

MIT

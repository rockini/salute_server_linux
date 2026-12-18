# salute_server_linux

Script PHP che controlla la salute hardware e software di un server **Ubuntu 20.04 / 22.04**
e produce un report HTML molto sintetico in una variabile PHP.

## Controlli eseguiti

| Area | Cosa controlla | Fonte |
|---|---|---|
| RAID software | array degradati `[U_]`, dischi guasti `(F)`, array inattivi, resync/recovery in corso | `/proc/mdstat` |
| RAID hardware | volumi non `Optl`, dischi guasti/in rebuild (LSI MegaRAID, Dell PERC); unità non OK (HP) | `storcli64`/`perccli64`, `ssacli` (se presenti) |
| ZFS | pool non sani | `zpool status -x` (se presente) |
| SMART dischi | stato FAILING, settori riallocati/pending/illeggibili, usura e critical warning NVMe, difetti SAS, temperatura | `smartctl` (pacchetto `smartmontools`) |
| fstab | voci previste ma non montate, swap non attivo, filesystem finiti in sola lettura | `/etc/fstab`, `/proc/self/mountinfo`, `/proc/swaps` |
| Spazio disco | percentuale usata e inode, con soglie anche per singolo mount; df bloccato (mount di rete appeso) | `df` |
| Memoria | errori ECC correggibili/non correggibili per banco; uso RAM e swap | EDAC `/sys/devices/system/edac`, `/proc/meminfo` |
| Temperature | CPU/chipset (massimo per sensore) | `/sys/class/hwmon` |
| CPU | load average 15 min per core | `/proc/loadavg` |
| Log kernel | errori I/O, errori filesystem, reset SATA/NVMe, MCE/errori hardware, OOM killer, guasti RAID nelle ultime N ore | `journalctl -k` |
| Servizi | unità systemd fallite, servizi obbligatori non attivi | `systemctl` |
| Sistema | orologio NTP non sincronizzato, riavvio richiesto, aggiornamenti di sicurezza pendenti | `timedatectl`, `/var/run/reboot-required`, `apt-check` |

I controlli il cui strumento non è installato vengono saltati senza errori (tranne SMART, che segnala
un warning se manca `smartmontools`; la severità si cambia con `smart_mancante_sev`).

## Requisiti

- PHP CLI 7.4+ (`apt install php-cli`)
- `apt install smartmontools` (consigliato)
- Esecuzione come **root** (SMART, RAID e log del kernel lo richiedono)

## Configurazione

Tutti i parametri sono nell'array `$CFG` all'inizio di `salute_server.php`. Il principale:

```php
'livello_report' => 2,   // 1 = tutte le info, 2 = warning ed errori, 3 = solo errori
```

Si può sovrascrivere da riga di comando con `--livello=1|2|3`.

## Risultato

Al termine dello script sono disponibili:

- `$SALUTE_HTML`: il report HTML (stringa, stili inline, adatto anche alle email)
- `$SALUTE_STATO`: `0` OK, `1` WARNING, `2` ERRORE
- `$RISULTATI`: elenco grezzo `array(severità, categoria, messaggio)`

Il proprio codice va inserito nella sezione `IL TUO CODICE` in fondo al file.
Se lanciato direttamente da riga di comando, lo script stampa l'HTML ed esce con codice 0/1/2.

## Crontab

```
# ogni giorno alle 7:00
0 7 * * * /usr/bin/php /opt/salute_server_linux/salute_server.php >/dev/null 2>&1
```

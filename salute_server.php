<?php
/**
 * salute_server.php
 * -----------------------------------------------------------------------------
 * Controllo della salute hardware/software di un server Ubuntu 20.04 / 22.04.
 * Pensato per essere lanciato da crontab (come root).
 *
 * Il risultato e' una stringa HTML sintetica nella variabile $SALUTE_HTML
 * e lo stato globale in $SALUTE_STATO (0 = OK, 1 = WARNING, 2 = ERRORE).
 * Inserire il proprio codice di gestione nella sezione "IL TUO CODICE" in fondo.
 *
 * Compatibile con PHP 7.4 (Ubuntu 20.04) e PHP 8.x (Ubuntu 22.04).
 * -----------------------------------------------------------------------------
 */

// =============================================================================
// PARAMETRI (modificare qui)
// =============================================================================
$CFG = array(
    // Livello del report: 1 = tutte le info, 2 = warning ed errori, 3 = solo errori
    // (sovrascrivibile da riga di comando con --livello=N)
    'livello_report'        => 2,

    // Nome mostrato nel report (vuoto = hostname della macchina)
    'nome_server'           => '',

    // Timeout massimo in secondi per ogni comando esterno
    'timeout_comando'       => 60,

    // --- Spazio disco (percentuale di utilizzo) ---
    'disco_warn_pct'        => 85,
    'disco_err_pct'         => 95,
    'inode_warn_pct'        => 85,
    'inode_err_pct'         => 95,
    // Tipi di filesystem da ignorare nel controllo spazio
    'fs_tipi_esclusi'       => array('tmpfs', 'devtmpfs', 'squashfs', 'overlay', 'iso9660', 'udf', 'ramfs', 'efivarfs', 'fuse.snapfuse'),
    // Punti di mount da ignorare (spazio disco e fstab)
    'mount_esclusi'         => array(),
    // Soglie personalizzate per singolo mount: '/backup' => array(warn, err)
    'soglie_mount'          => array(
        // '/backup' => array(95, 98),
    ),

    // --- fstab ---
    // Severita' per un mount previsto in fstab ma non montato: 2 = errore, 1 = warning
    // (le voci con opzione "nofail" vengono sempre segnalate come warning)
    'fstab_non_montato_sev' => 2,

    // --- RAID ---
    'controlla_mdadm'       => true,   // RAID software (/proc/mdstat)
    'controlla_raid_hw'     => true,   // storcli/perccli (LSI/Dell PERC), ssacli (HP)
    'controlla_zfs'         => true,

    // --- SMART dischi (richiede smartmontools) ---
    'controlla_smart'       => true,
    'smart_mancante_sev'    => 1,      // severita' se smartctl non e' installato
    'smart_realloc_warn'    => 1,      // settori riallocati (attributo 5): warning da...
    'smart_realloc_err'     => 50,     // ...errore da
    'smart_pending_err'     => 1,      // settori pending/uncorrectable (197/198): errore da
    'nvme_usura_warn_pct'   => 80,     // NVMe "percentage used"
    'nvme_usura_err_pct'    => 95,

    // --- Memoria ---
    'controlla_edac'        => true,   // errori ECC (EDAC)
    'edac_ce_warn'          => 1,      // errori correggibili: warning da
    'ram_warn_pct'          => 90,     // RAM usata (100 - MemAvailable)
    'ram_err_pct'           => 97,
    'swap_warn_pct'         => 50,
    'swap_err_pct'          => 90,

    // --- Temperature ---
    'controlla_temperature' => true,
    'temp_cpu_warn'         => 80,
    'temp_cpu_err'          => 90,
    'temp_disco_warn'       => 50,
    'temp_disco_err'        => 60,

    // --- Carico CPU (load average 15 minuti / numero core) ---
    'load_warn_per_core'    => 1.5,
    'load_err_per_core'     => 3.0,

    // --- Log del kernel (ultime N ore) ---
    'controlla_log_kernel'  => true,
    'log_ore'               => 24,
    // regex => array(severita', descrizione)
    'log_pattern'           => array(
        '/I\/O error|blk_update_request: .*error|critical medium error/i' => array(2, 'Errori I/O disco'),
        '/EXT4-fs error|XFS .*(corruption|internal error)|BTRFS (error|critical)/i' => array(2, 'Errori filesystem'),
        '/ata\d+.*(failed command|exception Emask|hard resetting link)/i' => array(1, 'Errori/reset SATA'),
        '/nvme\d+.*(timeout|controller is down|reset)/i'               => array(1, 'Errori/reset NVMe'),
        // case-sensitive: evita di contare i messaggi informativi di caricamento EDAC/MCE
        '/\[Hardware Error\]|Machine check events logged|EDAC .*\b\d+ (CE|UE)\b|MEMORY ERROR/' => array(2, 'Errori hardware (MCE/EDAC)'),
        '/Out of memory|oom-kill|invoked oom-killer/i'                  => array(1, 'Out of memory (OOM killer)'),
        '/md\/raid.*(Disk failure|Operation continuing on)/i'           => array(2, 'Guasto disco RAID software'),
    ),
    // Righe del log da ignorare sempre (regex), es. messaggi informativi all'avvio
    'log_esclusioni'        => array(
        '/EDAC .*(Giving out device|Ver: |registered|loaded)/i',
        '/mce: (CPU\d+: )?(Thermal monitoring|Machine check injector)/i',
    ),

    // --- Servizi systemd ---
    'controlla_unita_fallite' => true,      // systemctl --failed
    'servizi_obbligatori'   => array('cron', 'ssh'),   // devono essere "active"
    // Unità fallite da non segnalare come errore (mostrate solo come info al livello 1)
    'unita_fallite_ignorate' => array('apport-autoreport.service', 'fwupd-refresh.service'),

    // --- Altri controlli ---
    'controlla_ntp'         => true,   // orologio sincronizzato
    'controlla_aggiornamenti' => true, // aggiornamenti di sicurezza pendenti
    'controlla_reboot'      => true,   // riavvio richiesto
    'aggiornamenti_sev'     => 1,      // severita' aggiornamenti sicurezza pendenti
    'reboot_sev'            => 1,      // severita' riavvio richiesto
);

// =============================================================================
// FUNZIONI DI SUPPORTO
// =============================================================================

/** Risultati: array di array(severita' 0/1/2, categoria, messaggio) */
$RISULTATI = array();

function aggiungi($sev, $cat, $msg)
{
    global $RISULTATI;
    $RISULTATI[] = array((int)$sev, $cat, $msg);
}

/** Esegue un comando con timeout e locale C. Restituisce l'output (stdout). */
function esegui($cmd, &$rc = null, $con_stderr = false)
{
    global $CFG;
    $out = array();
    $rc = 0;
    $full = 'LC_ALL=C timeout -k 5 ' . (int)$CFG['timeout_comando'] . ' ' . $cmd . ($con_stderr ? ' 2>&1' : ' 2>/dev/null');
    exec($full, $out, $rc);
    return implode("\n", $out);
}

/** Path del comando se esiste, altrimenti stringa vuota */
function trova_comando($nome)
{
    foreach (array('/usr/sbin/', '/usr/bin/', '/sbin/', '/bin/', '/usr/local/sbin/', '/usr/local/bin/', '/opt/MegaRAID/storcli/', '/opt/MegaRAID/perccli/') as $d) {
        if (is_executable($d . $nome)) {
            return $d . $nome;
        }
    }
    return '';
}

function leggi_file($f)
{
    $s = @file_get_contents($f);
    return $s === false ? '' : $s;
}

/** Decodifica gli escape ottali di fstab/mountinfo (es. \040 = spazio) */
function decodifica_ottale($s)
{
    return preg_replace_callback('/\\\\([0-7]{3})/', function ($m) {
        return chr(octdec($m[1]));
    }, $s);
}

function soglia($valore, $warn, $err)
{
    if ($valore >= $err) {
        return 2;
    }
    if ($valore >= $warn) {
        return 1;
    }
    return 0;
}

function fmt_bytes($b)
{
    $u = array('B', 'K', 'M', 'G', 'T', 'P');
    $i = 0;
    while ($b >= 1024 && $i < count($u) - 1) {
        $b /= 1024;
        $i++;
    }
    return ($i == 0 ? $b : number_format($b, 1, ',', '')) . $u[$i];
}

// =============================================================================
// CONTROLLI
// =============================================================================

function check_prerequisiti()
{
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        aggiungi(1, 'Sistema', 'Script non eseguito come root: alcuni controlli (SMART, RAID, log) possono essere incompleti');
    }
    $os = leggi_file('/etc/os-release');
    if (preg_match('/^PRETTY_NAME="?([^"\n]*)/m', $os, $m)) {
        $up = (int)floatval(leggi_file('/proc/uptime'));
        $gg = intdiv($up, 86400);
        $hh = intdiv($up % 86400, 3600);
        aggiungi(0, 'Sistema', $m[1] . ', kernel ' . php_uname('r') . ', uptime ' . $gg . 'g ' . $hh . 'h');
    }
}

/** RAID software mdadm */
function check_mdadm()
{
    $mdstat = leggi_file('/proc/mdstat');
    if ($mdstat === '' || !preg_match('/^md\S+\s*:/m', $mdstat)) {
        return; // nessun RAID software
    }
    $blocchi = preg_split('/\n(?=md\S+\s*:)/', $mdstat);
    foreach ($blocchi as $b) {
        if (!preg_match('/^(md\S+)\s*:\s*(\S+)\s*(\(\S+\)\s*)?(raid\d+|linear|multipath)?\s*(.*)$/m', $b, $m)) {
            continue;
        }
        $nome = $m[1];
        $stato = $m[2];
        $tipo = isset($m[4]) ? $m[4] : '';
        $membri = isset($m[5]) ? $m[5] : '';
        $sev = 0;
        $note = array();

        if ($stato !== 'active') {
            $sev = 2;
            $note[] = 'stato ' . $stato;
        }
        if (strpos($b, '(F)') !== false) {
            $sev = 2;
            preg_match_all('/(\S+)\[\d+\]\(F\)/', $membri, $f);
            $note[] = 'disco guasto: ' . implode(', ', $f[1]);
        }
        $mappa = '';
        if (preg_match('/\[(\d+)\/(\d+)\]\s*\[([U_]+)\]/', $b, $u)) {
            $mappa = '[' . $u[3] . ']';
            if ((int)$u[2] < (int)$u[1] || strpos($u[3], '_') !== false) {
                $sev = 2;
                $note[] = 'DEGRADATO ' . $u[2] . '/' . $u[1] . ' dischi attivi';
            }
        }
        if (preg_match('/(recovery|resync|reshape|check)\s*=\s*([\d.]+%)[^\n]*?finish=(\S+)/', $b, $r)) {
            $sev = max($sev, $r[1] === 'check' ? 0 : 1);
            $note[] = $r[1] . ' ' . $r[2] . ' (fine ' . $r[3] . ')';
        }
        $msg = implode(' ', array_filter(array($nome, $tipo, $mappa))) . ($note ? ': ' . implode('; ', $note) : ' OK');
        aggiungi($sev, 'RAID', $msg);
    }
}

/** RAID hardware: storcli/perccli (LSI MegaRAID, Dell PERC) e ssacli (HP) */
function check_raid_hw()
{
    foreach (array('storcli64', 'storcli', 'perccli64', 'perccli') as $bin) {
        $p = trova_comando($bin);
        if ($p === '') {
            continue;
        }
        $vd = json_decode(esegui(escapeshellarg($p) . ' /call/vall show J'), true);
        $pd = json_decode(esegui(escapeshellarg($p) . ' /call/eall/sall show J'), true);
        if (!is_array($vd) || !isset($vd['Controllers'])) {
            aggiungi(1, 'RAID HW', $bin . ': output non interpretabile');
            break;
        }
        foreach ($vd['Controllers'] as $c) {
            $nc = isset($c['Command Status']['Controller']) ? $c['Command Status']['Controller'] : '?';
            $lista = isset($c['Response Data']['Virtual Drives']) ? $c['Response Data']['Virtual Drives'] : array();
            foreach ($lista as $v) {
                $st = isset($v['State']) ? $v['State'] : '?';
                $sev = $st === 'Optl' ? 0 : ($st === 'Rec' ? 1 : 2);
                aggiungi($sev, 'RAID HW', 'c' . $nc . ' VD ' . $v['DG/VD'] . ' ' . $v['TYPE'] . ' ' . $v['Size'] . ': ' . $st);
            }
        }
        if (is_array($pd) && isset($pd['Controllers'])) {
            foreach ($pd['Controllers'] as $c) {
                $nc = isset($c['Command Status']['Controller']) ? $c['Command Status']['Controller'] : '?';
                $lista = isset($c['Response Data']['Drive Information']) ? $c['Response Data']['Drive Information'] : array();
                $ok = 0;
                foreach ($lista as $d) {
                    $st = isset($d['State']) ? $d['State'] : '?';
                    if (in_array($st, array('Onln', 'UGood', 'GHS', 'DHS', 'JBOD'), true)) {
                        $ok++;
                        continue;
                    }
                    $sev = $st === 'Rbld' ? 1 : 2;
                    aggiungi($sev, 'RAID HW', 'c' . $nc . ' disco ' . $d['EID:Slt'] . ' ' . (isset($d['Model']) ? trim($d['Model']) : '') . ': ' . $st);
                }
                aggiungi(0, 'RAID HW', 'c' . $nc . ': ' . $ok . ' dischi fisici OK');
            }
        }
        break; // un solo tool LSI basta
    }

    $ssa = trova_comando('ssacli');
    if ($ssa === '') {
        $ssa = trova_comando('hpssacli');
    }
    if ($ssa !== '') {
        $out = esegui(escapeshellarg($ssa) . ' ctrl all show config');
        $ok = 0;
        foreach (explode("\n", $out) as $riga) {
            if (!preg_match('/^\s*(logicaldrive|physicaldrive)\s+(\S+)\s+\((.*)\)\s*$/', $riga, $m)) {
                continue;
            }
            $parti = array_map('trim', explode(',', $m[3]));
            $st = end($parti);
            if ($st === 'OK') {
                $ok++;
                continue;
            }
            $sev = stripos($st, 'rebuild') !== false || stripos($st, 'recover') !== false ? 1 : 2;
            aggiungi($sev, 'RAID HW', $m[1] . ' ' . $m[2] . ': ' . $st);
        }
        aggiungi(0, 'RAID HW', 'ssacli: ' . $ok . ' unità OK');
    }
}

function check_zfs()
{
    $z = trova_comando('zpool');
    if ($z === '') {
        return;
    }
    $out = trim(esegui(escapeshellarg($z) . ' status -x', $rc, true));
    if ($out === '' || stripos($out, 'no pools available') !== false) {
        return;
    }
    if (stripos($out, 'all pools are healthy') !== false) {
        aggiungi(0, 'ZFS', 'Tutti i pool sono sani');
        return;
    }
    preg_match_all('/^\s*(pool|state):\s*(\S+)/m', $out, $m, PREG_SET_ORDER);
    $desc = array();
    foreach ($m as $x) {
        $desc[] = $x[2];
    }
    aggiungi(2, 'ZFS', 'Pool con problemi: ' . ($desc ? implode(' ', $desc) : substr($out, 0, 200)));
}

/** Mount presenti: mountpoint => array(tipo, opzioni) */
function mount_attivi()
{
    $res = array();
    foreach (explode("\n", leggi_file('/proc/self/mountinfo')) as $riga) {
        $p = explode(' ', $riga);
        if (count($p) < 10) {
            continue;
        }
        $sep = array_search('-', $p, true);
        $mp = decodifica_ottale($p[4]);
        $res[$mp] = array($sep !== false ? $p[$sep + 1] : '', $p[5]);
    }
    return $res;
}

/** Voci di fstab montate / non montate / montate read-only */
function check_fstab()
{
    global $CFG;
    $attivi = mount_attivi();
    $swap_attivi = array();
    foreach (array_slice(explode("\n", trim(leggi_file('/proc/swaps'))), 1) as $riga) {
        $c = preg_split('/\s+/', trim($riga));
        if ($c[0] !== '') {
            $swap_attivi[] = @realpath(decodifica_ottale($c[0])) ?: decodifica_ottale($c[0]);
        }
    }

    $n_ok = 0;
    foreach (explode("\n", leggi_file('/etc/fstab')) as $riga) {
        $riga = trim($riga);
        if ($riga === '' || $riga[0] === '#') {
            continue;
        }
        $c = preg_split('/\s+/', $riga);
        if (count($c) < 3) {
            continue;
        }
        $dev = decodifica_ottale($c[0]);
        $mp = decodifica_ottale($c[1]);
        $tipo = $c[2];
        $opz = isset($c[3]) ? explode(',', $c[3]) : array('defaults');
        if (in_array('noauto', $opz, true) || in_array($mp, $CFG['mount_esclusi'], true)) {
            continue;
        }
        $sev_mancante = in_array('nofail', $opz, true) ? 1 : (int)$CFG['fstab_non_montato_sev'];

        if ($tipo === 'swap') {
            $reale = $dev;
            if (preg_match('/^(UUID|LABEL|PARTUUID|PARTLABEL)=/', $dev)) {
                $reale = trim(esegui('findfs ' . escapeshellarg($dev)));
            }
            $reale = @realpath($reale) ?: $reale;
            if ($reale === '' || !in_array($reale, $swap_attivi, true)) {
                aggiungi($sev_mancante, 'Mount', 'Swap ' . $dev . ' in fstab ma NON attivo');
            } else {
                $n_ok++;
            }
            continue;
        }
        if ($mp === 'none' || $mp === '' || $mp[0] !== '/') {
            continue;
        }
        if (!isset($attivi[$mp])) {
            aggiungi($sev_mancante, 'Mount', $mp . ' (' . $dev . ') previsto in fstab ma NON montato');
            continue;
        }
        // montato in sola lettura quando fstab non lo prevede (tipico dopo errori del FS)
        $opz_attive = explode(',', $attivi[$mp][1]);
        if (in_array('ro', $opz_attive, true) && !in_array('ro', $opz, true) && $attivi[$mp][0] !== 'autofs') {
            aggiungi(2, 'Mount', $mp . ' montato in SOLA LETTURA (possibili errori filesystem)');
            continue;
        }
        $n_ok++;
    }
    aggiungi(0, 'Mount', $n_ok . ' voci fstab montate correttamente');
}

/** Spazio disco e inode */
function check_spazio()
{
    global $CFG;
    $x = '';
    foreach ($CFG['fs_tipi_esclusi'] as $t) {
        $x .= ' -x ' . escapeshellarg($t);
    }
    $dati = array();
    foreach (array('blocchi' => '-P -k -T', 'inode' => '-P -i -T') as $k => $opt) {
        $out = esegui('df ' . $opt . $x, $rc);
        foreach (array_slice(explode("\n", $out), 1) as $riga) {
            // Filesystem Tipo Totale Usati Disponibili Uso% Mountpoint
            if (!preg_match('/^(\S+)\s+(\S+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+|-)%?\s+(.+)$/', $riga, $m)) {
                continue;
            }
            $dati[$m[7]][$k] = array('dev' => $m[1], 'tot' => (float)$m[3], 'usati' => (float)$m[4], 'disp' => (float)$m[5]);
        }
        if ($rc === 124) {
            aggiungi(2, 'Disco', 'Comando df bloccato (timeout): possibile mount di rete non raggiungibile');
        }
    }
    foreach ($dati as $mp => $d) {
        if (in_array($mp, $CFG['mount_esclusi'], true) || !isset($d['blocchi'])) {
            continue;
        }
        $warn = $CFG['disco_warn_pct'];
        $err = $CFG['disco_err_pct'];
        if (isset($CFG['soglie_mount'][$mp])) {
            list($warn, $err) = $CFG['soglie_mount'][$mp];
        }
        $b = $d['blocchi'];
        $den = $b['usati'] + $b['disp'];
        $pct = $den > 0 ? (int)ceil($b['usati'] * 100 / $den) : 0;
        $sev = soglia($pct, $warn, $err);
        aggiungi($sev, 'Disco', $mp . ' ' . $pct . '% usato (liberi ' . fmt_bytes($b['disp'] * 1024) . ' su ' . fmt_bytes($b['tot'] * 1024) . ')');

        if (isset($d['inode']) && $d['inode']['tot'] > 0) {
            $i = $d['inode'];
            $ipct = (int)ceil($i['usati'] * 100 / $i['tot']);
            $isev = soglia($ipct, $CFG['inode_warn_pct'], $CFG['inode_err_pct']);
            if ($isev > 0) {
                aggiungi($isev, 'Disco', $mp . ' inode ' . $ipct . '% usati');
            }
        }
    }
}

/** SMART dei dischi (smartmontools >= 7, output JSON) */
function check_smart()
{
    global $CFG;
    $sc = trova_comando('smartctl');
    if ($sc === '') {
        aggiungi($CFG['smart_mancante_sev'], 'SMART', 'smartctl non installato (apt install smartmontools)');
        return;
    }
    $scan = esegui(escapeshellarg($sc) . ' --scan');
    $visti = array();
    $n_ok = 0;
    foreach (explode("\n", $scan) as $riga) {
        if (!preg_match('/^(\S+)\s+-d\s+(\S+)/', $riga, $m)) {
            continue;
        }
        $dev = $m[1];
        $tipo = $m[2];
        $json = esegui(escapeshellarg($sc) . ' -j -H -A -i -d ' . escapeshellarg($tipo) . ' ' . escapeshellarg($dev), $rc);
        $j = json_decode($json, true);
        $nome = $dev . ($tipo !== 'sat' && $tipo !== 'nvme' && $tipo !== 'scsi' ? " ($tipo)" : '');
        if (!is_array($j)) {
            aggiungi(1, 'SMART', $nome . ': lettura SMART fallita');
            continue;
        }
        $serial = isset($j['serial_number']) ? $j['serial_number'] : $dev . $tipo;
        if (isset($visti[$serial])) {
            continue; // stesso disco visto da due percorsi
        }
        $visti[$serial] = true;
        $modello = isset($j['model_name']) ? $j['model_name'] : (isset($j['scsi_model_name']) ? $j['scsi_model_name'] : '');
        $nome .= $modello !== '' ? ' ' . $modello : '';

        if (!isset($j['smart_status']['passed'])) {
            // Bit 0-1: errore apertura/comando (es. disco virtuale o USB senza SMART)
            aggiungi(0, 'SMART', $nome . ': SMART non disponibile');
            continue;
        }
        $sev = 0;
        $note = array();
        if (!$j['smart_status']['passed'] || ($rc & 8)) {
            $sev = 2;
            $note[] = 'STATO SMART: FAILING';
        } elseif ($rc & 16) {
            $sev = 2;
            $note[] = 'attributi pre-guasto sotto soglia';
        }

        // Dischi ATA/SATA
        if (isset($j['ata_smart_attributes']['table'])) {
            $attr = array();
            foreach ($j['ata_smart_attributes']['table'] as $a) {
                $attr[(int)$a['id']] = isset($a['raw']['value']) ? (int)$a['raw']['value'] : 0;
            }
            if (!empty($attr[5])) {
                $s = soglia($attr[5], $CFG['smart_realloc_warn'], $CFG['smart_realloc_err']);
                $sev = max($sev, $s);
                $note[] = 'settori riallocati ' . $attr[5];
            }
            foreach (array(197 => 'settori pending', 198 => 'settori illeggibili') as $id => $desc) {
                if (!empty($attr[$id]) && ($attr[$id] & 0xFFFFFFFF) >= $CFG['smart_pending_err']) {
                    $sev = 2;
                    $note[] = $desc . ' ' . ($attr[$id] & 0xFFFFFFFF);
                }
            }
        }
        // Dischi NVMe
        if (isset($j['nvme_smart_health_information_log'])) {
            $n = $j['nvme_smart_health_information_log'];
            if (!empty($n['critical_warning'])) {
                $sev = 2;
                $note[] = 'critical warning 0x' . dechex($n['critical_warning']);
            }
            if (isset($n['percentage_used'])) {
                $s = soglia($n['percentage_used'], $CFG['nvme_usura_warn_pct'], $CFG['nvme_usura_err_pct']);
                $sev = max($sev, $s);
                if ($s > 0) {
                    $note[] = 'usura ' . $n['percentage_used'] . '%';
                }
            }
            if (!empty($n['media_errors'])) {
                $sev = max($sev, 1);
                $note[] = 'media errors ' . $n['media_errors'];
            }
        }
        // Dischi SAS/SCSI
        if (isset($j['scsi_grown_defect_list']) && $j['scsi_grown_defect_list'] > 0) {
            $s = soglia($j['scsi_grown_defect_list'], $CFG['smart_realloc_warn'], $CFG['smart_realloc_err']);
            $sev = max($sev, $s);
            $note[] = 'grown defects ' . $j['scsi_grown_defect_list'];
        }
        // Temperatura disco
        if ($CFG['controlla_temperature'] && isset($j['temperature']['current'])) {
            $t = (int)$j['temperature']['current'];
            $s = soglia($t, $CFG['temp_disco_warn'], $CFG['temp_disco_err']);
            if ($s > 0) {
                $sev = max($sev, $s);
                $note[] = 'temperatura ' . $t . '°C';
            }
        }
        if ($sev === 0) {
            $n_ok++;
            aggiungi(0, 'SMART', $nome . ': OK' . (isset($j['temperature']['current']) ? ' (' . $j['temperature']['current'] . '°C)' : ''));
        } else {
            aggiungi($sev, 'SMART', $nome . ': ' . implode('; ', $note));
        }
    }
    if (!$visti) {
        aggiungi(0, 'SMART', 'Nessun disco rilevato da smartctl');
    }
}

/** Errori di memoria ECC (EDAC) e uso di RAM/swap */
function check_memoria()
{
    global $CFG;
    if ($CFG['controlla_edac']) {
        $mcs = glob('/sys/devices/system/edac/mc/mc*', GLOB_ONLYDIR);
        if (!$mcs) {
            aggiungi(0, 'Memoria', 'EDAC non disponibile: errori ECC non monitorabili (RAM non ECC o driver assente)');
        } else {
            $tot_ce = 0;
            $tot_ue = 0;
            $dett = array();
            foreach ($mcs as $mc) {
                $tot_ce += (int)leggi_file($mc . '/ce_count');
                $tot_ue += (int)leggi_file($mc . '/ue_count');
                // dettaglio per banco (kernel recenti: dimm*, vecchi: csrow*)
                foreach (glob($mc . '/dimm*', GLOB_ONLYDIR) ?: array() as $dimm) {
                    $ce = (int)leggi_file($dimm . '/dimm_ce_count');
                    $ue = (int)leggi_file($dimm . '/dimm_ue_count');
                    if ($ce + $ue > 0) {
                        $lab = trim(leggi_file($dimm . '/dimm_label')) ?: basename($mc) . '/' . basename($dimm);
                        $dett[] = $lab . ' CE=' . $ce . ' UE=' . $ue;
                    }
                }
            }
            $sev = $tot_ue > 0 ? 2 : ($tot_ce >= $CFG['edac_ce_warn'] ? 1 : 0);
            $msg = 'ECC: errori correggibili ' . $tot_ce . ', NON correggibili ' . $tot_ue;
            if ($dett) {
                $msg .= ' [' . implode(', ', array_slice($dett, 0, 4)) . ']';
            }
            aggiungi($sev, 'Memoria', $msg);
        }
    }

    $mi = array();
    foreach (explode("\n", leggi_file('/proc/meminfo')) as $riga) {
        if (preg_match('/^(\w+):\s+(\d+)/', $riga, $m)) {
            $mi[$m[1]] = (float)$m[2] * 1024;
        }
    }
    if (!empty($mi['MemTotal']) && isset($mi['MemAvailable'])) {
        $pct = (int)round(100 - $mi['MemAvailable'] * 100 / $mi['MemTotal']);
        aggiungi(soglia($pct, $CFG['ram_warn_pct'], $CFG['ram_err_pct']), 'Memoria',
            'RAM usata ' . $pct . '% (disponibili ' . fmt_bytes($mi['MemAvailable']) . ' su ' . fmt_bytes($mi['MemTotal']) . ')');
    }
    if (!empty($mi['SwapTotal'])) {
        $pct = (int)round(($mi['SwapTotal'] - $mi['SwapFree']) * 100 / $mi['SwapTotal']);
        aggiungi(soglia($pct, $CFG['swap_warn_pct'], $CFG['swap_err_pct']), 'Memoria', 'Swap usato ' . $pct . '% di ' . fmt_bytes($mi['SwapTotal']));
    }
}

/** Temperature da /sys/class/hwmon (CPU, chipset, NVMe, drivetemp) */
function check_temperature()
{
    global $CFG;
    $dischi = array('nvme', 'drivetemp');
    $per_chip = array();
    foreach (glob('/sys/class/hwmon/hwmon*') ?: array() as $hw) {
        $chip = trim(leggi_file($hw . '/name'));
        if (in_array($chip, $dischi, true) && trova_comando('smartctl') !== '') {
            continue; // gia' coperte dal controllo SMART
        }
        $warn = in_array($chip, $dischi, true) ? $CFG['temp_disco_warn'] : $CFG['temp_cpu_warn'];
        $err = in_array($chip, $dischi, true) ? $CFG['temp_disco_err'] : $CFG['temp_cpu_err'];
        foreach (glob($hw . '/temp*_input') ?: array() as $f) {
            $raw = trim(leggi_file($f));
            if ($raw === '' || !is_numeric($raw)) {
                continue;
            }
            $t = (int)round($raw / 1000);
            if ($t <= 0 || $t > 150) {
                continue; // sensore non valido
            }
            $base = substr($f, 0, -6); // .../tempN_
            $crit = (int)trim(leggi_file($base . '_crit')) / 1000;
            $lab = trim(leggi_file($base . '_label')) ?: basename($base, '_');
            $sev = soglia($t, $warn, $err);
            if ($crit > 0 && $t >= $crit) {
                $sev = 2;
            }
            $k = $chip . '#' . basename($hw);
            if (!isset($per_chip[$k]) || $t > $per_chip[$k]['t']) {
                $per_chip[$k] = array('t' => $t, 'sev' => max($sev, isset($per_chip[$k]) ? $per_chip[$k]['sev'] : 0), 'lab' => $lab, 'chip' => $chip);
            } else {
                $per_chip[$k]['sev'] = max($per_chip[$k]['sev'], $sev);
            }
        }
    }
    if (!$per_chip) {
        aggiungi(0, 'Temperature', 'Nessun sensore disponibile (normale su macchine virtuali)');
        return;
    }
    foreach ($per_chip as $c) {
        aggiungi($c['sev'], 'Temperature', $c['chip'] . ' max ' . $c['t'] . '°C (' . $c['lab'] . ')');
    }
}

function check_carico()
{
    global $CFG;
    $la = explode(' ', trim(leggi_file('/proc/loadavg')));
    if (count($la) < 3) {
        return;
    }
    $core = (int)trim(esegui('nproc'));
    if ($core < 1) {
        $core = 1;
    }
    $per_core = (float)$la[2] / $core;
    $sev = $per_core >= $CFG['load_err_per_core'] ? 2 : ($per_core >= $CFG['load_warn_per_core'] ? 1 : 0);
    aggiungi($sev, 'CPU', 'Load ' . $la[0] . ' ' . $la[1] . ' ' . $la[2] . ' su ' . $core . ' core');
}

/** Errori recenti nel log del kernel */
function check_log_kernel()
{
    global $CFG;
    $ore = (int)$CFG['log_ore'];
    if (trova_comando('journalctl') !== '') {
        $log = esegui('journalctl -k -q --no-pager -o short-iso --since ' . escapeshellarg('-' . $ore . 'h'));
    } else {
        $log = esegui('dmesg -T'); // fallback senza filtro temporale
    }
    $righe = array();
    foreach (explode("\n", $log) as $r) {
        foreach ($CFG['log_esclusioni'] as $ex) {
            if (preg_match($ex, $r)) {
                continue 2;
            }
        }
        $righe[] = $r;
    }
    $trovati = 0;
    foreach ($CFG['log_pattern'] as $re => $def) {
        $n = 0;
        $ultima = '';
        foreach ($righe as $r) {
            if (preg_match($re, $r)) {
                $n++;
                $ultima = $r;
            }
        }
        if ($n > 0) {
            $trovati++;
            $ultima = preg_replace('/^\S+\s+\S+\s+kernel:\s*/', '', $ultima);
            if (strlen($ultima) > 140) {
                $ultima = substr($ultima, 0, 140) . '...';
            }
            aggiungi($def[0], 'Log kernel', $def[1] . ': ' . $n . ' righe nelle ultime ' . $ore . 'h. Ultima: ' . $ultima);
        }
    }
    if ($trovati === 0) {
        aggiungi(0, 'Log kernel', 'Nessun errore rilevante nelle ultime ' . $ore . 'h');
    }
}

function check_servizi()
{
    global $CFG;
    if ($CFG['controlla_unita_fallite']) {
        $out = trim(esegui('systemctl --failed --no-legend --plain --no-pager', $rc));
        if ($rc !== 0) {
            aggiungi(1, 'Servizi', 'systemctl non disponibile: controllo unità fallite saltato');
            $out = '';
        }
        $fallite = array();
        $ignorate = array();
        foreach (explode("\n", $out) as $r) {
            $r = trim(ltrim(trim($r), "●* "));
            if ($r !== '') {
                $c = preg_split('/\s+/', $r);
                if (in_array($c[0], $CFG['unita_fallite_ignorate'], true)) {
                    $ignorate[] = $c[0];
                } else {
                    $fallite[] = $c[0];
                }
            }
        }
        if ($ignorate) {
            aggiungi(0, 'Servizi', 'Unità fallite ignorate: ' . implode(', ', $ignorate));
        }
        if ($fallite) {
            aggiungi(2, 'Servizi', 'Unità systemd fallite: ' . implode(', ', $fallite));
        } elseif ($rc === 0) {
            aggiungi(0, 'Servizi', 'Nessuna unità systemd fallita');
        }
    }
    $non_attivi = array();
    foreach ($CFG['servizi_obbligatori'] as $s) {
        $st = trim(esegui('systemctl is-active ' . escapeshellarg($s)));
        if ($st !== 'active') {
            $non_attivi[] = $s . ' (' . ($st !== '' ? $st : '?') . ')';
        }
    }
    if ($non_attivi) {
        aggiungi(2, 'Servizi', 'Servizi non attivi: ' . implode(', ', $non_attivi));
    } elseif ($CFG['servizi_obbligatori']) {
        aggiungi(0, 'Servizi', 'Attivi: ' . implode(', ', $CFG['servizi_obbligatori']));
    }
}

function check_sistema()
{
    global $CFG;
    if ($CFG['controlla_ntp']) {
        $s = trim(esegui('timedatectl show -p NTPSynchronized --value'));
        if ($s === 'no') {
            aggiungi(1, 'Sistema', 'Orologio NON sincronizzato (NTP)');
        } elseif ($s === 'yes') {
            aggiungi(0, 'Sistema', 'Orologio sincronizzato (NTP)');
        }
    }
    if ($CFG['controlla_reboot'] && file_exists('/var/run/reboot-required')) {
        $pk = array_filter(explode("\n", trim(leggi_file('/var/run/reboot-required.pkgs'))));
        aggiungi($CFG['reboot_sev'], 'Sistema', 'Riavvio richiesto' . ($pk ? ' (' . implode(', ', array_slice(array_unique($pk), 0, 5)) . ')' : ''));
    }
    if ($CFG['controlla_aggiornamenti'] && is_executable('/usr/lib/update-notifier/apt-check')) {
        // apt-check scrive "aggiornamenti;sicurezza" su stderr
        $out = trim(esegui('/usr/lib/update-notifier/apt-check', $rc, true));
        if (preg_match('/^(\d+);(\d+)$/m', $out, $m)) {
            $sev = (int)$m[2] > 0 ? $CFG['aggiornamenti_sev'] : 0;
            aggiungi($sev, 'Sistema', 'Aggiornamenti pendenti: ' . $m[1] . ' (di sicurezza: ' . $m[2] . ')');
        }
    }
}

// =============================================================================
// GENERAZIONE REPORT HTML
// =============================================================================

function genera_html($risultati, $livello, $nome)
{
    $min_sev = $livello == 1 ? 0 : ($livello == 2 ? 1 : 2);
    $n = array(0, 0, 0);
    foreach ($risultati as $r) {
        $n[$r[0]]++;
    }
    $stato = $n[2] > 0 ? 2 : ($n[1] > 0 ? 1 : 0);
    $etichette = array('OK', 'WARN', 'ERR');
    $colori = array('#2e7d32', '#e68a00', '#c62828');
    $testo_stato = array('OK', 'WARNING', 'ERRORE');

    $h = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:13px">';
    $h .= '<div><b>' . htmlspecialchars($nome) . '</b> &middot; ' . date('d/m/Y H:i')
        . ' &middot; <b style="color:' . $colori[$stato] . '">' . $testo_stato[$stato] . '</b>'
        . ' (' . $n[2] . ' errori, ' . $n[1] . ' warning)</div>';

    $righe = '';
    // errori prima, poi warning, poi OK, mantenendo l'ordine dei controlli
    for ($s = 2; $s >= $min_sev; $s--) {
        foreach ($risultati as $r) {
            if ($r[0] !== $s) {
                continue;
            }
            $righe .= '<tr>'
                . '<td style="padding:1px 6px;color:#fff;background:' . $colori[$s] . ';font-weight:bold;font-size:11px">' . $etichette[$s] . '</td>'
                . '<td style="padding:1px 6px;white-space:nowrap"><b>' . htmlspecialchars($r[1]) . '</b></td>'
                . '<td style="padding:1px 6px">' . htmlspecialchars($r[2]) . '</td>'
                . '</tr>';
        }
    }
    if ($righe !== '') {
        $h .= '<table style="border-collapse:collapse;margin-top:4px;font-size:12px">' . $righe . '</table>';
    } else {
        $h .= '<div style="color:' . $colori[0] . '">Nessun problema rilevato.</div>';
    }
    $h .= '</div>';
    return array($h, $stato);
}

// =============================================================================
// ESECUZIONE
// =============================================================================

$livello = (int)$CFG['livello_report'];
if (PHP_SAPI === 'cli' && isset($argv)) {
    foreach ($argv as $a) {
        if (preg_match('/^--livello=([123])$/', $a, $m)) {
            $livello = (int)$m[1];
        }
    }
}
if ($livello < 1 || $livello > 3) {
    $livello = 2;
}

$controlli = array(
    'check_prerequisiti' => true,
    'check_mdadm'        => $CFG['controlla_mdadm'],
    'check_raid_hw'      => $CFG['controlla_raid_hw'],
    'check_zfs'          => $CFG['controlla_zfs'],
    'check_smart'        => $CFG['controlla_smart'],
    'check_fstab'        => true,
    'check_spazio'       => true,
    'check_memoria'      => true,
    'check_temperature'  => $CFG['controlla_temperature'],
    'check_carico'       => true,
    'check_log_kernel'   => $CFG['controlla_log_kernel'],
    'check_servizi'      => true,
    'check_sistema'      => true,
);
foreach ($controlli as $fn => $attivo) {
    if (!$attivo) {
        continue;
    }
    try {
        $fn();
    } catch (Throwable $e) {
        aggiungi(1, 'Interno', $fn . ': ' . $e->getMessage());
    }
}

$nome_server = $CFG['nome_server'] !== '' ? $CFG['nome_server'] : gethostname();
list($SALUTE_HTML, $SALUTE_STATO) = genera_html($RISULTATI, $livello, $nome_server);

// =============================================================================
// IL TUO CODICE
// $SALUTE_HTML  = report HTML (stringa)
// $SALUTE_STATO = 0 OK, 1 WARNING, 2 ERRORE
// $RISULTATI    = elenco grezzo array(severita', categoria, messaggio)
// =============================================================================

// Esempio: invio solo se c'e' qualcosa da segnalare
// if ($SALUTE_STATO > 0) { mail('admin@example.com', "[$nome_server] salute server", $SALUTE_HTML, "Content-Type: text/html; charset=UTF-8"); }

// Comportamento predefinito da riga di comando: stampa il report.
// Codice di uscita: 0 OK, 1 WARNING, 2 ERRORE
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    echo $SALUTE_HTML, "\n";
    exit($SALUTE_STATO);
}

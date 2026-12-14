<?php
/**
 * Resize / kompres foto JPEG di folder upload secara massal.
 *
 * HANYA untuk CLI (tidak bisa dibuka dari browser). Aman dihentikan kapan saja
 * dan dijalankan ulang: file yang sudah kecil otomatis dilewati.
 *
 * Cara pakai (dari root project):
 *   php application/cli/resize_foto.php --dry-run --limit=20      # simulasi dulu
 *   nohup nice -n 10 php application/cli/resize_foto.php > /dev/null 2>&1 &
 *   tail -f application/logs/resize_foto.log                     # pantau progres
 *
 * Opsi:
 *   --dir=PATH        folder foto (default: user/assets/uploads/images/users)
 *   --max-kb=N        target ukuran maksimal per file, KB (default 500)
 *   --max-dim=N       sisi terpanjang maksimal, px (default 1600)
 *   --min-dim=N       batas bawah sisi terpanjang saat terpaksa diperkecil lagi (default 800)
 *   --min-quality=N   kualitas JPEG terendah yang boleh dipakai (default 60)
 *   --min-free-mb=N   berhenti dengan aman bila sisa disk di bawah ini (default 50)
 *   --sleep-ms=N      jeda antar file agar server tidak berat (default 20)
 *   --limit=N         proses maksimal N file lalu berhenti (untuk uji coba)
 *   --recursive       ikut subfolder
 *   --dry-run         hanya hitung, tidak mengubah file
 *   --retry-failed    abaikan daftar file gagal dari run sebelumnya
 *   --log-dir=PATH    folder log/lock (default: application/logs)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = realpath(__DIR__ . '/../..');

$opt = getopt('', [
    'dir:', 'max-kb:', 'max-dim:', 'min-dim:', 'min-quality:', 'min-free-mb:',
    'sleep-ms:', 'limit:', 'log-dir:', 'recursive', 'dry-run', 'retry-failed', 'help',
]);

if (isset($opt['help'])) {
    echo preg_replace('/^ \* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__), 2)[1], 2)[0]);
    exit(0);
}

$cfg = [
    'dir'         => $opt['dir'] ?? $root . '/user/assets/uploads/images/users',
    'max_bytes'   => (int)($opt['max-kb'] ?? 500) * 1024,
    'max_dim'     => (int)($opt['max-dim'] ?? 1600),
    'min_dim'     => (int)($opt['min-dim'] ?? 800),
    'min_quality' => (int)($opt['min-quality'] ?? 60),
    'min_free'    => (int)($opt['min-free-mb'] ?? 50) * 1024 * 1024,
    'sleep_us'    => (int)($opt['sleep-ms'] ?? 20) * 1000,
    'limit'       => isset($opt['limit']) ? (int)$opt['limit'] : 0,
    'recursive'   => isset($opt['recursive']),
    'dry_run'     => isset($opt['dry-run']),
];

$logDir     = rtrim($opt['log-dir'] ?? $root . '/application/logs', '/');
$logFile    = $logDir . '/resize_foto.log';
$failedFile = $logDir . '/resize_foto_failed.txt';
$lockFile   = $logDir . '/resize_foto.lock';
const TMP_SUFFIX = '.resize-tmp';

ini_set('memory_limit', '1024M');
set_time_limit(0);
ignore_user_abort(true);

function logmsg($msg)
{
    global $logFile;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $line;
    file_put_contents($logFile, $line, FILE_APPEND);
}

function human($bytes)
{
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while (abs($bytes) >= 1024 && $i < 4) { $bytes /= 1024; $i++; }
    return round($bytes, 2) . ' ' . $u[$i];
}

// ---------------------------------------------------------------- persiapan
if (!is_dir($cfg['dir'])) {
    fwrite(STDERR, "Folder tidak ditemukan: {$cfg['dir']}\n");
    exit(1);
}
$cfg['dir'] = realpath($cfg['dir']);
if (!is_dir($logDir) || !is_writable($logDir)) {
    fwrite(STDERR, "Folder log tidak bisa ditulis: $logDir\n");
    exit(1);
}
if (!function_exists('imagecreatefromjpeg')) {
    fwrite(STDERR, "Ekstensi GD (dengan dukungan JPEG) tidak tersedia.\n");
    exit(1);
}

// Cegah dua proses berjalan bersamaan.
$lock = fopen($lockFile, 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Proses lain masih berjalan (lihat $lockFile).\n");
    exit(1);
}
ftruncate($lock, 0);
fwrite($lock, (string)getmypid());

// Berhenti dengan rapi saat Ctrl+C / kill: selesaikan file yang sedang diproses dulu.
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $h = function () use (&$stop) { $stop = true; };
    pcntl_signal(SIGINT, $h);
    pcntl_signal(SIGTERM, $h);
    pcntl_signal(SIGHUP, SIG_IGN); // tetap jalan walau SSH terputus
}

$hasExif = function_exists('exif_read_data');

// File yang pernah gagal dilewati, supaya tidak dicoba terus di setiap run.
$failed = [];
if (!isset($opt['retry-failed']) && is_file($failedFile)) {
    foreach (file($failedFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        $failed[explode("\t", $l, 2)[0]] = true;
    }
}

function mark_failed($path, $reason)
{
    global $failedFile, $failed, $cfg;
    $failed[$path] = true;
    if (!$cfg['dry_run']) {
        file_put_contents($failedFile, $path . "\t" . $reason . PHP_EOL, FILE_APPEND);
    }
}

// ---------------------------------------------------------------- inti resize
/**
 * Hasilkan data JPEG <= max_bytes. Mengembalikan [string $data, int $w, int $h, int $q]
 * atau string berisi alasan gagal.
 */
function build_jpeg($path, array $info, $cfg, $hasExif)
{
    [$w, $h] = $info;

    // Perkiraan kebutuhan memori GD: ~5 byte/pixel untuk sumber + hasil.
    $need = $w * $h * 5 + 64 * 1024 * 1024;
    if ($need > 900 * 1024 * 1024) {
        return "resolusi terlalu besar ({$w}x{$h})";
    }

    $src = @imagecreatefromjpeg($path);
    if (!$src) {
        return 'JPEG rusak / tidak bisa dibaca';
    }

    // Terapkan orientasi EXIF agar foto dari HP tidak miring
    // (FPDF dan GD mengabaikan tag orientasi).
    if ($hasExif) {
        $exif = @exif_read_data($path);
        $o = $exif['Orientation'] ?? 1;
        if (in_array($o, [2, 4, 5, 7], true)) {
            imageflip($src, IMG_FLIP_HORIZONTAL);
        }
        // imagerotate() berputar berlawanan arah jarum jam.
        $deg = [3 => 180, 4 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$o] ?? 0;
        if ($deg) {
            $rot = imagerotate($src, $deg, 0);
            imagedestroy($src);
            $src = $rot;
        }
    }
    $w = imagesx($src);
    $h = imagesy($src);

    $long   = max($w, $h);
    $target = min($long, $cfg['max_dim']);

    while (true) {
        $scale = $target / $long;
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));

        if ($scale < 1) {
            $dst = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        } else {
            $dst = $src;
        }
        imageinterlace($dst, true); // progressive JPEG, biasanya sedikit lebih kecil

        for ($q = 85; $q >= $cfg['min_quality']; $q -= 5) {
            ob_start();
            imagejpeg($dst, null, $q);
            $data = ob_get_clean();
            if (strlen($data) <= $cfg['max_bytes']) {
                if ($dst !== $src) imagedestroy($dst);
                imagedestroy($src);
                return [$data, $nw, $nh, $q];
            }
        }
        if ($dst !== $src) imagedestroy($dst);

        if ($target <= $cfg['min_dim']) {
            // Tidak bisa mencapai target: tetap simpan hasil terkecil yang masuk akal
            // bila memang lebih kecil dari aslinya.
            $dst = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start();
            imagejpeg($dst, null, $cfg['min_quality']);
            $data = ob_get_clean();
            imagedestroy($dst);
            imagedestroy($src);
            return [$data, $nw, $nh, $cfg['min_quality']];
        }
        $target = max($cfg['min_dim'], (int)($target * 0.85));
    }
}

/** Tulis ke file sementara lalu rename (atomik): file asli tidak pernah setengah tertulis. */
function replace_file($path, $data)
{
    $tmp = $path . TMP_SUFFIX;
    $perm  = fileperms($path) & 0777;
    $mtime = filemtime($path);
    $owner = fileowner($path);
    $group = filegroup($path);

    // Sisa dari run yang terputus (aman dihapus: lock menjamin hanya satu proses).
    if (file_exists($tmp)) {
        @unlink($tmp);
    }
    $fh = @fopen($tmp, 'xb');
    if (!$fh) {
        return 'gagal membuat file sementara';
    }
    $written = fwrite($fh, $data);
    $ok = $written === strlen($data) && fflush($fh);
    if ($ok && function_exists('fsync')) {
        $ok = fsync($fh);
    }
    fclose($fh);

    if (!$ok) {
        @unlink($tmp);
        return 'gagal menulis (disk penuh?)';
    }
    $chk = @getimagesize($tmp);
    if (!$chk || $chk[2] !== IMAGETYPE_JPEG) {
        @unlink($tmp);
        return 'verifikasi hasil gagal';
    }

    @chmod($tmp, $perm);
    @chown($tmp, $owner);
    @chgrp($tmp, $group);
    @touch($tmp, $mtime);

    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return 'gagal mengganti file asli';
    }
    return true;
}

// ---------------------------------------------------------------- loop utama
$it = $cfg['recursive']
    ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cfg['dir'], FilesystemIterator::SKIP_DOTS))
    : new FilesystemIterator($cfg['dir']);

$stat = ['scan' => 0, 'skip_small' => 0, 'skip_other' => 0, 'skip_failed' => 0,
         'done' => 0, 'fail' => 0, 'before' => 0, 'after' => 0,
         'png_count' => 0, 'png_big_bytes' => 0];
$t0 = microtime(true);

logmsg(sprintf('MULAI%s dir=%s target<=%s max-dim=%dpx, sisa disk %s',
    $cfg['dry_run'] ? ' (DRY RUN)' : '', $cfg['dir'], human($cfg['max_bytes']),
    $cfg['max_dim'], human(disk_free_space($cfg['dir']))));

foreach ($it as $file) {
    if ($stop) {
        logmsg('Dihentikan oleh sinyal. Jalankan ulang untuk melanjutkan.');
        break;
    }
    if (!$file->isFile()) {
        continue;
    }
    $path = $file->getPathname();
    $stat['scan']++;

    // Sisa file sementara dari run yang terputus.
    if (substr($path, -strlen(TMP_SUFFIX)) === TMP_SUFFIX) {
        if (!$cfg['dry_run']) @unlink($path);
        continue;
    }

    $size = $file->getSize();
    if ($size <= $cfg['max_bytes']) {
        $stat['skip_small']++;
        continue;
    }
    if (isset($failed[$path])) {
        $stat['skip_failed']++;
        continue;
    }

    $info = @getimagesize($path);
    if (!$info || $info[2] !== IMAGETYPE_JPEG) {
        if ($info && $info[2] === IMAGETYPE_PNG) {
            $stat['png_count']++;
            $stat['png_big_bytes'] += $size;
        }
        $stat['skip_other']++;
        continue;
    }

    if ($cfg['dry_run']) {
        $stat['done']++;
        $stat['before'] += $size;
    } else {
        if (disk_free_space(dirname($path)) < $cfg['min_free'] + $cfg['max_bytes']) {
            logmsg('BERHENTI: sisa disk di bawah batas aman (' . human(disk_free_space(dirname($path))) . ').');
            break;
        }

        $res = build_jpeg($path, $info, $cfg, $hasExif);
        if (is_string($res)) {
            $stat['fail']++;
            mark_failed($path, $res);
            logmsg("GAGAL $path: $res");
        } else {
            [$data, $nw, $nh, $q] = $res;
            $newSize = strlen($data);
            if ($newSize >= $size) {
                $stat['fail']++;
                mark_failed($path, 'hasil tidak lebih kecil');
            } else {
                $r = replace_file($path, $data);
                if ($r === true) {
                    $stat['done']++;
                    $stat['before'] += $size;
                    $stat['after']  += $newSize;
                    if ($newSize > $cfg['max_bytes']) {
                        logmsg(sprintf('CATATAN %s masih %s (batas min-dim/min-quality)', $path, human($newSize)));
                    }
                } else {
                    $stat['fail']++;
                    mark_failed($path, $r);
                    logmsg("GAGAL $path: $r");
                    if ($r === 'gagal menulis (disk penuh?)') {
                        logmsg('BERHENTI: penulisan gagal, kemungkinan disk penuh.');
                        break;
                    }
                }
            }
            unset($data);
        }
        if ($cfg['sleep_us']) usleep($cfg['sleep_us']);
    }

    if ($stat['done'] && $stat['done'] % 200 === 0) {
        logmsg(sprintf('progres: %d diproses, hemat %s, %d gagal, %d file dipindai, sisa disk %s',
            $stat['done'], human($stat['before'] - $stat['after']), $stat['fail'], $stat['scan'],
            human(disk_free_space($cfg['dir']))));
    }
    if ($cfg['limit'] && $stat['done'] >= $cfg['limit']) {
        logmsg("Batas --limit={$cfg['limit']} tercapai.");
        break;
    }
}

logmsg(sprintf(
    'SELESAI%s dalam %ds | dipindai %d | %s %d (%s%s) | gagal %d | sudah kecil %d | bukan JPEG %d | dilewati (gagal sebelumnya) %d | PNG besar %d file (%s, tidak disentuh) | sisa disk %s',
    $cfg['dry_run'] ? ' (DRY RUN)' : '', microtime(true) - $t0, $stat['scan'],
    $cfg['dry_run'] ? 'akan diproses' : 'diproses', $stat['done'], human($stat['before']),
    $cfg['dry_run'] ? '' : ' -> ' . human($stat['after']),
    $stat['fail'], $stat['skip_small'], $stat['skip_other'], $stat['skip_failed'],
    $stat['png_count'], human($stat['png_big_bytes']), human(disk_free_space($cfg['dir']))
));

flock($lock, LOCK_UN);
fclose($lock);

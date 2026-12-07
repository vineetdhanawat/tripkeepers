<?php
// TripKeepers — Photo Dedup Service
// Single-file PHP application (no database, no external APIs).
define('DEDUP_PASSWORD', '');
define('MAX_BATCH', 20);
define('PROCESS_BATCH', 25);
define('AUTO_DELETE_DAYS', 7);
define('DEDUP_STORAGE_LIMIT_MB', 2048);

$BASE = __DIR__;
foreach (['uploads', 'thumbs', 'trash', 'data', 'display', 'exports'] as $d) {
    if (!is_dir("$BASE/$d")) @mkdir("$BASE/$d", 0755, true);
}
session_start();

// ---- password gate (only when a password is set) ----
if (DEDUP_PASSWORD !== '') {
    if (isset($_GET['action']) && $_GET['action'] === 'logout') {
        unset($_SESSION['dedup_auth']);
        session_write_close();
        header('Location: ./');
        exit;
    }
    if (empty($_SESSION['dedup_auth'])) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['password'])) {
            if (hash_equals(DEDUP_PASSWORD, (string)$_POST['password'])) {
                session_regenerate_id(true);
                $_SESSION['dedup_auth'] = 1;
                session_write_close();
                header('Location: ./');
                exit;
            }
            $login_error = 'Wrong password.';
        }
        session_write_close();
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>TripKeepers — sign in</title>'
            . '<body style="font-family:system-ui,sans-serif;max-width:420px;margin:15vh auto;padding:0 20px">'
            . '<h1>TripKeepers</h1><p style="color:#666;margin-top:0">Photo dedup service — enter the password to continue.</p>'
            . (isset($login_error) ? '<p style="color:#b00">' . htmlspecialchars($login_error) . '</p>' : '')
            . '<form method="post"><input type="password" name="password" autofocus style="padding:10px;width:100%;box-sizing:border-box">'
            . '<p><button style="padding:10px 18px">Sign in</button></p></form></body>';
        exit;
    }
}
// CSRF token – generate once per session BEFORE closing session write lock.
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
// Release PHP session lock immediately so parallel uploads don't block each other.
session_write_close();

function state_path() { return __DIR__ . '/data/state.json'; }
function state_lock_path() { return __DIR__ . '/data/state.lock'; }
function load_state() {
    $lfp = @fopen(state_lock_path(), 'c+');
    if ($lfp) @flock($lfp, LOCK_SH);
    $p = state_path();
    $raw = is_file($p) ? (string)@file_get_contents($p) : '';
    if ($lfp) { @flock($lfp, LOCK_UN); fclose($lfp); }
    $s = json_decode($raw, true);
    if (!is_array($s) || !isset($s['files'])) return ['files' => [], 'trash' => []];
    if (!isset($s['trash']) || !is_array($s['trash'])) $s['trash'] = [];
    return $s;
}
function save_state($s) {
    $p = state_path();
    $tmp = $p . '.' . getmypid() . '.tmp';
    $json = json_encode($s, JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json) !== false) {
        if (!@rename($tmp, $p)) {
            @unlink($tmp);
        }
    } else {
        @unlink($tmp);
    }
}
function update_state(callable $fn) {
    // Atomic read-modify-write under an exclusive lock file so parallel
    // upload/process/delete requests never overwrite each other's updates.
    $lfp = fopen(state_lock_path(), 'c+');
    if ($lfp) flock($lfp, LOCK_EX);
    $p = state_path();
    $s = is_file($p) ? json_decode((string)@file_get_contents($p), true) : null;
    if (!is_array($s) || !isset($s['files'])) $s = ['files' => [], 'trash' => []];
    if (!isset($s['trash']) || !is_array($s['trash'])) $s['trash'] = [];
    $res = $fn($s);
    save_state($s);
    if ($lfp) { flock($lfp, LOCK_UN); fclose($lfp); }
    return $res;
}
function verify_csrf() {
    $expected = (string)($_SESSION['csrf'] ?? '');
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? ''));
    if ($token === '') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($body) && isset($body['csrf'])) $token = (string)$body['csrf'];
    }
    if ($expected === '' || !hash_equals($expected, $token)) {
        http_response_code(403);
        json_out(['error' => 'Invalid CSRF token']);
    }
}
function is_heic_id($id) {
    $e = strtolower(pathinfo((string)$id, PATHINFO_EXTENSION));
    return in_array($e, ['heic', 'heif', 'hif'], true);
}
function display_copy_path($id) {
    // Fast 1600px JPEG preview path in display/ (used for HEIC and large >500KB/1600px images).
    return __DIR__ . '/display/' . pathinfo((string)$id, PATHINFO_FILENAME) . '.jpg';
}
function display_path($id) {
    // Hash/thumbnail source: JPEG copy for HEIC originals, original file for everything else.
    return is_heic_id($id)
        ? display_copy_path($id)
        : __DIR__ . '/uploads/' . $id;
}
function make_gd_preview($img, $dst) {
    // Save a crisp 1600px max-side JPEG (quality 82) for instant lightbox browsing
    // and return the 1600px GD resource so the 400px thumb can downsample from it (~10x faster).
    $w = imagesx($img); $h = imagesy($img);
    $max = 1600;
    if ($w > $max || $h > $max) {
        if ($w >= $h) { $pw = $max; $ph = (int)round($h * $max / max(1, $w)); }
        else { $ph = $max; $pw = (int)round($w * $max / max(1, $h)); }
    } else {
        $pw = $w; $ph = $h;
    }
    $p = imagecreatetruecolor($pw, $ph);
    imagecopyresampled($p, $img, 0, 0, 0, 0, $pw, $ph, $w, $h);
    @imagejpeg($p, $dst, 82);
    return $p;
}
function make_heic_outputs($orig, $disp_dst, $thumb_dst, &$meta = null) {
    // Single Imagick decode for HEIC: reads original dimensions + EXIF taken time,
    // writes 1600px display/ preview, then shrinks in-memory to 400px thumbs/ JPEG.
    if (!class_exists('Imagick')) return false;
    try {
        if (defined('Imagick::RESOURCETYPE_THREAD')) {
            @Imagick::setResourceLimit(Imagick::RESOURCETYPE_THREAD, 1);
        }
        $im = new Imagick($orig);
        $im->autoOrient();
        $w = $im->getImageWidth();
        $h = $im->getImageHeight();
        if ($meta !== null) {
            $meta['w'] = $w;
            $meta['h'] = $h;
            $t_found = 0;
            foreach (['exif:DateTimeOriginal', 'exif:DateTimeDigitized', 'exif:DateTime'] as $k) {
                $v = $im->getImageProperty($k);
                if (!$v) continue;
                $s = (string)$v;
                $t = strtotime(substr($s, 0, 4) . '-' . substr($s, 5, 2) . '-' . substr($s, 8, 2) . substr($s, 10));
                if ($t && $t > 0) { $t_found = $t; break; }
            }
            $meta['taken'] = $t_found;
        }
        $im->setImageFormat('jpeg');
        $im->setImageCompressionQuality(82);
        if ($disp_dst && !is_file($disp_dst)) {
            if ($w > 1600 || $h > 1600) $im->thumbnailImage(1600, 1600, true);
            $im->writeImage($disp_dst);
        }
        if ($thumb_dst && !is_file($thumb_dst)) {
            $im->thumbnailImage(400, 400, true);
            $im->writeImage($thumb_dst);
        }
        $im->clear();
        return (!$disp_dst || is_file($disp_dst)) && (!$thumb_dst || is_file($thumb_dst));
    } catch (Exception $e) { return false; }
}
function purge_expired() {
    $days = (int)AUTO_DELETE_DAYS;
    if ($days <= 0) return;
    $cutoff = time() - $days * 86400;
    $state = load_state();
    $expired = [];
    foreach ($state['files'] as $id => $f) {
        $p = __DIR__ . '/uploads/' . $id;
        $mtime = is_file($p) ? filemtime($p) : 0;
        if ($mtime && $mtime < $cutoff) $expired[] = $id;
    }
    if ($expired) {
        update_state(function (&$s) use ($expired, $cutoff) {
            foreach ($expired as $id) {
                $p = __DIR__ . '/uploads/' . $id;
                $mtime = is_file($p) ? filemtime($p) : 0;
                if ($mtime && $mtime < $cutoff) {
                    @unlink($p);
                    @unlink(__DIR__ . '/thumbs/' . $id . '.jpg');
                    @unlink(display_copy_path($id));
                    unset($s['files'][$id]);
                }
            }
        });
        $state = load_state();
    }
    // Orphan uploads not in state (e.g. interrupted upload), same rule.
    foreach (glob(__DIR__ . '/uploads/*') ?: [] as $p) {
        if (is_file($p) && !isset($state['files'][basename($p)]) && filemtime($p) < $cutoff) {
            @unlink($p);
            @unlink(__DIR__ . '/thumbs/' . basename($p) . '.jpg');
            @unlink(display_copy_path(basename($p)));
        }
    }
    // Orphan display copies whose original is gone (only clean up if older than 60s to avoid racing active uploads).
    foreach (glob(__DIR__ . '/display/*') ?: [] as $d) {
        if (filemtime($d) < time() - 60) {
            $base = pathinfo($d, PATHINFO_FILENAME);
            if (!glob(__DIR__ . '/uploads/' . $base . '.*')) @unlink($d);
        }
    }
    // Trash: permanently delete files whose trash time is older than the window.
    $purged_trash = [];
    foreach (glob(__DIR__ . '/trash/*') ?: [] as $t) {
        if (is_file($t) && filemtime($t) < $cutoff) {
            $tid = basename($t);
            @unlink($t);
            @unlink(__DIR__ . '/thumbs/' . $tid . '.jpg');
            $purged_trash[] = $tid;
        }
    }
    if ($purged_trash) {
        update_state(function (&$s) use ($purged_trash) {
            foreach ($purged_trash as $id) unset($s['trash'][$id]);
        });
    }
    // Exports: remove temporary download zip archives older than 1 hour.
    $exp_cutoff = time() - 3600;
    foreach (glob(__DIR__ . '/exports/*.zip') ?: [] as $z) {
        if (is_file($z) && filemtime($z) < $exp_cutoff) @unlink($z);
    }
}
function json_out($d) {
    header('Content-Type: application/json');
    echo json_encode($d);
    exit;
}
function hamming_hex($a, $b) {
    // Both are 16-char hex (64 bits). Count differing bits.
    $n = 0;
    for ($i = 0; $i < 16; $i++) {
        $x = hexdec($a[$i]) ^ hexdec($b[$i]);
        while ($x) { $n += $x & 1; $x >>= 1; }
    }
    return $n;
}
function load_image_fixed($path) {
    // Returns GD image with EXIF orientation applied, or false.
    $info = @getimagesize($path);
    if (!$info) return false;
    $data = file_get_contents($path);
    $img = @imagecreatefromstring($data);
    if (!$img) return false;
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $o = (int)($exif['Orientation'] ?? 1);
        if ($o === 3) $img = imagerotate($img, 180, 0);
        elseif ($o === 6) $img = imagerotate($img, -90, 0);
        elseif ($o === 8) $img = imagerotate($img, 90, 0);
        elseif ($o === 2) imageflip($img, IMG_FLIP_HORIZONTAL);
        elseif ($o === 4) imageflip($img, IMG_FLIP_VERTICAL);
        elseif ($o === 5) { imageflip($img, IMG_FLIP_VERTICAL); $img = imagerotate($img, -90, 0); }
        elseif ($o === 7) { imageflip($img, IMG_FLIP_HORIZONTAL); $img = imagerotate($img, -90, 0); }
    }
    return $img;
}
function dhash_hex_from_small($small) {
    // $small is a 9x8 greyscale GD image. Returns 16-char hex (64 bits).
    $bits = '';
    for ($y = 0; $y < 8; $y++) {
        for ($x = 0; $x < 8; $x++) {
            $l = (imagecolorat($small, $x, $y) >> 16) & 0xff;
            $r = (imagecolorat($small, $x + 1, $y) >> 16) & 0xff;
            $bits .= ($l > $r) ? '1' : '0';
        }
    }
    $hex = '';
    for ($i = 0; $i < 64; $i += 4) $hex .= dechex(bindec(substr($bits, $i, 4)));
    return $hex;
}
function dhash_from_gd($img) {
    $small = imagecreatetruecolor(9, 8);
    imagecopyresampled($small, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
    imagefilter($small, IMG_FILTER_GRAYSCALE);
    $hex = dhash_hex_from_small($small);
    imagedestroy($small);
    return $hex;
}
function dhash_hex($path) {
    $img = load_image_fixed($path);
    if (!$img) return null;
    $hex = dhash_from_gd($img);
    imagedestroy($img);
    return $hex;
}
function phash_from_gd($img) {
    $small = imagecreatetruecolor(32, 32);
    imagecopyresampled($small, $img, 0, 0, 0, 0, 32, 32, imagesx($img), imagesy($img));
    imagefilter($small, IMG_FILTER_GRAYSCALE);
    $px = [];
    for ($y = 0; $y < 32; $y++) for ($x = 0; $x < 32; $x++) $px[$y][$x] = (imagecolorat($small, $x, $y) >> 16) & 0xff;
    imagedestroy($small);
    static $cos = null;
    if ($cos === null) {
        $cos = [];
        for ($u = 0; $u < 32; $u++) for ($x = 0; $x < 32; $x++) $cos[$u][$x] = cos(M_PI * $u * (2 * $x + 1) / 64);
    }
    $tmp = []; $dct = [];
    for ($y = 0; $y < 32; $y++) for ($u = 0; $u < 8; $u++) {
        $s = 0; for ($x = 0; $x < 32; $x++) $s += $px[$y][$x] * $cos[$u][$x];
        $tmp[$y][$u] = $s;
    }
    for ($v = 0; $v < 8; $v++) for ($u = 0; $u < 8; $u++) {
        $s = 0; for ($y = 0; $y < 32; $y++) $s += $tmp[$y][$u] * $cos[$v][$y];
        $dct[$v][$u] = $s;
    }
    $vals = [];
    for ($y = 0; $y < 8; $y++) {
        for ($x = 0; $x < 8; $x++) {
            if ($y === 0 && $x === 0) continue; // Exclude DC component from median
            $vals[] = $dct[$y][$x];
        }
    }
    sort($vals);
    $med = $vals[31]; // Median of 63 AC coefficients
    $bits = '';
    for ($y = 0; $y < 8; $y++) {
        for ($x = 0; $x < 8; $x++) {
            if ($y === 0 && $x === 0) { $bits .= '0'; continue; }
            $bits .= ($dct[$y][$x] > $med) ? '1' : '0';
        }
    }
    $hex = '';
    for ($i = 0; $i < 64; $i += 4) $hex .= dechex(bindec(substr($bits, $i, 4)));
    return $hex;
}
function phash_hex($path) {
    $img = load_image_fixed($path);
    if (!$img) return null;
    $hex = phash_from_gd($img);
    imagedestroy($img);
    return $hex;
}
function colour_from_gd($img) {
    // 64-bin RGB histogram (4 bins per channel) over a 64x64 sample.
    // Layout-blind: reframing barely moves it; same palette, different
    // content will also match, so it is a recall booster, not a verdict.
    $small = imagecreatetruecolor(64, 64);
    imagecopyresampled($small, $img, 0, 0, 0, 0, 64, 64, imagesx($img), imagesy($img));
    $bins = array_fill(0, 64, 0);
    for ($y = 0; $y < 64; $y++) for ($x = 0; $x < 64; $x++) {
        $c = imagecolorat($small, $x, $y);
        $r = ($c >> 16) & 0xff; $g = ($c >> 8) & 0xff; $b = $c & 0xff;
        $bins[(($r >> 6) << 4) | (($g >> 6) << 2) | ($b >> 6)]++;
    }
    imagedestroy($small);
    return $bins;
}
function colour_hist($path) {
    $img = load_image_fixed($path);
    if (!$img) return null;
    $bins = colour_from_gd($img);
    imagedestroy($img);
    return $bins;
}
function sharpness_from_gd($img) {
    // Laplacian energy (mean squared second derivative) on a 128x128 greyscale
    // sample. Higher = sharper edges / more in-focus detail.
    $small = imagecreatetruecolor(128, 128);
    imagecopyresampled($small, $img, 0, 0, 0, 0, 128, 128, imagesx($img), imagesy($img));
    imagefilter($small, IMG_FILTER_GRAYSCALE);
    $g = [];
    for ($y = 0; $y < 128; $y++) {
        $row = [];
        for ($x = 0; $x < 128; $x++) $row[$x] = (imagecolorat($small, $x, $y) >> 16) & 0xff;
        $g[$y] = $row;
    }
    imagedestroy($small);
    $sum = 0.0; $sum2 = 0.0; $n = 126 * 126;
    for ($y = 1; $y < 127; $y++) {
        for ($x = 1; $x < 127; $x++) {
            $lap = 4 * $g[$y][$x] - $g[$y - 1][$x] - $g[$y + 1][$x] - $g[$y][$x - 1] - $g[$y][$x + 1];
            $sum += $lap;
            $sum2 += $lap * $lap;
        }
    }
    $mean = $sum / $n;
    $var = ($sum2 / $n) - ($mean * $mean);
    return round(max(0.1, $var), 1);
}
function exif_taken($path) {
    // Unix timestamp from EXIF capture time, or 0 when absent.
    if (!function_exists('exif_read_data')) return 0;
    $exif = @exif_read_data($path);
    if (!$exif) return 0;
    foreach (['DateTimeOriginal', 'DateTimeDigitized', 'DateTime'] as $k) {
        if (empty($exif[$k])) continue;
        $s = (string)$exif[$k];
        $t = strtotime(substr($s, 0, 4) . '-' . substr($s, 5, 2) . '-' . substr($s, 8, 2) . substr($s, 10));
        if ($t && $t > 0) return $t;
    }
    return 0;
}
function hist_intersection($a, $b) {
    $s = 0; $ta = 0;
    for ($i = 0; $i < 64; $i++) { $s += min($a[$i], $b[$i]); $ta += $a[$i]; }
    return $ta ? $s / $ta : 0;
}
function make_thumb_from_gd($img, $dst) {
    $w = imagesx($img); $h = imagesy($img);
    $tw = 400; $th = (int)round($h * $tw / max(1, $w));
    if ($w <= $tw) { $tw = $w; $th = $h; }
    $t = imagecreatetruecolor($tw, $th);
    imagecopyresampled($t, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
    imagejpeg($t, $dst, 82);
    return $t;
}
function make_thumb($src, $dst) {
    $img = load_image_fixed($src);
    if (!$img) return false;
    $t = make_thumb_from_gd($img, $dst);
    imagedestroy($t);
    imagedestroy($img);
    return true;
}
function visual_match($a, $b, $algo, $thr) {
    if ($algo === 'colour') {
        if (empty($a['colour']) || empty($b['colour'])) return false;
        return hist_intersection($a['colour'], $b['colour']) >= $thr;
    }
    $key = $algo === 'phash' ? 'phash' : 'dhash';
    if (empty($a[$key]) || empty($b[$key])) return false;
    return hamming_hex($a[$key], $b[$key]) <= $thr;
}
function very_loose_bar($algo) {
    // The loosest bar for this algorithm, used by burst mode.
    return $algo === 'colour' ? 0.80 : 20;
}
function compute_groups($files, $algo, $threshold, $time_window) {
    // Union-find over hashed files. Exact MD5 matches group together too.
    // Burst mode: photos taken within $time_window seconds also group when
    // they pass the loosest visual bar for the chosen algorithm.
    $ids = array_keys($files);
    $parent = [];
    foreach ($ids as $id) $parent[$id] = $id;
    $find = function ($x) use (&$parent, &$find) {
        while ($parent[$x] !== $x) { $parent[$x] = $parent[$parent[$x]]; $x = $parent[$x]; }
        return $x;
    };
    $n = count($ids);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $a = $files[$ids[$i]]; $b = $files[$ids[$j]];
            $same = !empty($a['md5']) && $a['md5'] === $b['md5'];
            $match = visual_match($a, $b, $algo, $threshold);
            if (!$match && $time_window > 0 && !empty($a['taken']) && !empty($b['taken'])
                && abs($a['taken'] - $b['taken']) <= $time_window) {
                $match = visual_match($a, $b, $algo, very_loose_bar($algo));
            }
            if ($same || $match) {
                $ra = $find($ids[$i]); $rb = $find($ids[$j]);
                if ($ra !== $rb) $parent[$ra] = $rb;
            }
        }
    }
    $groups = [];
    foreach ($ids as $id) $groups[$find($id)][] = $id;
    // Keeper suggestion: largest resolution, then sharpest (Laplacian variance), tie-break larger file size.
    $out = [];
    foreach ($groups as $g) {
        if (count($g) < 2) continue;
        $best = $g[0];
        $sharpest = $g[0];
        foreach ($g as $id) {
            $a = $files[$id]; $b = $files[$best];
            $ra = ($a['w'] ?? 0) * ($a['h'] ?? 0);
            $rb = ($b['w'] ?? 0) * ($b['h'] ?? 0);
            $sa = (float)($a['sharpness'] ?? 0);
            $sb = (float)($b['sharpness'] ?? 0);
            if ($sa > (float)($files[$sharpest]['sharpness'] ?? 0)) $sharpest = $id;
            if ($ra > $rb) {
                $best = $id;
            } elseif ($ra === $rb) {
                if ($sa > 0 && $sb > 0 && abs($sa - $sb) / max($sa, $sb) > 0.03) {
                    if ($sa > $sb) $best = $id;
                } elseif (($a['size'] ?? 0) > ($b['size'] ?? 0)) {
                    $best = $id;
                }
            }
        }
        $out[] = ['keeper' => $best, 'sharpest' => $sharpest, 'members' => $g];
    }
    // Biggest groups first.
    usort($out, function ($a, $b) { return count($b['members']) <=> count($a['members']); });
    return $out;
}

function dir_bytes($dir) {
    $sum = 0; $count = 0;
    foreach (glob($dir . '/*') ?: [] as $p) {
        if (is_file($p)) { $sum += (int)@filesize($p); $count++; }
    }
    return [$sum, $count];
}
function detect_server_quota() {
    // 1. Try cPanel datastore quota file (~/.cpanel/datastore/_Cpanel::Quota.pm__<user>)
    $home = getenv('HOME') ?: (isset($_SERVER['HOME']) ? $_SERVER['HOME'] : dirname(dirname(__DIR__)));
    foreach (glob($home . '/.cpanel/datastore/_Cpanel::Quota.pm__*') ?: [] as $qf) {
        $j = @json_decode((string)@file_get_contents($qf), true);
        if (is_array($j) && !empty($j['data']) && is_array($j['data']) && count($j['data']) >= 2 && $j['data'][1] > 0) {
            return [
                'source' => 'cpanel',
                'used'   => (int)$j['data'][0],
                'limit'  => (int)$j['data'][1],
                'free'   => (int)max(0, $j['data'][1] - $j['data'][0]),
            ];
        }
    }
    // 2. Fallback to standard PHP disk_free_space / disk_total_space when enabled
    if (function_exists('disk_free_space') && function_exists('disk_total_space')) {
        $free = @disk_free_space(__DIR__);
        $total = @disk_total_space(__DIR__);
        if ($free !== false && $total !== false && $total > 0) {
            return [
                'source' => 'disk',
                'used'   => (int)max(0, $total - $free),
                'limit'  => (int)$total,
                'free'   => (int)$free,
            ];
        }
    }
    return null;
}
function get_storage_info() {
    [$up_bytes, $up_count] = dir_bytes(__DIR__ . '/uploads');
    [$tr_bytes, $tr_count] = dir_bytes(__DIR__ . '/trash');
    [$th_bytes]            = dir_bytes(__DIR__ . '/thumbs');
    [$di_bytes]            = dir_bytes(__DIR__ . '/display');
    [$ex_bytes]            = dir_bytes(__DIR__ . '/exports');
    $dedup_total = $up_bytes + $tr_bytes + $th_bytes + $di_bytes + $ex_bytes;
    $app_limit = (int)DEDUP_STORAGE_LIMIT_MB * 1048576;
    $srv = detect_server_quota();
    // Effective ceiling for /dedup/ is the configured app budget, capped by actual server free space if lower.
    $effective_limit = $app_limit;
    if ($srv && ($dedup_total + $srv['free']) < $effective_limit) {
        $effective_limit = $dedup_total + $srv['free'];
    }
    return [
        'uploads_bytes' => $up_bytes,
        'uploads_count' => $up_count,
        'trash_bytes'   => $tr_bytes,
        'trash_count'   => $tr_count,
        'cache_bytes'   => $th_bytes + $di_bytes + $ex_bytes,
        'exports_bytes' => $ex_bytes,
        'dedup_bytes'   => $dedup_total,
        'app_limit'     => $effective_limit,
        'server'        => $srv,
    ];
}

$action = $_GET['action'] ?? '';
if ($action === 'csrf') {
    json_out(['csrf' => $_SESSION['csrf'] ?? '']);
}
// Run expiry check only on initial page load or group refresh, not on every upload/process chunk.
if ($action === '' || $action === 'groups') {
    purge_expired();
}
$allowed_ext = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp', 'gif' => 'gif'];

if ($action === 'upload' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    verify_csrf();
    $added = []; $rejected = []; $new_entries = [];
    $files = $_FILES['files'] ?? null;
    if (!$files || !is_array($files['name'])) json_out(['added' => [], 'rejected' => [['name' => '', 'reason' => 'No files received.']]]);
    $count = min(count($files['name']), MAX_BATCH);
    for ($i = 0; $i < $count; $i++) {
        $name = (string)$files['name'][$i];
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $rejected[] = ['name' => $name, 'reason' => 'Upload failed (code ' . (int)$files['error'][$i] . ').'];
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $is_heic = in_array($ext, ['heic', 'heif', 'hif'], true);
        $taken = null;
        if ($is_heic) {
            // The ORIGINAL file is stored as-is. GD cannot read HEIC and
            // browsers can't show it, so a JPEG copy (display/) is made in
            // ?action=process for hashing/thumbnails/preview — downloads always get the original.
            if (!class_exists('Imagick')) {
                $rejected[] = ['name' => $name, 'reason' => 'HEIC is not supported on this server — convert to JPEG first.'];
                continue;
            }
            $tmp = $files['tmp_name'][$i];
            $info = [0, 0];
        } else {
            if (!isset($allowed_ext[$ext])) {
                $rejected[] = ['name' => $name, 'reason' => 'Unsupported type. Use JPG, PNG, WebP, GIF or HEIC.'];
                continue;
            }
            $tmp = $files['tmp_name'][$i];
            $info = @getimagesize($tmp);
            if (!$info) { $rejected[] = ['name' => $name, 'reason' => 'Not a readable image.']; continue; }
        }
        $md5 = md5_file($tmp);
        $stored = substr($md5, 0, 12) . '_' . bin2hex(random_bytes(4)) . '.' . ($is_heic ? $ext : $allowed_ext[$ext]);
        $dest = __DIR__ . '/uploads/' . $stored;
        if (!move_uploaded_file($tmp, $dest)) { $rejected[] = ['name' => $name, 'reason' => 'Could not save file.']; continue; }
        // Thumbnail + hash + HEIC display conversion happen in ?action=process
        // so the upload endpoint returns immediately at full network speed.
        $new_entries[$stored] = [
            'stored' => $stored, 'orig' => $name, 'size' => filesize($dest),
            'w' => $info[0], 'h' => $info[1], 'md5' => $md5, 'dhash' => null,
            'phash' => null, 'colour' => null, 'sharpness' => null, 'taken' => $taken,
        ];
        $added[] = $stored;
    }
    $total = update_state(function (&$state) use ($new_entries) {
        foreach ($new_entries as $k => $v) $state['files'][$k] = $v;
        return count($state['files']);
    });
    json_out(['added' => $added, 'rejected' => $rejected, 'total' => $total]);
}

if ($action === 'process') {
    $state = load_state();
    $worker = max(0, (int)($_GET['worker'] ?? 0));
    $workers = max(1, min(6, (int)($_GET['workers'] ?? 1)));
    $done = 0;
    $updates = [];
    $missing = [];
    $t_start = microtime(true);
    foreach ($state['files'] as $id => $f) {
        // Time-boxed batching: stop after PROCESS_BATCH items OR after 5 seconds
        // (with at least 1 item done) so reverse proxies never hit a 504 timeout.
        if ($done >= PROCESS_BATCH || ($done > 0 && (microtime(true) - $t_start) >= 5.0)) break;
        // Shard work deterministically across parallel workers so they never collide.
        if ($workers > 1 && (abs(crc32($id)) % $workers) !== $worker) continue;
        $thumb = __DIR__ . '/thumbs/' . $id . '.jpg';
        $disp = display_copy_path($id);
        $need_dhash = empty($f['dhash']);
        $need_phash = empty($f['phash']);
        $need_colour = empty($f['colour']);
        $need_sharp = empty($f['sharpness']);
        // taken === null means unchecked; taken === 0 means checked & no EXIF date
        $need_taken = !array_key_exists('taken', $f) || $f['taken'] === null;
        $need_thumb = !is_file($thumb);
        $is_heic = is_heic_id($id);
        $want_preview = $is_heic || (($f['size'] ?? 0) > 450000) || (($f['w'] ?? 0) > 1600) || (($f['h'] ?? 0) > 1600);
        $need_preview = $want_preview && !is_file($disp);
        if (!$need_dhash && !$need_phash && !$need_colour && !$need_sharp && !$need_taken && !$need_thumb && !$need_preview) continue;
        $p = __DIR__ . '/uploads/' . $id;
        if (!is_file($p)) { $missing[] = $id; continue; }
        if ($is_heic) {
            // Single Imagick decode produces both 1600px display/ preview and 400px thumb.
            if ($need_preview || $need_thumb || empty($f['w']) || empty($f['h']) || $need_taken) {
                $hmeta = [];
                if (!make_heic_outputs($p, $disp, $thumb, $hmeta)) {
                    @unlink($p);
                    $missing[] = $id;
                    continue;
                }
                if (!empty($hmeta['w']) && !empty($hmeta['h'])) {
                    $f['w'] = $hmeta['w'];
                    $f['h'] = $hmeta['h'];
                }
                if ($need_taken && array_key_exists('taken', $hmeta)) {
                    $f['taken'] = $hmeta['taken'];
                    $need_taken = false;
                }
            }
            if ($need_dhash || $need_phash || $need_colour || $need_sharp) {
                $t = @imagecreatefromjpeg($thumb);
                if ($t) {
                    if ($need_dhash) $f['dhash'] = dhash_from_gd($t);
                    if ($need_phash) $f['phash'] = phash_from_gd($t);
                    if ($need_colour) $f['colour'] = colour_from_gd($t);
                    if ($need_sharp) $f['sharpness'] = sharpness_from_gd($t);
                    imagedestroy($t);
                }
            }
        } else {
            if ($need_dhash || $need_phash || $need_colour || $need_sharp || $need_thumb || $need_preview || empty($f['w']) || empty($f['h'])) {
                // Single GD decode -> 1600px preview -> 400px thumb -> hashes (hierarchical).
                $img = load_image_fixed($p);
                if (!$img) {
                    @unlink($p);
                    @unlink($thumb);
                    @unlink($disp);
                    $missing[] = $id;
                    continue;
                }
                if ($img) {
                    $f['w'] = imagesx($img);
                    $f['h'] = imagesy($img);
                    $src_for_thumb = $img;
                    $prev_gd = null;
                    if ($need_preview) {
                        $prev_gd = make_gd_preview($img, $disp);
                        imagedestroy($img);
                        $img = null;
                        $src_for_thumb = $prev_gd;
                    }
                    if ($need_thumb) {
                        $t = make_thumb_from_gd($src_for_thumb, $thumb);
                    } elseif ($need_dhash || $need_phash || $need_colour || $need_sharp) {
                        $sw = imagesx($src_for_thumb); $sh = imagesy($src_for_thumb);
                        $tw = min(400, $sw); $th = (int)round($sh * $tw / max(1, $sw));
                        $t = imagecreatetruecolor($tw, $th);
                        imagecopyresampled($t, $src_for_thumb, 0, 0, 0, 0, $tw, $th, $sw, $sh);
                    } else {
                        $t = null;
                    }
                    if ($img) imagedestroy($img);
                    if ($prev_gd) imagedestroy($prev_gd);
                    if ($t) {
                        if ($need_dhash) $f['dhash'] = dhash_from_gd($t);
                        if ($need_phash) $f['phash'] = phash_from_gd($t);
                        if ($need_colour) $f['colour'] = colour_from_gd($t);
                        if ($need_sharp) $f['sharpness'] = sharpness_from_gd($t);
                        imagedestroy($t);
                    }
                }
            }
            if ($need_taken) $f['taken'] = exif_taken($p);
        }
        $f['preview'] = is_file($disp) ? ('display/' . basename($disp)) : null;
        $updates[$id] = $f;
        $done++;
    }
    $stats = update_state(function (&$s) use ($updates, $missing) {
        foreach ($missing as $id) unset($s['files'][$id]);
        foreach ($updates as $id => $f) {
            if (isset($s['files'][$id])) {
                $s['files'][$id] = $f;
            }
        }
        $rem = 0;
        foreach ($s['files'] as $id => $f) {
            $need_taken = !array_key_exists('taken', $f) || $f['taken'] === null;
            $want_prev = is_heic_id($id) || (($f['size'] ?? 0) > 450000) || (($f['w'] ?? 0) > 1600) || (($f['h'] ?? 0) > 1600);
            $need_prev = $want_prev && !is_file(display_copy_path($id));
            if (empty($f['dhash']) || empty($f['phash']) || empty($f['colour']) || empty($f['sharpness']) || $need_taken || !is_file(__DIR__ . '/thumbs/' . $id . '.jpg') || $need_prev) $rem++;
        }
        return ['remaining' => $rem, 'total' => count($s['files'])];
    });
    json_out(['processed' => $done, 'remaining' => $stats['remaining'], 'total' => $stats['total']]);
}

if ($action === 'groups') {
    $state = load_state();
    $algo = $_GET['algo'] ?? 'dhash';
    if (!in_array($algo, ['dhash', 'phash', 'colour'], true)) $algo = 'dhash';
    $defaults = ['dhash' => 8, 'phash' => 8, 'colour' => 0.90];
    $threshold = isset($_GET['threshold']) ? (float)$_GET['threshold'] : $defaults[$algo];
    if ($algo === 'colour') $threshold = max(0, min(1, $threshold));
    else $threshold = (int)max(0, min(20, $threshold));
    $time_window = (int)($_GET['time_window'] ?? 0);
    $time_window = max(0, min(3600, $time_window));
    $groups = compute_groups($state['files'], $algo, $threshold, $time_window);
    $singles = 0;
    $in_group = [];
    foreach ($groups as $g) foreach ($g['members'] as $m) $in_group[$m] = true;
    foreach ($state['files'] as $id => $f) if (empty($in_group[$id])) $singles++;
    json_out([
        'files' => $state['files'], 'groups' => $groups, 'singles' => $singles,
        'algo' => $algo, 'threshold' => $threshold, 'time_window' => $time_window,
        'storage' => get_storage_info(),
    ]);
}

if ($action === 'empty_trash' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    verify_csrf();
    $purged = 0;
    foreach (glob(__DIR__ . '/trash/*') ?: [] as $t) {
        if (is_file($t) && @unlink($t)) {
            @unlink(__DIR__ . '/thumbs/' . basename($t) . '.jpg');
            $purged++;
        }
    }
    update_state(function (&$state) {
        $state['trash'] = [];
    });
    json_out(['purged' => $purged, 'storage' => get_storage_info()]);
}

if ($action === 'trash_list') {
    $state = load_state();
    $items = [];
    $t_start = microtime(true);
    foreach (glob(__DIR__ . '/trash/*') ?: [] as $t) {
        if (!is_file($t)) continue;
        $id = basename($t);
        $meta = $state['trash'][$id] ?? null;
        $is_heic = is_heic_id($id);
        $thumb_file = __DIR__ . '/thumbs/' . $id . '.jpg';
        if ($is_heic && !is_file($thumb_file) && (microtime(true) - $t_start) < 5.0) {
            make_heic_outputs($t, null, $thumb_file);
        }
        $items[] = [
            'id'         => $id,
            'orig'       => $meta['orig'] ?? $id,
            'size'       => (int)($meta['size'] ?? @filesize($t)),
            'w'          => (int)($meta['w'] ?? 0),
            'h'          => (int)($meta['h'] ?? 0),
            'deleted_at' => (int)($meta['deleted_at'] ?? @filemtime($t)),
            'is_heic'    => $is_heic,
            'thumb'      => is_file($thumb_file) ? ('thumbs/' . $id . '.jpg') : null,
        ];
    }
    usort($items, function ($a, $b) { return $b['deleted_at'] <=> $a['deleted_at']; });
    json_out(['items' => $items, 'storage' => get_storage_info()]);
}

if ($action === 'restore' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    verify_csrf();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $ids = (array)($in['files'] ?? []);
    $restored = update_state(function (&$state) use ($ids) {
        $out = [];
        foreach ($ids as $id) {
            $id = basename((string)$id);
            $src = __DIR__ . '/trash/' . $id;
            $dst = __DIR__ . '/uploads/' . $id;
            if (!is_file($src)) continue;
            if (!@rename($src, $dst)) continue;
            @touch($dst);
            $meta = $state['trash'][$id] ?? null;
            unset($state['trash'][$id]);
            if (is_array($meta)) {
                unset($meta['deleted_at']);
                $state['files'][$id] = $meta;
            } else {
                $is_heic = is_heic_id($id);
                $info = [0, 0];
                if ($is_heic && class_exists('Imagick')) {
                    try {
                        $im = new Imagick($dst);
                        $im->autoOrient();
                        $info = [$im->getImageWidth(), $im->getImageHeight()];
                        $im->clear();
                    } catch (Exception $e) {}
                } else {
                    $gi = @getimagesize($dst);
                    if ($gi) $info = [$gi[0], $gi[1]];
                }
                $state['files'][$id] = [
                    'stored' => $id, 'orig' => $id, 'size' => (int)@filesize($dst),
                    'w' => $info[0], 'h' => $info[1], 'md5' => @md5_file($dst),
                    'dhash' => null, 'phash' => null, 'colour' => null,
                    'sharpness' => null, 'taken' => null,
                ];
            }
            $out[] = $id;
        }
        return $out;
    });
    json_out(['restored' => $restored, 'storage' => get_storage_info()]);
}

if ($action === 'delete' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    verify_csrf();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $ids = (array)($in['files'] ?? []);
    $res = update_state(function (&$state) use ($ids) {
        $moved = [];
        $now = time();
        foreach ($ids as $id) {
            if (!isset($state['files'][$id])) continue;
            $src = __DIR__ . '/uploads/' . $id;
            if (is_file($src)) {
                @rename($src, __DIR__ . '/trash/' . $id);
                // Trash clock starts at delete time, so auto-delete gives
                // trashed files a fresh window instead of using upload time.
                @touch(__DIR__ . '/trash/' . $id, $now);
            }
            // Keep tiny 400px thumb for fast Trash previews (including HEIC); unlink only the large 1600px display copy.
            @unlink(display_copy_path($id));
            $entry = $state['files'][$id];
            $entry['deleted_at'] = $now;
            $state['trash'][$id] = $entry;
            unset($state['files'][$id]);
            $moved[] = $id;
        }
        return ['deleted' => $moved, 'remaining' => count($state['files'])];
    });
    $res['storage'] = get_storage_info();
    json_out($res);
}

if ($action === 'clear' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    verify_csrf();
    // Soft clear: everything goes to trash (fresh 7-day clock), nothing is
    // permanently deleted — same as deleting each photo by hand.
    $moved = update_state(function (&$state) {
        $now = time();
        $ids = array_keys($state['files']);
        foreach ($ids as $id) {
            $src = __DIR__ . '/uploads/' . $id;
            if (is_file($src)) {
                @rename($src, __DIR__ . '/trash/' . $id);
                @touch(__DIR__ . '/trash/' . $id, $now);
            }
            // Keep tiny 400px thumb for fast Trash previews (including HEIC); unlink only the large 1600px display copy.
            @unlink(display_copy_path($id));
            $entry = $state['files'][$id];
            $entry['deleted_at'] = $now;
            $state['trash'][$id] = $entry;
        }
        $state['files'] = [];
        return $ids;
    });
    // Also remove cached export ZIPs so clearing uploads immediately frees export space.
    foreach (glob(__DIR__ . '/exports/*.zip') ?: [] as $z) {
        if (is_file($z)) @unlink($z);
    }
    json_out(['cleared' => true, 'deleted' => $moved]);
}

if ($action === 'download') {
    // Build a standard STORE (uncompressed) ZIP into exports/ and serve it as a static
    // file via HTTP redirect so the web server handles Content-Length, HTTP Range/Resume,
    // and multi-minute 500MB+ downloads with zero PHP execution timeout or mid-stream truncation.
    $state = load_state();
    if (!count($state['files'])) {
        http_response_code(400);
        json_out(['error' => 'Nothing to download.']);
    }
    $entries = [];
    $used = [];
    $sig_parts = [];
    foreach ($state['files'] as $id => $f) {
        $p = __DIR__ . '/uploads/' . $id;
        if (!is_file($p)) continue;
        $name = preg_replace('/[\/\\\\\x00-\x1f\x7f]/', '_', basename((string)$f['orig']));
        if ($name === '' || $name === '.' || $name === '..') $name = $id;
        $base = $name; $i = 2;
        while (isset($used[$name])) {
            $dot = strrpos($base, '.');
            $name = ($dot !== false ? substr($base, 0, $dot) . ' (' . $i . ')' . substr($base, $dot) : $base . ' (' . $i . ')');
            $i++;
        }
        $used[$name] = true;
        $size = (int)@filesize($p);
        $mtime = (int)@filemtime($p) ?: time();
        $dt = getdate($mtime);
        $dostime = (($dt['hours'] & 0x1f) << 11) | (($dt['minutes'] & 0x3f) << 5) | (($dt['seconds'] >> 1) & 0x1f);
        $dosdate = ((max(1980, $dt['year']) - 1980) << 9) | (($dt['mon'] & 0x0f) << 5) | ($dt['mday'] & 0x1f);
        $entries[] = ['path' => $p, 'name' => $name, 'size' => $size, 'dostime' => $dostime, 'dosdate' => $dosdate];
        $sig_parts[] = $id . ':' . $size . ':' . $name;
    }
    if (!$entries) {
        http_response_code(400);
        json_out(['error' => 'Nothing to download.']);
    }
    sort($sig_parts);
    $sig = substr(md5(implode('|', $sig_parts)), 0, 12);
    $zip_name = 'tripkeepers-' . $sig . '.zip';
    $zip_path = __DIR__ . '/exports/' . $zip_name;

    // Serialize ZIP builds via lock file so concurrent download clicks never
    // corrupt the same .part file; the second caller immediately reuses the built ZIP.
    $dl_lock = @fopen(__DIR__ . '/exports/.build.lock', 'c+');
    if ($dl_lock) @flock($dl_lock, LOCK_EX);

    // Clean up stale export zips before building a new one.
    foreach (glob(__DIR__ . '/exports/*.zip') ?: [] as $old) {
        if (basename($old) !== $zip_name) @unlink($old);
    }

    if (!is_file($zip_path)) {
        @set_time_limit(180);
        $tmp_path = $zip_path . '.' . getmypid() . '.part';
        $out = @fopen($tmp_path, 'wb');
        if (!$out) {
            if ($dl_lock) { @flock($dl_lock, LOCK_UN); fclose($dl_lock); }
            http_response_code(500);
            json_out(['error' => 'Could not create export archive.']);
        }
        $cd = '';
        $offset = 0;
        $count = 0;
        $write_ok = true;
        $write_all = function ($fp, $data) {
            $len = strlen($data);
            $n = @fwrite($fp, $data);
            return $n !== false && $n === $len;
        };
        foreach ($entries as $e) {
            $fp = @fopen($e['path'], 'rb');
            if (!$fp) continue;
            $flags = 0x0808; // Data descriptor + UTF-8 filename
            $nlen = strlen($e['name']);
            $lhdr = pack('VvvvvvVVVvv',
                0x04034b50, 20, $flags, 0, $e['dostime'], $e['dosdate'],
                0, 0, 0, $nlen, 0
            ) . $e['name'];
            if (!$write_all($out, $lhdr)) { $write_ok = false; fclose($fp); break; }
            $ctx = hash_init('crc32b');
            $written = 0;
            while (!feof($fp)) {
                $buf = fread($fp, 524288);
                if ($buf === false || $buf === '') break;
                hash_update($ctx, $buf);
                if (!$write_all($out, $buf)) { $write_ok = false; break; }
                $written += strlen($buf);
            }
            fclose($fp);
            if (!$write_ok) break;
            $crc = hexdec(hash_final($ctx));
            $dd = pack('VVVV', 0x08074b50, $crc, $written, $written);
            if (!$write_all($out, $dd)) { $write_ok = false; break; }

            $cd .= pack('VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, $flags, 0, $e['dostime'], $e['dosdate'],
                $crc, $written, $written, $nlen, 0, 0, 0, 0, 32, $offset
            ) . $e['name'];
            $offset += strlen($lhdr) + $written + strlen($dd);
            $count++;
        }
        if ($write_ok) {
            $eocd = $cd . pack('VvvvvVVv',
                0x06054b50, 0, 0, $count, $count, strlen($cd), $offset, 0
            );
            if (!$write_all($out, $eocd)) $write_ok = false;
        }
        fclose($out);
        if (!$write_ok || !@rename($tmp_path, $zip_path)) {
            @unlink($tmp_path);
            if ($dl_lock) { @flock($dl_lock, LOCK_UN); fclose($dl_lock); }
            http_response_code(500);
            json_out(['error' => 'Could not finish export archive (server disk may be full).']);
        }
    }
    if ($dl_lock) { @flock($dl_lock, LOCK_UN); fclose($dl_lock); }

    if (($_GET['mode'] ?? '') === 'prepare') {
        json_out(['url' => 'exports/' . $zip_name, 'name' => 'tripkeepers-' . date('Ymd-His') . '.zip', 'size' => (int)@filesize($zip_path)]);
    }
    header('Location: exports/' . $zip_name, true, 302);
    exit;
}

// ---- HTML UI ----
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="<?php echo htmlspecialchars($_SESSION['csrf'] ?? ''); ?>">
<title>TripKeepers — Photo &amp; Video Dedup Service</title>
<style>
  body{font-family:system-ui,-apple-system,sans-serif;max-width:1120px;margin:0 auto;padding:20px;color:#222;background:#fafafa}
  h1{font-size:24px;margin:0 0 4px}
  h1 span.tag{font-size:15px;font-weight:400;color:#666;margin-left:6px}
  .tabs{display:flex;gap:8px;align-items:center;margin:10px 0 14px;border-bottom:1px solid #e5e5e5;padding-bottom:10px;flex-wrap:wrap}
  .tab-btn{padding:8px 16px;border:1px solid #d1d5db;border-radius:999px;background:#fff;color:#374151;font-weight:500;font-size:14px;cursor:pointer;display:inline-flex;align-items:center;gap:7px}
  .tab-btn:hover{background:#f3f4f6}
  .tab-btn.active{background:#2563eb;color:#fff;border-color:#2563eb}
  .tab-badge{font-size:11.5px;font-weight:600;background:rgba(0,0,0,.08);color:inherit;padding:1px 7px;border-radius:999px;display:none}
  .tab-btn.active .tab-badge{background:rgba(255,255,255,.24);color:#fff}
  .vd-privacy{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:10px;padding:9px 14px;font-size:13px;margin:0 0 14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
  #vd-drop{border:2px dashed #aaa;border-radius:12px;padding:26px 20px;text-align:center;background:#fff;cursor:pointer}
  #vd-drop.over{border-color:#2563eb;background:#eff6ff}
  .vd-drop-actions{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:12px}
  .vd-stats{background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:10px 14px;margin:0 0 14px;font-size:13px;color:#444;display:none;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
  #vd-prog{background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:12px 14px;margin:14px 0;display:none}
  .vd-prog-top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;font-size:13px}
  #vd-bar{width:0%;height:100%;background:#2563eb;transition:width .2s ease}
  .vd-card{width:270px;display:flex;flex-direction:column}
  .vd-filmwrap{position:relative;border-radius:6px;overflow:hidden;background:#111;cursor:pointer;height:110px;display:flex;align-items:center;justify-content:center}
  .vd-filmwrap img{width:100%;height:100%;object-fit:cover;display:block}
  .vd-novid{color:#9ca3af;font-size:12px;text-align:center;padding:8px}
  .vd-dur-pill{position:absolute;right:6px;bottom:6px;background:rgba(0,0,0,.78);color:#fff;font-size:11px;font-weight:600;padding:2px 6px;border-radius:4px;font-variant-numeric:tabular-nums}
  .vd-res-pill{position:absolute;left:6px;bottom:6px;background:rgba(0,0,0,.72);color:#e5e7eb;font-size:11px;padding:2px 6px;border-radius:4px}
  .vd-play-icon{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,.12);opacity:0;transition:opacity .15s;color:#fff;font-size:28px;text-shadow:0 2px 8px rgba(0,0,0,.6)}
  .vd-filmwrap:hover .vd-play-icon{opacity:1}
  .badge.trim{background:#ede9fe;color:#5b21b6}
  .badge.warn{background:#ffedd5;color:#9a3412}
  .badge.junk{background:#fef3c7;color:#92400e}
  .vd-filters{display:none;gap:7px;flex-wrap:wrap;align-items:center;margin:10px 0 14px}
  .vd-pill{padding:5px 12px;border:1px solid #d1d5db;border-radius:999px;background:#fff;color:#374151;font-size:12.5px;font-weight:500;cursor:pointer}
  .vd-pill:hover{background:#f3f4f6}
  .vd-pill.active{background:#111827;color:#fff;border-color:#111827}
  #vd-viewer{border:none;border-radius:12px;padding:0;max-width:min(96vw,1160px);width:100%;background:#111;color:#eee}
  #vd-viewer::backdrop{background:rgba(0,0,0,.82)}
  #vd-viewer .vbody{padding:14px}
  #vd-viewer .vtop{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px}
  #vd-viewer .vcount{font-size:14px;color:#bbb}
  #vd-viewer .vtop button{background:#222;color:#eee;border-color:#555;padding:5px 10px;font-size:12px}
  #vd-viewer .vstage{display:flex;gap:12px;justify-content:center;align-items:stretch;min-height:240px}
  #vd-viewer .vpane{flex:1 1 0;min-width:0;display:flex;flex-direction:column;align-items:center;background:#000;border-radius:8px;padding:6px}
  #vd-viewer .vpane-label{font-size:12px;color:#9ca3af;margin-bottom:6px;width:100%;text-align:left;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  #vd-viewer video{width:100%;max-height:60vh;border-radius:4px;background:#000}
  #vd-viewer .syncbar{display:flex;align-items:center;gap:10px;margin:10px 0 6px;background:#1c1c1c;padding:8px 12px;border-radius:8px}
  #vd-viewer .syncbar button{background:#2a2a2a;color:#eee;border-color:#555;padding:5px 10px;font-size:12.5px}
  #vd-viewer .syncbar input[type=range]{flex:1;accent-color:#2563eb}
  #vd-viewer .syncbar .stime{font-size:12px;color:#ccc;font-variant-numeric:tabular-nums;min-width:86px;text-align:right}
  #vd-viewer .vmeta{font-size:13px;color:#bbb;margin:8px 0;word-break:break-word}
  #vd-viewer .vstrip{display:flex;gap:8px;overflow-x:auto;padding:6px 0}
  #vd-viewer .vstrip button{border:2px solid transparent;border-radius:6px;padding:0;background:#222;cursor:pointer;flex:0 0 auto;overflow:hidden}
  #vd-viewer .vstrip button.on{border-color:#2563eb}
  #vd-viewer .vstrip button.marked{opacity:.55;border-color:#dc2626}
  #vd-viewer .vstrip button.marked.on{opacity:1;border-color:#f87171}
  #vd-viewer .vstrip img{width:104px;height:52px;object-fit:cover;display:block}
  #vd-viewer .vbtns{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
  #vd-viewer .vbtns button{background:#222;color:#eee;border-color:#555}
  #vd-viewer .vbtns button.primary{background:#2563eb;border-color:#2563eb}
  #vd-viewer .vbtns button.danger{background:#b91c1c;border-color:#b91c1c}
  #vd-scriptdlg{border:none;border-radius:12px;padding:0;max-width:min(96vw,740px);width:100%;background:#fff;color:#222;box-shadow:0 20px 45px rgba(0,0,0,.25)}
  #vd-scriptdlg::backdrop{background:rgba(0,0,0,.6)}
  #vd-scriptdlg .sbody{padding:18px;display:flex;flex-direction:column;gap:12px}
  #vd-scriptdlg textarea{width:100%;height:220px;font-family:ui-monospace,Consolas,monospace;font-size:12px;padding:10px;border:1px solid #ccc;border-radius:8px;box-sizing:border-box}
  .sub{color:#666;margin:0 0 18px}
  #drop{border:2px dashed #aaa;border-radius:12px;padding:28px;text-align:center;background:#fff;cursor:pointer}
  #drop.over{border-color:#2563eb;background:#eff6ff}
  .row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:14px 0}
  button{padding:9px 14px;border:1px solid #ccc;border-radius:8px;background:#fff;cursor:pointer}
  button.primary{background:#2563eb;color:#fff;border-color:#2563eb}
  button.danger{background:#b91c1c;color:#fff;border-color:#b91c1c}
  button:disabled{opacity:.5;cursor:default}
  select,input[type=file]{padding:8px}
  #status{color:#444;min-height:1.2em}
  .group{background:#fff;border:1px solid #ddd;border-radius:12px;padding:14px;margin:16px 0}
  .group h3{margin:0 0 10px;font-size:16px}
  .grid{display:flex;gap:12px;flex-wrap:wrap}
  .card{width:220px;border:1px solid #e5e5e5;border-radius:10px;padding:8px;background:#fff;transition:opacity .3s ease,transform .3s ease}
  .card.deleting{opacity:0;transform:scale(.92) translateY(4px)}
  .card.keeper{border-color:#16a34a;box-shadow:0 0 0 1px #16a34a}
  .card img{width:100%;height:150px;object-fit:cover;border-radius:6px;display:block;cursor:pointer}
  .card .meta{font-size:12px;color:#555;margin-top:6px;line-height:1.5;word-break:break-word}
  .badge{display:inline-block;font-size:11px;background:#dcfce7;color:#166534;border-radius:999px;padding:2px 8px;margin-top:4px;margin-right:4px}
  .badge.sharp{background:#dbeafe;color:#1e40af}
  .badge.exact{background:#fef3c7;color:#92400e}
  .badge.match{background:#f3f4f6;color:#374151}
  .badge.del{background:#fee2e2;color:#991b1b}
  .del-one{padding:6px 10px;font-size:12px}
  .pickline{font-size:12px;color:#555;display:block;margin-top:6px}
  .note{font-size:13px;color:#666}
  #trashdlg{border:none;border-radius:12px;padding:0;max-width:min(96vw,880px);width:100%;background:#fff;color:#222;box-shadow:0 20px 45px rgba(0,0,0,.25)}
  #trashdlg::backdrop{background:rgba(0,0,0,.6)}
  #trashdlg .tbody{padding:18px;max-height:82vh;display:flex;flex-direction:column;gap:12px}
  #trashdlg .ttop{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
  #trashdlg .tlist{overflow-y:auto;display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:10px;padding:4px 0}
  .tcard{border:1px solid #e5e5e5;border-radius:8px;padding:8px;background:#fafafa;font-size:12px;display:flex;flex-direction:column;gap:6px}
  .tcard img{width:100%;height:110px;object-fit:cover;border-radius:5px;background:#e5e7eb}
  .tcard .noimg{width:100%;height:110px;border-radius:5px;background:#e5e7eb;display:flex;align-items:center;justify-content:center;color:#666;font-weight:600}
  #viewer{border:none;border-radius:12px;padding:0;max-width:min(96vw,1080px);width:100%;background:#111;color:#eee}
  #viewer::backdrop{background:rgba(0,0,0,.8)}
  #viewer .vbody{padding:14px}
  #viewer .vtop{display:flex;justify-content:space-between;align-items:center;gap:10px}
  #viewer .vtop .vcount{font-size:14px;color:#bbb}
  #viewer .vimgwrap{text-align:center;min-height:200px;max-height:74vh;overflow:auto;display:flex;gap:10px;justify-content:center;align-items:center}
  #viewer .vpane{flex:1 1 0;min-width:0;display:flex;flex-direction:column;align-items:center}
  #viewer .vpane-label{font-size:12px;color:#9ca3af;margin-bottom:4px}
  #viewer img.vimg{max-width:100%;max-height:70vh;object-fit:contain}
  #viewer img.vimg.zoom{max-width:none;max-height:none}
  #viewer .vstrip button.marked{opacity:.55;border-color:#dc2626}
  #viewer .vstrip button.marked.on{opacity:1;border-color:#f87171}
  #viewer .vmeta{font-size:13px;color:#bbb;margin:10px 0;word-break:break-word}
  #viewer .vstrip{display:flex;gap:8px;overflow-x:auto;padding:6px 0}
  #viewer .vstrip button{border:2px solid transparent;border-radius:6px;padding:0;background:none;cursor:pointer;flex:0 0 auto}
  #viewer .vstrip button.on{border-color:#2563eb}
  #viewer .vstrip img{width:72px;height:54px;object-fit:cover;border-radius:4px;display:block}
  #viewer .vbtns{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
  #viewer .vbtns button{background:#222;color:#eee;border-color:#555}
  #viewer .vbtns button.primary{background:#2563eb;border-color:#2563eb}
  #viewer .vbtns button.danger{background:#b91c1c;border-color:#b91c1c}
  #viewer .vbtns a{color:#93c5fd;align-self:center}
  .storage-bar{background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:10px 14px;margin:0 0 14px;font-size:12.5px;color:#444;display:flex;flex-direction:column;gap:6px}
  .storage-bar.warn{border-color:#f59e0b;background:#fffbeb}
  .storage-bar.crit{border-color:#dc2626;background:#fef2f2}
  .storage-top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
  .storage-track{height:7px;background:#e5e7eb;border-radius:999px;overflow:hidden;display:flex}
  .storage-seg-up{background:#2563eb;height:100%;transition:width .3s}
  .storage-seg-tr{background:#94a3b8;height:100%;transition:width .3s}
  .storage-bar.warn .storage-seg-up{background:#d97706}
  .storage-bar.crit .storage-seg-up{background:#dc2626}
  .storage-legend{display:flex;gap:14px;align-items:center;flex-wrap:wrap;color:#666;font-size:12px}
  .dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:5px}
  .storage-alert{color:#b45309;font-weight:500}
  .storage-bar.crit .storage-alert{color:#b91c1c}
  .link-btn{background:none;border:none;padding:0;color:#2563eb;text-decoration:underline;cursor:pointer;font-size:12px}
  #prog{background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:12px 14px;margin:14px 0}
  .prog-steps{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;font-size:12.5px}
  .prog-pills{display:flex;gap:14px;flex-wrap:wrap;align-items:center}
  .pstep{color:#9ca3af;display:inline-flex;align-items:center;gap:5px;font-weight:500}
  .pstep.active{color:#2563eb;font-weight:600}
  .pstep.done{color:#16a34a}
  .prog-eta{font-weight:600;color:#374151;font-variant-numeric:tabular-nums}
  .prog-track{position:relative;background:#e5e7eb;border-radius:999px;height:10px;overflow:hidden}
  #bar{width:0%;height:100%;background:#2563eb;transition:width .25s ease}
  #prog-split{position:absolute;top:0;bottom:0;width:2px;background:rgba(255,255,255,.85);z-index:2;pointer-events:none}
</style>
</head>
<body>
<h1>TripKeepers <span class="tag">— Photo &amp; Video Dedup Service</span></h1>
<div class="tabs" role="tablist">
  <button type="button" class="tab-btn active" id="tab-btn-photos" role="tab" aria-selected="true">📷 Photos <span class="note" style="color:inherit;opacity:.75;font-weight:400">(Server)</span> <span class="tab-badge" id="tab-badge-photos"></span></button>
  <button type="button" class="tab-btn" id="tab-btn-videos" role="tab" aria-selected="false">🎬 Videos <span class="note" style="color:inherit;opacity:.75;font-weight:400">(Local · Zero Upload)</span> <span class="tab-badge" id="tab-badge-videos"></span></button>
  <?php if (DEDUP_PASSWORD !== '') echo '<a href="?action=logout" style="margin-left:auto;font-size:13px">Sign out</a>'; ?>
</div>

<div id="tab-photos">
<p class="sub">Upload trip photos (mixed photo + video drops automatically route videos to the local Videos tab with zero upload). Same-shot / near-duplicates get grouped so you can keep the best and delete the rest. Files are deleted to a server trash folder (7-day recovery). Download keepers (.zip) saves everything still uploaded, with original filenames.</p>

<div id="storage" class="storage-bar" style="display:none"></div>

<div id="drop">Drop photos (or mixed photos + videos) here, or click to choose<br><span class="note">JPG, PNG, WebP, GIF, HEIC/HIF — uploaded in parallel with a live progress bar. Any videos dropped here are automatically scanned locally in the Videos tab (never uploaded).</span>
<input type="file" id="picker" multiple accept="image/jpeg,image/png,image/webp,image/gif,image/heic,image/heif,.heic,.heif,.hif,video/*,.mp4,.mov,.m4v,.webm,.mkv" hidden></div>

<div class="row">
  <label>Algorithm: <select id="algo"><option value="colour" selected>Colour histogram</option><option value="dhash">dHash</option><option value="phash">pHash</option></select></label>
  <label>Similarity: <select id="threshold"><option value="5">Strict (92%+)</option><option value="8" selected>Normal (87.5%+)</option><option value="12">Loose (81%+)</option><option value="20">Very loose (69%+)</option></select></label>
  <label><input type="checkbox" id="burst"> Burst: also group photos taken within 30 seconds</label>
  <button id="regroup">Regroup</button>
  <button id="del-all-checked" class="primary" style="display:none">Delete all checked</button>
  <button id="download">Download keepers (.zip)</button>
  <button id="clear" class="danger">Clear all uploads</button>
</div>
<p class="note">Colour is the default — it ignores layout, so it can catch same-scene shots with different framing, but it can also match different photos that share a palette — treat Colour groups as review-only. dHash is best for same-shot copies. Burst mode lets photos taken seconds apart group at the loosest bar for the chosen algorithm.</p>
<p id="status"></p>
<div id="prog" style="display:none">
  <div class="prog-steps">
    <div class="prog-pills">
      <span class="pstep" id="ps-up">○ 1. Uploading</span>
      <span class="pstep" id="ps-proc">○ 2. Previews &amp; Hashing</span>
      <span class="pstep" id="ps-grp">○ 3. Grouping</span>
    </div>
    <span class="prog-eta" id="progeta"></span>
  </div>
  <div class="prog-track">
    <div id="bar"></div>
    <div id="prog-split" style="left:50%"></div>
  </div>
  <div id="progtext" class="note" style="margin-top:7px"></div>
</div>
<div id="results"></div>
</div><!-- /#tab-photos -->

<div id="tab-videos" style="display:none">
<p class="sub">Find duplicate, re-encoded, trimmed, or multi-take trip videos right in your browser. Streams directly from disk so 10+ GB of clips scan in under a minute with <strong>zero upload</strong> and low memory. Open a folder in Chrome/Edge to move duplicates straight into a local <code>_TripKeepers_Trash</code> folder, or drop files in any browser to export a safe 1-click move script.</p>
<div class="vd-privacy">
  <span>🔒 <strong>100% local &amp; private:</strong> Videos never leave your computer — zero server upload, zero disk quota used.</span>
  <span id="vd-fs-mode-badge" class="note" style="color:#1e40af;font-weight:500"></span>
</div>
<div id="vd-stats" class="vd-stats"></div>
<div id="vd-drop">
  <strong>Drop trip videos here</strong>, or choose a folder / files<br>
  <span class="note">MP4, MOV (H.264 &amp; HEVC), M4V, WebM, MKV — short trip clips (seconds to a few minutes) work best.</span>
  <div class="vd-drop-actions">
    <button type="button" id="vd-open-folder" class="primary">Open video folder (direct trash)</button>
    <button type="button" id="vd-pick-files">Choose video files</button>
  </div>
  <input type="file" id="vd-picker" multiple accept="video/*,.mp4,.mov,.m4v,.webm,.mkv,.avi,.3gp" hidden>
</div>
<div class="row">
  <label>Algorithm:
    <select id="vd-algo">
      <option value="dhash" selected>dHash (best for same video)</option>
      <option value="phash">pHash (best for re-encodes)</option>
      <option value="colour">Colour palette (broad takes)</option>
    </select>
  </label>
  <label>Similarity: <select id="vd-threshold"></select></label>
  <label><input type="checkbox" id="vd-burst" checked> Multi-take burst (within 3 min)</label>
  <label><input type="checkbox" id="vd-trim-match" checked> Detect trimmed clips</label>
  <label><input type="checkbox" id="vd-group-live" checked> Group &lt;3.5s Live Photo .MOVs separately</label>
  <button id="vd-regroup">Regroup</button>
  <button id="vd-act-checked" class="primary" style="display:none">Move checked to trash</button>
  <button id="vd-clear-list" class="danger" style="display:none">Clear list</button>
</div>
<p id="vd-status" style="color:#444;min-height:1.2em"></p>
<div id="vd-prog">
  <div class="vd-prog-top">
    <span id="vd-proglabel">Scanning videos…</span>
    <span class="prog-eta" id="vd-progeta"></span>
  </div>
  <div class="prog-track"><div id="vd-bar"></div></div>
  <div id="vd-progtext" class="note" style="margin-top:7px"></div>
</div>
<div id="vd-filters" class="vd-filters"></div>
<div id="vd-results"></div>
</div><!-- /#tab-videos -->

<dialog id="vd-viewer" aria-label="Video comparison player">
  <div class="vbody">
    <div class="vtop">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <span class="vcount" id="vd-vcount" aria-live="polite"></span>
        <button id="vd-vgprev" title="Previous group ([ or ↑)">← Prev group</button>
        <button id="vd-vgnext" title="Next group (] or ↓)">Next group →</button>
      </div>
      <button id="vd-vclose" aria-label="Close player">Close ✕</button>
    </div>
    <div class="vstage">
      <div class="vpane" id="vd-compare-pane" style="display:none">
        <div class="vpane-label" id="vd-compare-label">Keeper</div>
        <video id="vd-compare-vid" playsinline muted controls></video>
      </div>
      <div class="vpane">
        <div class="vpane-label" id="vd-main-label" style="display:none">Current</div>
        <video id="vd-main-vid" playsinline controls></video>
      </div>
    </div>
    <div class="syncbar">
      <button id="vd-vplay" type="button">▶ Play (Space)</button>
      <button id="vd-vmute" type="button">🔊 Audio</button>
      <input type="range" id="vd-vseek" min="0" max="1000" value="0" step="1">
      <span class="stime" id="vd-vtime">0:00 / 0:00</span>
    </div>
    <div class="vmeta" id="vd-vmeta"></div>
    <div class="vstrip" id="vd-vstrip"></div>
    <div class="vbtns">
      <button id="vd-vprev">← Prev</button>
      <button id="vd-vnext">Next →</button>
      <button id="vd-vkeeper" class="primary">Set as keeper (K)</button>
      <button id="vd-vtoggle">Mark for delete (M)</button>
      <button id="vd-vcompare">Compare with keeper (C)</button>
      <button id="vd-vdel" class="danger">Move to trash now (X)</button>
    </div>
    <p class="note" style="color:#999;margin:10px 0 0">Space play/pause · ← → video · ↑ ↓ or [ ] switch group · K set keeper · M toggle keep/delete · C synced compare · X trash now · Esc close</p>
  </div>
</dialog>

<dialog id="vd-scriptdlg" aria-label="Cleanup script">
  <div class="sbody">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
      <strong style="font-size:17px" id="vd-script-title">Move duplicates to _TripKeepers_Trash</strong>
      <button id="vd-script-close" type="button">Close ✕</button>
    </div>
    <p class="note" style="margin:0">Because files were added via drag-and-drop / file picker (browser sandbox), download and run this safe script inside your video folder. Nothing is permanently deleted — files are moved to <code>_TripKeepers_Trash/</code>.</p>
    <div class="row" style="margin:0">
      <button type="button" id="vd-script-ps1" class="primary">Download Windows (.ps1)</button>
      <button type="button" id="vd-script-sh">Download macOS / Linux (.sh)</button>
      <button type="button" id="vd-script-copy">Copy to clipboard</button>
    </div>
    <textarea id="vd-script-box" readonly></textarea>
  </div>
</dialog>

<dialog id="viewer" aria-label="Photo preview">
  <div class="vbody">
    <div class="vtop">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <span class="vcount" id="vcount" aria-live="polite"></span>
        <button id="vgprev" style="padding:4px 10px;font-size:12px;background:#222;color:#eee;border-color:#555" title="Previous group ([ or ↑)">← Prev group</button>
        <button id="vgnext" style="padding:4px 10px;font-size:12px;background:#222;color:#eee;border-color:#555" title="Next group (] or ↓)">Next group →</button>
      </div>
      <button id="vclose" aria-label="Close preview">Close ✕</button>
    </div>
    <div class="vimgwrap" id="vimgwrap">
      <div class="vpane" id="vcompare-pane" style="display:none">
        <div class="vpane-label" id="vcompare-label">Keeper</div>
        <img class="vimg" id="vcompare-img" src="" alt="">
      </div>
      <div class="vpane">
        <div class="vpane-label" id="vmain-label" style="display:none">Current</div>
        <img class="vimg" id="vimg" src="" alt="">
      </div>
    </div>
    <div class="vmeta" id="vmeta"></div>
    <div class="vstrip" id="vstrip"></div>
    <div class="vbtns">
      <button id="vprev">← Prev</button>
      <button id="vnext">Next →</button>
      <button id="vkeeper" class="primary">Set as keeper (K)</button>
      <button id="vtoggle">Mark for delete (Space)</button>
      <button id="vcompare">Compare with keeper (C)</button>
      <button id="vdel" class="danger">Delete now (X)</button>
      <a id="vdl" href="#" download>Download this photo</a>
    </div>
    <p class="note" style="color:#999;margin:10px 0 0">← → photo · ↑ ↓ or [ ] switch group · K set keeper · Space toggle keep/delete · C compare · X delete now · Z zoom · Esc close</p>
  </div>
</dialog>

<dialog id="trashdlg" aria-label="Trash recovery">
  <div class="tbody">
    <div class="ttop">
      <div>
        <strong style="font-size:17px">Trash (recoverable for 7 days)</strong>
        <span class="note" id="trash-sub" style="margin-left:8px"></span>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button id="trash-restore-all" class="primary">Restore all</button>
        <button id="trash-empty-all" class="danger">Empty trash permanently</button>
        <button id="trash-close">Close ✕</button>
      </div>
    </div>
    <div class="tlist" id="trash-list"></div>
  </div>
</dialog>

<script>
const $ = s => document.querySelector(s);
let CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
async function refreshCsrf(){
  try {
    const r = await fetch('?action=csrf');
    if(!r.ok) return false;
    const j = await r.json();
    if(j && j.csrf){ CSRF = j.csrf; return true; }
  } catch(e){}
  return false;
}
async function postJson(url, payload){
  const send = () => fetch(url, {
    method: 'POST',
    headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF},
    body: payload !== undefined ? JSON.stringify(payload) : undefined
  });
  let r = await send();
  if(r.status === 403 && await refreshCsrf()) r = await send();
  let j = {};
  try { j = await r.json(); } catch(e){}
  if(!r.ok) throw new Error(j.error || ('Request failed (HTTP ' + r.status + ')'));
  return j;
}

// Queue & state
let queue = [], uploading = false;
let lastData = null, lastStable = [], lastSingles = [];
let groupOrder = []; // anchor ids in first-seen order; groups keep their
// number and top-to-bottom order until algo/threshold/burst/Regroup resets it.
// Remembered in localStorage so the numbering also survives a page reload.
try { groupOrder = JSON.parse(localStorage.getItem('dedup-group-order') || '[]') || []; } catch(e){ groupOrder = []; }
function saveGroupOrder(){ try { localStorage.setItem('dedup-group-order', JSON.stringify(groupOrder)); } catch(e){} }
function resetGroupOrder(){ groupOrder = []; try { localStorage.removeItem('dedup-group-order'); } catch(e){} }

function stableGroups(groups){
  // A group's anchor is its first member seen; it survives as long as any
  // original member is still in the group, so deleting a photo never
  // renumbers or reorders the groups. New groups append at the end.
  const withAnchor = groups.map(g => {
    let anchor = g.members.find(id => groupOrder.includes(id));
    if(!anchor){ anchor = g.members[0]; groupOrder.push(anchor); }
    return {g, anchor};
  });
  withAnchor.sort((a, b) => groupOrder.indexOf(a.anchor) - groupOrder.indexOf(b.anchor));
  saveGroupOrder();
  return withAnchor.map(x => x.g);
}

function fmt(n){
  if(n >= 1073741824) return (n/1073741824).toFixed(1)+' GB';
  return n >= 1048576 ? (n/1048576).toFixed(1)+' MB' : Math.round(n/1024)+' KB';
}
function renderStorage(st){
  const el = $('#storage');
  if(!st || !el) return;
  const limit = st.app_limit || (2048 * 1048576);
  const upPct = Math.min(100, (st.uploads_bytes + st.cache_bytes) / limit * 100);
  const trPct = Math.min(100 - upPct, st.trash_bytes / limit * 100);
  const totalPct = (st.dedup_bytes / limit) * 100;
  let srvPct = 0, srvText = '';
  if(st.server && st.server.limit > 0){
    srvPct = (st.server.used / st.server.limit) * 100;
    srvText = 'Server quota: ' + fmt(st.server.used) + ' / ' + fmt(st.server.limit) + ' (' + fmt(st.server.free) + ' free)';
  }
  const maxPct = Math.max(totalPct, srvPct);
  el.classList.remove('warn', 'crit');
  let alertHtml = '';
  if(maxPct >= 90){
    el.classList.add('crit');
    alertHtml = '<div class="storage-alert">⚠ Storage critically high (' + Math.round(maxPct) + '% used). Download remaining and clear uploads or empty trash soon.</div>';
  } else if(maxPct >= 75){
    el.classList.add('warn');
    alertHtml = '<div class="storage-alert">⚠ High storage usage (' + Math.round(maxPct) + '% of budget). Consider emptying trash or clearing finished batches.</div>';
  }
  el.style.display = 'flex';
  el.innerHTML = '<div class="storage-top">'
    + '<span><strong>TripKeepers storage:</strong> ' + fmt(st.dedup_bytes) + ' of ' + fmt(limit) + ' budget (' + (totalPct < 1 && st.dedup_bytes > 0 ? '<1' : Math.round(totalPct)) + '%)</span>'
    + (srvText ? '<span class="note">' + esc(srvText) + '</span>' : '')
    + '</div>'
    + '<div class="storage-track">'
    + '<div class="storage-seg-up" style="width:' + upPct.toFixed(2) + '%" title="Active uploads & previews: ' + fmt(st.uploads_bytes + st.cache_bytes) + '"></div>'
    + '<div class="storage-seg-tr" style="width:' + trPct.toFixed(2) + '%" title="Trash (7-day recovery): ' + fmt(st.trash_bytes) + '"></div>'
    + '</div>'
    + '<div class="storage-legend">'
    + '<span><i class="dot" style="background:#2563eb"></i>Active uploads: ' + fmt(st.uploads_bytes) + ' (' + st.uploads_count + ' file' + (st.uploads_count===1?'':'s') + ')</span>'
    + '<span><i class="dot" style="background:#94a3b8"></i>Trash: ' + fmt(st.trash_bytes) + ' (' + st.trash_count + ' file' + (st.trash_count===1?'':'s') + ')'
    + (st.trash_count > 0 ? ' · <button type="button" class="link-btn" id="view-trash">View / Restore</button> · <button type="button" class="link-btn" id="empty-trash">Empty trash now</button>' : '')
    + '</span>'
    + (st.exports_bytes > 0 ? '<span><i class="dot" style="background:#f59e0b"></i>Export cache: ' + fmt(st.exports_bytes) + ' (auto-clears in 1h)</span>' : '')
    + '</div>'
    + alertHtml;
  const vbtn = $('#view-trash');
  if(vbtn) vbtn.addEventListener('click', openTrashModal);
  const btn = $('#empty-trash');
  if(btn){
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      btn.textContent = 'Emptying…';
      try {
        const j = await postJson('?action=empty_trash');
        renderStorage(j.storage);
        $('#status').textContent = 'Permanently emptied ' + j.purged + ' file' + (j.purged===1?'':'s') + ' from trash.';
      } catch(err){
        btn.disabled = false;
        btn.textContent = 'Empty trash now';
        $('#status').textContent = 'Could not empty trash: ' + err.message;
      }
    });
  }
}
function displayUrl(id){
  // Direct static 1600px JPEG preview in display/ (pre-generated for HEIC and large >450KB photos);
  // original file otherwise. Downloads always use uploads/<id>.
  const f = lastData && lastData.files ? lastData.files[id] : null;
  if(f && f.preview) return f.preview;
  const m = id.match(/^(.*)\.(heic|heif|hif)$/i);
  return m ? 'display/' + m[1] + '.jpg' : 'uploads/' + id;
}
function esc(s){ return String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }

function uploadBatch(batch, onprog){
  // Pack multiple files into a single request to eliminate HTTP round-trip
  // and state.lock contention overhead while keeping parallel worker throughput.
  return new Promise((resolve, reject) => {
    const fd = new FormData();
    batch.forEach(f => fd.append('files[]', f));
    fd.append('csrf', CSRF);
    const xhr = new XMLHttpRequest();
    xhr.open('POST', '?action=upload');
    xhr.setRequestHeader('X-CSRF-Token', CSRF);
    xhr.timeout = 600000; // 10 minutes for large photos on slow connections
    xhr.upload.onprogress = e => { if(e.lengthComputable) onprog(e.loaded, e.total); };
    xhr.onload = () => {
      if(xhr.status >= 200 && xhr.status < 300){
        try { resolve(JSON.parse(xhr.responseText)); }
        catch(err){ reject(new Error('Bad response from server')); }
      } else reject(new Error('Upload failed (HTTP ' + xhr.status + ')'));
    };
    xhr.onerror = () => reject(new Error('Network error during upload — check your connection and retry'));
    xhr.ontimeout = () => reject(new Error('Upload timed out after 10 minutes'));
    xhr.send(fd);
  });
}
async function processAll(onUpdate){
  // Run 2 parallel sharded workers (1 thread each) to match 2-core shared hosting without LVE thrashing.
  const workers = 2;
  let maxDone = 0;
  async function runWorker(w){
    let retries = 0;
    for(;;){
      const r = await fetch('?action=process&worker=' + w + '&workers=' + workers);
      const txt = await r.text();
      let j;
      try {
        j = JSON.parse(txt);
      } catch(err){
        if(retries < 5 && (r.status === 502 || r.status === 503 || r.status === 504 || r.status >= 500)){
          retries++;
          $('#status').textContent = 'Server busy processing large photos (HTTP ' + r.status + ') — retrying (' + retries + '/5)…';
          await new Promise(res => setTimeout(res, 1500));
          continue;
        }
        throw new Error('Server returned HTTP ' + r.status + ' while processing photos.');
      }
      retries = 0;
      const done = Math.max(maxDone, j.total - j.remaining);
      maxDone = done;
      if(j.total > 0 && (j.processed > 0 || j.remaining > 0)){
        const msg = 'Hashing & scoring sharpness… ' + done + ' / ' + j.total + ' done';
        $('#status').textContent = msg;
        if(onUpdate) onUpdate(done, j.total, msg);
      }
      if(!j.remaining || !j.processed) break;
    }
  }
  await Promise.all([runWorker(0), runWorker(1)]);
}
const ALGOS = {
  colour: {thresholds: [[0.95,'Strict (95%+)'],[0.90,'Normal (90%+)'],[0.85,'Loose (85%+)'],[0.80,'Very loose (80%+)']], def: '0.9'},
  dhash: {thresholds: [[5,'Strict (92%+)'],[8,'Normal (87.5%+)'],[12,'Loose (81%+)'],[20,'Very loose (69%+)']], def: '8'},
  phash: {thresholds: [[5,'Strict (92%+)'],[8,'Normal (87.5%+)'],[12,'Loose (81%+)'],[20,'Very loose (69%+)']], def: '8'}
};
function rebuildThresholds(){
  const a = ALGOS[$('#algo').value];
  const sel = $('#threshold');
  const cur = sel.value;
  sel.innerHTML = a.thresholds.map(([v,l]) => '<option value="' + v + '">' + l + '</option>').join('');
  sel.value = a.thresholds.some(([v]) => String(v) === cur) ? cur : a.def;
}
async function refreshGroups(){
  const r = await fetch('?action=groups&algo=' + $('#algo').value + '&threshold=' + $('#threshold').value + '&time_window=' + ($('#burst').checked ? 30 : 0));
  const j = await r.json();
  lastData = j;
  renderStorage(j.storage);
  render(j);
  return j;
}
function fmtEta(sec){
  if(!isFinite(sec) || sec < 0) return '';
  if(sec < 3) return 'Almost done…';
  const s = Math.round(sec);
  if(s < 60) return '~' + s + 's left';
  const m = Math.floor(s / 60), r = s % 60;
  return '~' + m + 'm ' + (r < 10 ? '0' : '') + r + 's left';
}
function setProgStage(stage, pct, etaText, detailText, splitPct){
  const prog = $('#prog'), bar = $('#bar'), split = $('#prog-split');
  prog.style.display = 'block';
  const p = Math.max(0, Math.min(100, pct));
  bar.style.width = p.toFixed(1) + '%';
  if(split && splitPct != null) split.style.left = Math.max(10, Math.min(90, splitPct)) + '%';
  const sUp = $('#ps-up'), sPr = $('#ps-proc'), sGr = $('#ps-grp');
  const setS = (el, state, label) => {
    el.className = 'pstep ' + state;
    el.textContent = (state === 'done' ? '✓ ' : (state === 'active' ? '● ' : '○ ')) + label;
  };
  if(stage === 'upload'){
    setS(sUp, 'active', '1. Uploading');
    setS(sPr, '', '2. Previews & Hashing');
    setS(sGr, '', '3. Grouping');
  } else if(stage === 'process'){
    setS(sUp, 'done', '1. Uploaded');
    setS(sPr, 'active', '2. Previews & Hashing');
    setS(sGr, '', '3. Grouping');
  } else if(stage === 'group'){
    setS(sUp, 'done', '1. Uploaded');
    setS(sPr, 'done', '2. Previews & Hashing');
    setS(sGr, 'active', '3. Grouping');
  } else if(stage === 'done'){
    setS(sUp, 'done', '1. Uploaded');
    setS(sPr, 'done', '2. Previews & Hashing');
    setS(sGr, 'done', '3. Grouped');
  }
  $('#progeta').textContent = Math.round(p) + '%' + (etaText ? ' · ' + etaText : '');
  $('#progtext').textContent = detailText || '';
}
async function handleFiles(list){
  if(!list.length) return;
  const incomingBytes = list.reduce((s, f) => s + (f.size || 0), 0);
  if(lastData && lastData.storage){
    const st = lastData.storage;
    const avail = Math.max(0, (st.app_limit || 0) - (st.dedup_bytes || 0));
    if(incomingBytes > avail){
      $('#status').textContent = '⚠ Warning: Selected files (' + fmt(incomingBytes) + ') exceed remaining TripKeepers storage budget (' + fmt(avail) + ' free). Empty trash or clear old uploads first.';
      renderStorage(st);
      $('#storage').classList.add('crit');
      return;
    }
  }
  queue.push(...list);
  if(uploading) return;
  uploading = true;
  const bar = $('#bar');
  bar.style.background = '#2563eb';
  try {
    const all = queue.splice(0, queue.length);
    const totalFiles = all.length;
    const totalBytes = all.reduce((s,f)=>s+f.size,0);
    // Estimate Stage 1 (Upload) vs Stage 2 (Previews & Hashing) time share dynamically
    // based on file sizes and HEIC vs JPG counts so the single 0->100% bar moves evenly.
    const heicCount = all.filter(f => /\.(heic|heif|hif)$/i.test(f.name)).length;
    const otherCount = totalFiles - heicCount;
    const estUploadSec = Math.max(1, (totalBytes / 1048576) / 2.5);
    let estProcSec = Math.max(1, heicCount * 1.15 + otherCount * 0.28);
    const uploadShare = Math.max(0.25, Math.min(0.85, estUploadSec / (estUploadSec + estProcSec)));
    const procShare = 0.98 - uploadShare; // leave final 2% for Grouping
    const splitPct = Math.round(uploadShare * 100);

    // Group files into chunks of up to 3 files (~5 MB cap per chunk) for smooth
    // file count updates and fast parallel throughput across 6 workers.
    const chunks = [];
    let cur = [], curBytes = 0;
    for(const f of all){
      if(cur.length >= 3 || (cur.length > 0 && curBytes + f.size > 5 * 1048576)){
        chunks.push({files: cur, bytes: curBytes});
        cur = []; curBytes = 0;
      }
      cur.push(f);
      curBytes += f.size;
    }
    if(cur.length) chunks.push({files: cur, bytes: curBytes});
    const loadedArr = new Array(chunks.length).fill(0);
    let doneCount = 0, totalAdded = 0;
    const failed = [], rejected = [];
    let next = 0;
    const t0 = performance.now();
    let emaSpeed = 0;
    const updateProg = () => {
      const done = loadedArr.reduce((a,b)=>a+b,0);
      const upFrac = totalBytes ? Math.min(1, done / totalBytes) : 1;
      const elapsed = Math.max(0.1, (performance.now() - t0) / 1000);
      const instSpeed = done / elapsed;
      emaSpeed = emaSpeed ? (emaSpeed * 0.75 + instSpeed * 0.25) : instSpeed;
      const remUploadSec = (elapsed >= 1.5 && emaSpeed > 1024) ? ((totalBytes - done) / emaSpeed) : (estUploadSec * (1 - upFrac));
      const totalEta = remUploadSec + estProcSec;
      const overallPct = upFrac * uploadShare * 100;
      setProgStage(
        'upload',
        overallPct,
        fmtEta(totalEta),
        'Uploading ' + doneCount + ' / ' + totalFiles + ' files — ' + fmt(done) + ' of ' + fmt(totalBytes) + ' (' + fmt(emaSpeed) + '/s)',
        splitPct
      );
    };
    setProgStage('upload', 0, fmtEta(estUploadSec + estProcSec), 'Starting upload of ' + totalFiles + ' files (' + fmt(totalBytes) + ')…', splitPct);
    async function worker(){
      while(next < chunks.length){
        const ci = next++;
        const ch = chunks[ci];
        let ok = false;
        for(let attempt = 0; attempt < 3 && !ok; attempt++){
          try {
            const j = await uploadBatch(ch.files, (loaded) => { loadedArr[ci] = Math.min(ch.bytes, loaded); updateProg(); });
            loadedArr[ci] = ch.bytes;
            doneCount += ch.files.length;
            totalAdded += j.added.length;
            j.rejected.forEach(x => rejected.push(x));
            updateProg();
            ok = true;
          } catch(err){
            loadedArr[ci] = 0;
            const msg = String(err && err.message || '');
            // Auto-refresh stale CSRF token once on 403 before giving up.
            if(/HTTP 403/.test(msg) && attempt === 0 && await refreshCsrf()){
              continue;
            }
            // Retry transient network/timeout/429/5xx errors only (never 400/403/413).
            const transient = !/HTTP 4\d\d/.test(msg) || /HTTP 429/.test(msg);
            if(transient && attempt < 2){
              await new Promise(r => setTimeout(r, (attempt + 1) * 1500));
              continue;
            }
            failed.push(...ch.files);
            doneCount += ch.files.length;
            updateProg();
            break;
          }
        }
      }
    }
    // 6 parallel batch workers saturate upload bandwidth without head-of-line blocking.
    await Promise.all([worker(), worker(), worker(), worker(), worker(), worker()]);
    if(failed.length){
      $('#status').textContent = failed.length + ' file(s) failed to upload — check your connection and drop them again to retry.';
    }
    rejected.forEach(x => { $('#status').textContent = 'Skipped ' + x.name + ': ' + x.reason; });

    // Stage 2: Previews & Hashing
    const procStart = performance.now();
    const prevTotal = lastData && lastData.files ? Object.keys(lastData.files).length : 0;
    setProgStage('process', uploadShare * 100, fmtEta(estProcSec), 'Building 1600px previews & hashing ' + totalAdded + ' photos…', splitPct);
    await processAll((done, tot) => {
      const batchDone = Math.max(0, done - prevTotal);
      const batchTot = Math.max(1, tot - prevTotal);
      const procFrac = Math.min(1, batchDone / batchTot);
      const pElapsed = Math.max(0.5, (performance.now() - procStart) / 1000);
      let etaSec = estProcSec * (1 - procFrac);
      let rateTxt = '';
      if(batchDone >= 2){
        const rate = batchDone / pElapsed;
        etaSec = (batchTot - batchDone) / rate;
        rateTxt = ' · ' + rate.toFixed(1) + ' photos/s';
      }
      const overallPct = (uploadShare + procFrac * procShare) * 100;
      setProgStage(
        'process',
        overallPct,
        fmtEta(etaSec),
        'Creating previews & scoring sharpness: ' + done + ' / ' + tot + ' photos' + rateTxt,
        splitPct
      );
    });

    // Stage 3: Grouping
    setProgStage('group', 98, 'Almost done…', 'Grouping near-duplicates…', splitPct);
    const j = await refreshGroups();
    bar.style.background = '#16a34a';
    setProgStage('done', 100, 'Complete', 'Finished ' + totalAdded + ' photos in ' + Math.max(1, Math.round((performance.now() - t0) / 1000)) + 's.', splitPct);
    $('#status').textContent = j.groups.length + ' duplicate group' + (j.groups.length===1?'':'s') + ', ' + j.singles + ' single' + (j.singles===1?'':'s') + ' — ' + Object.keys(j.files).length + ' images total.';
  } catch(err){
    bar.style.background = '#b91c1c';
    $('#progeta').textContent = 'Error';
    $('#progtext').textContent = 'Failed: ' + err.message;
    $('#status').textContent = 'Failed: ' + err.message + ' — ' + queue.length + ' file(s) still queued. Just drop them again to retry.';
  } finally {
    uploading = false;
    if(queue.length) handleFiles(queue.splice(0, queue.length)); // drain files dropped mid-upload
  }
}
let lastDeletedIds = [];
function updateBulkDeleteBtn(){
  const btn = $('#del-all-checked');
  if(!btn || !lastData) return;
  const checked = [...document.querySelectorAll('#results .pick:checked')];
  if(!checked.length){
    btn.style.display = 'none';
    return;
  }
  let bytes = 0;
  checked.forEach(c => {
    const f = lastData.files[c.dataset.id];
    if(f && f.size) bytes += f.size;
  });
  btn.style.display = 'inline-block';
  btn.textContent = 'Delete all checked (' + checked.length + ' · ' + fmt(bytes) + ')';
}
async function restoreFiles(ids){
  if(!ids || !ids.length) return;
  $('#status').textContent = 'Restoring ' + ids.length + ' image' + (ids.length===1?'':'s') + '…';
  try {
    await postJson('?action=restore', {files: ids});
    await processAll();
    await refreshGroups();
    $('#status').textContent = 'Restored ' + ids.length + ' image' + (ids.length===1?'':'s') + ' from trash.';
  } catch(err){
    $('#status').textContent = 'Restore failed: ' + err.message;
  }
}
function showUndoStatus(msg, ids){
  lastDeletedIds = ids || [];
  const st = $('#status');
  st.textContent = msg + ' ';
  if(lastDeletedIds.length){
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'link-btn';
    b.style.fontWeight = '600';
    b.textContent = 'Undo (' + lastDeletedIds.length + ')';
    b.addEventListener('click', () => restoreFiles(lastDeletedIds.splice(0, lastDeletedIds.length)));
    st.appendChild(b);
  }
}
async function openTrashModal(){
  const tdlg = $('#trashdlg');
  const listEl = $('#trash-list');
  const subEl = $('#trash-sub');
  listEl.innerHTML = '<p class="note">Loading trash…</p>';
  if(!tdlg.open) tdlg.showModal();
  const r = await fetch('?action=trash_list');
  const j = await r.json();
  renderStorage(j.storage);
  if(!j.items || !j.items.length){
    subEl.textContent = '0 files';
    listEl.innerHTML = '<p class="note">Trash is empty.</p>';
    $('#trash-restore-all').disabled = true;
    $('#trash-empty-all').disabled = true;
    return;
  }
  $('#trash-restore-all').disabled = false;
  $('#trash-empty-all').disabled = false;
  $('#trash-restore-all').onclick = async () => {
    tdlg.close();
    await restoreFiles(j.items.map(x => x.id));
  };
  $('#trash-empty-all').onclick = async () => {
    try {
      const j2 = await postJson('?action=empty_trash');
      renderStorage(j2.storage);
      tdlg.close();
      $('#status').textContent = 'Permanently emptied ' + j2.purged + ' file' + (j2.purged===1?'':'s') + ' from trash.';
    } catch(err){
      $('#status').textContent = 'Could not empty trash: ' + err.message;
    }
  };
  const totalBytes = j.items.reduce((s, x) => s + (x.size || 0), 0);
  subEl.textContent = j.items.length + ' file' + (j.items.length===1?'':'s') + ' · ' + fmt(totalBytes);
  listEl.innerHTML = j.items.map(it => {
    const preview = it.thumb
      ? '<img src="' + esc(it.thumb) + '" alt="' + esc(it.orig) + '" loading="lazy">'
      : (it.is_heic
          ? '<div class="noimg">HEIC</div>'
          : '<img src="trash/' + esc(it.id) + '" alt="' + esc(it.orig) + '" loading="lazy">');
    const dims = (it.w && it.h) ? (it.w + '×' + it.h + ' · ') : '';
    return '<div class="tcard">'
      + preview
      + '<div style="word-break:break-word;line-height:1.4"><strong>' + esc(it.orig) + '</strong><br><span class="note">' + dims + fmt(it.size) + '</span></div>'
      + '<button type="button" class="t-restore" data-id="' + esc(it.id) + '" style="margin-top:auto;padding:6px 10px;font-size:12px">Restore</button>'
      + '</div>';
  }).join('');
  listEl.querySelectorAll('.t-restore').forEach(btn => btn.addEventListener('click', async e => {
    const id = e.target.dataset.id;
    e.target.disabled = true;
    e.target.textContent = 'Restoring…';
    await restoreFiles([id]);
    if(tdlg.open) openTrashModal();
  }));
}
$('#trash-close').addEventListener('click', () => $('#trashdlg').close());

async function deleteFiles(ids){
  if(!ids.length) return false;
  // Preserve current checkbox states before updating in-place (no server regroup!).
  const checkedMap = {};
  document.querySelectorAll('#results .pick').forEach(c => { checkedMap[c.dataset.id] = c.checked; });
  // Soft delete: no popup — the cards fade out, then the files move to trash.
  const cards = ids.map(id => {
    const im = document.querySelector('.card img.pv[data-id="' + id + '"]');
    return im ? im.closest('.card') : null;
  }).filter(Boolean);
  cards.forEach(c => c.classList.add('deleting'));
  await new Promise(r => setTimeout(r, 300));
  let j;
  try {
    j = await postJson('?action=delete', {files: ids});
  } catch(err){
    cards.forEach(c => c.classList.remove('deleting'));
    $('#status').textContent = 'Delete failed: ' + err.message + ' — please reload if this persists.';
    return false;
  }
  const removed = new Set(Array.isArray(j.deleted) ? j.deleted : []);
  if(lastData && lastData.files){
    removed.forEach(id => { delete lastData.files[id]; delete checkedMap[id]; });
    // Freeze group structure: strip deleted IDs in place instead of re-clustering!
    // Bridge-photo deletions will never break or vanish a group you are reviewing.
    lastStable = lastStable.map(g => {
      const members = g.members.filter(m => !removed.has(m));
      if(!members.length) return null;
      const keeper = members.includes(g.keeper) ? g.keeper : members[0];
      const sharpest = members.includes(g.sharpest) ? g.sharpest : members[0];
      return {keeper, sharpest, members};
    }).filter(Boolean);
    lastSingles = lastSingles.filter(id => !removed.has(id));
    lastData.groups = lastStable;
    lastData.singles = lastSingles.length;
    if(j.storage) renderStorage(j.storage);
    render(lastData, true, checkedMap);
  }
  showUndoStatus('Moved ' + removed.size + ' image' + (removed.size === 1 ? '' : 's') + ' to trash — recoverable for 7 days.', [...removed]);
  return true;
}
function hammingHexJs(a, b){
  if(!a || !b || a.length < 16 || b.length < 16) return 64;
  let n = 0;
  for(let i = 0; i < 16; i++){
    let x = parseInt(a[i], 16) ^ parseInt(b[i], 16);
    while(x){ n += x & 1; x >>= 1; }
  }
  return n;
}
function histIntersectionJs(a, b){
  if(!a || !b || a.length < 64 || b.length < 64) return 0;
  let s = 0, ta = 0;
  for(let i = 0; i < 64; i++){ s += Math.min(a[i], b[i]); ta += a[i]; }
  return ta ? s / ta : 0;
}
function fmtTaken(ts){
  if(!ts || ts <= 0) return '';
  try {
    const d = new Date(ts * 1000);
    return d.toLocaleString(undefined, {month:'short', day:'numeric', hour:'2-digit', minute:'2-digit', second:'2-digit'});
  } catch(e){ return ''; }
}
function matchInfoJs(f, keeper, algo){
  if(!keeper || f === keeper) return null;
  if(f.md5 && keeper.md5 && f.md5 === keeper.md5){
    return {cls:'exact', text:'Exact copy'};
  }
  let pct = 0;
  if(algo === 'colour'){
    pct = Math.round(histIntersectionJs(f.colour, keeper.colour) * 100);
  } else {
    const key = algo === 'phash' ? 'phash' : 'dhash';
    const dist = hammingHexJs(f[key], keeper[key]);
    pct = Math.max(0, Math.round((64 - dist) / 64 * 100));
  }
  let dtTxt = '';
  if(f.taken > 0 && keeper.taken > 0){
    const dt = Math.abs(f.taken - keeper.taken);
    if(dt === 0) dtTxt = ' · same sec';
    else if(dt < 60) dtTxt = ' · ' + dt + 's apart';
    else if(dt < 3600) dtTxt = ' · ' + Math.round(dt/60) + 'm apart';
  }
  return {cls:'match', text: pct + '% match' + dtTxt};
}
function cardHtml(f, id, isKeeper, isSharpest, withCheckbox, keeperFile, algo, isChecked){
  // The image is NOT inside the checkbox label: clicking it opens the
  // preview instead of toggling the checkbox.
  let badges = '';
  if(isKeeper) badges += '<span class="badge">Suggested keeper</span>';
  if(isSharpest) badges += '<span class="badge sharp" title="Laplacian sharpness score: ' + (f.sharpness || '') + '">Sharpest</span>';
  if(!isKeeper && keeperFile){
    const m = matchInfoJs(f, keeperFile, algo);
    if(m) badges += '<span class="badge ' + m.cls + '">' + esc(m.text) + '</span>';
  }
  const takenStr = fmtTaken(f.taken);
  const checkedAttr = isChecked ? ' checked' : '';
  return '<div class="card' + (isKeeper ? ' keeper' : '') + '">'
    + '<img class="pv" data-id="' + esc(id) + '" src="thumbs/' + esc(id) + '.jpg" alt="' + esc(f.orig) + '" loading="lazy" decoding="async">'
    + (withCheckbox ? '<label class="pickline"><input type="checkbox" class="pick" data-id="' + esc(id) + '"' + checkedAttr + '> Delete</label>' : '')
    + '<div class="meta">' + esc(f.orig) + '<br>' + f.w + '×' + f.h + ' · ' + fmt(f.size)
    + (takenStr ? '<br><span style="color:#777">🕒 ' + esc(takenStr) + '</span>' : '')
    + (badges ? '<br>' + badges : '') + '</div>'
    + '<div class="row" style="margin:8px 0 0"><button class="del-one" data-id="' + esc(id) + '">Delete</button></div></div>';
}
function render(j, keepFrozen, checkedMap){
  const box = $('#results');
  const pCount = Object.keys(j.files).length;
  const pBadge = $('#tab-badge-photos');
  if(pBadge){ pBadge.textContent = pCount ? String(pCount) : ''; pBadge.style.display = pCount ? 'inline-block' : 'none'; }
  if(!pCount){ box.innerHTML = ''; lastStable = []; lastSingles = []; updateBulkDeleteBtn(); return; }
  if(!keepFrozen){
    const inGroup = {};
    j.groups.forEach(g => g.members.forEach(m => inGroup[m] = true));
    lastSingles = Object.keys(j.files).filter(id => !inGroup[id]);
    lastStable = stableGroups(j.groups);
  }
  let html = '';
  if(!lastStable.length){
    html += '<p>No near-duplicates found at this threshold. ' + lastSingles.length + ' singles. Try Loose, or upload more.</p>';
  } else {
    html += lastStable.map((g, gi) => {
      const keeperFile = j.files[g.keeper];
      const doneOne = g.members.length === 1;
      const cards = g.members.map(id => {
        const isK = id === g.keeper;
        const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : (!isK);
        return cardHtml(j.files[id], id, isK, !doneOne && id === g.sharpest, !doneOne, keeperFile, j.algo, chk);
      }).join('');
      const heading = doneOne
        ? 'Group ' + (gi+1) + ' — ✓ Done (1 keeper left)'
        : 'Group ' + (gi+1) + ' — ' + g.members.length + ' images';
      return '<div class="group" data-gi="' + gi + '"><h3>' + heading + '</h3>'
        + '<div class="grid">' + cards + '</div>'
        + (doneOne
          ? '<div class="row"><span class="note">All duplicates removed from this group. Click <strong>Regroup</strong> anytime to tidy up finished groups.</span></div>'
          : '<div class="row"><button class="del-group">Delete checked in this group</button>'
            + '<span class="note">Checked = delete. Keeper is unchecked by default. Or Delete on any single photo.</span></div>')
        + '</div>';
    }).join('');
  }
  if(lastSingles.length){
    html += '<div class="group" data-singles="1"><h3>Singles — ' + lastSingles.length + ' image' + (lastSingles.length === 1 ? '' : 's') + ' with no near-duplicate</h3>'
      + '<div class="grid">' + lastSingles.map(id => {
        const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : false;
        return cardHtml(j.files[id], id, false, false, true, null, j.algo, chk);
      }).join('') + '</div>'
      + '<div class="row"><button class="del-group">Delete checked singles</button>'
      + '<span class="note">Click any single photo to browse all singles in the lightbox (← →, Space to mark for delete, X to delete now).</span></div></div>';
  }
  box.innerHTML = html;
  updateBulkDeleteBtn();
  box.querySelectorAll('.pick').forEach(cb => cb.addEventListener('change', updateBulkDeleteBtn));
  box.querySelectorAll('.del-group').forEach(btn => btn.addEventListener('click', async e => {
    const grp = e.target.closest('.group');
    const ids = [...grp.querySelectorAll('.pick:checked')].map(c => c.dataset.id);
    await deleteFiles(ids);
  }));
  box.querySelectorAll('.del-one').forEach(btn => btn.addEventListener('click', async e => {
    await deleteFiles([e.target.dataset.id]);
  }));
}

// ---- Photo preview (lightbox) ----
const dlg = $('#viewer');
let vw = {list: [], idx: 0, gi: -1, compare: false}; // gi === -2 means Singles gallery
let savedScrollY = 0;
function lockScroll(){
  savedScrollY = window.scrollY;
  document.body.style.position = 'fixed';
  document.body.style.top = -savedScrollY + 'px';
  document.body.style.width = '100%';
}
function unlockScroll(){
  document.body.style.position = '';
  document.body.style.top = '';
  document.body.style.width = '';
  window.scrollTo(0, savedScrollY);
}
function getViewerSections(){
  // Every duplicate group + Singles (if non-empty) as browsable sections in order.
  const secs = lastStable.map((g, gi) => ({gi, list: g.members.slice()}));
  if(lastSingles.length) secs.push({gi: -2, list: lastSingles.slice()});
  return secs;
}
function openViewer(id){
  if(!lastData) return;
  const gi = lastStable.findIndex(g => g.members.includes(id));
  if(gi >= 0){
    vw = {list: lastStable[gi].members.slice(), idx: lastStable[gi].members.indexOf(id), gi, compare: vw.compare};
  } else if(lastSingles.includes(id)){
    vw = {list: lastSingles.slice(), idx: lastSingles.indexOf(id), gi: -2, compare: false};
  } else {
    vw = {list: [id], idx: 0, gi: -1, compare: false};
  }
  lockScroll();
  showViewer();
  dlg.showModal();
}
function closeViewer(){ if(dlg.open) dlg.close(); }
function isMarkedForDelete(id){
  const cb = document.querySelector('#results .pick[data-id="' + id + '"]');
  return cb ? cb.checked : false;
}
function stepGroup(d){
  const secs = getViewerSections();
  if(!secs.length) return;
  const curIdx = secs.findIndex(s => s.gi === vw.gi);
  const nextIdx = curIdx + d;
  if(nextIdx < 0 || nextIdx >= secs.length) return;
  const sec = secs[nextIdx];
  vw = {list: sec.list, idx: 0, gi: sec.gi, compare: sec.gi >= 0 ? vw.compare : false};
  showViewer();
}
const _preloadCache = new Set();
const _preloadInFlight = new Set();
function preloadUrl(url){
  if(!url || _preloadCache.has(url) || _preloadInFlight.has(url)) return;
  _preloadInFlight.add(url);
  const im = new Image();
  im.onload = () => { _preloadInFlight.delete(url); _preloadCache.add(url); };
  im.onerror = () => { _preloadInFlight.delete(url); };
  im.src = url;
}
function preloadNeighbors(){
  // Preload the entire active duplicate group (up to 12 photos) or adjacent singles (+1..+3, -1),
  // PLUS the first 2 photos of the next group so pressing ↓ (Next group) is also instant.
  if(vw.gi >= 0 && vw.list.length <= 12){
    vw.list.forEach(id => preloadUrl(displayUrl(id)));
  } else {
    const indices = [vw.idx + 1, vw.idx + 2, vw.idx + 3, vw.idx - 1];
    for(const i of indices){
      if(i >= 0 && i < vw.list.length) preloadUrl(displayUrl(vw.list[i]));
    }
    if(vw.gi >= 0 && lastStable[vw.gi]) preloadUrl(displayUrl(lastStable[vw.gi].keeper));
  }
  const secs = getViewerSections();
  const pos = secs.findIndex(s => s.gi === vw.gi);
  if(pos >= 0 && pos + 1 < secs.length){
    secs[pos + 1].list.slice(0, 2).forEach(id => preloadUrl(displayUrl(id)));
  }
  if(pos > 0){
    secs[pos - 1].list.slice(0, 1).forEach(id => preloadUrl(displayUrl(id)));
  }
}
let _vloadToken = 0;
function loadViewerImg(imgEl, id, altText){
  const target = displayUrl(id);
  const thumb = 'thumbs/' + id + '.jpg';
  imgEl.alt = altText;
  if(_preloadCache.has(target)){
    imgEl.src = target;
    return;
  }
  // Show cached thumbnail immediately so there is zero blank flash,
  // then swap cleanly to the 1600px preview once loaded.
  const tok = ++_vloadToken;
  imgEl.src = thumb;
  const hi = new Image();
  hi.onload = () => {
    _preloadCache.add(target);
    if(tok === _vloadToken) imgEl.src = target;
  };
  hi.src = target;
}
function showViewer(){
  const id = vw.list[vw.idx];
  const f = lastData.files[id];
  const img = $('#vimg');
  img.classList.remove('zoom');
  loadViewerImg(img, id, f.orig);
  preloadNeighbors();
  const isDupGroup = vw.gi >= 0 && lastStable[vw.gi];
  const isSingles = vw.gi === -2;
  const isKeeper = isDupGroup && id === lastStable[vw.gi].keeper;
  const isSharpest = isDupGroup && lastStable[vw.gi].members.length > 1 && id === lastStable[vw.gi].sharpest;
  const marked = isMarkedForDelete(id);
  const takenStr = fmtTaken(f.taken);
  let matchBadge = '';
  if(isDupGroup && !isKeeper){
    const kf = lastData.files[lastStable[vw.gi].keeper];
    const m = matchInfoJs(f, kf, lastData.algo);
    if(m) matchBadge = ' · <span class="badge ' + m.cls + '">' + esc(m.text) + '</span>';
  }
  const hasPick = !!document.querySelector('#results .pick[data-id="' + id + '"]');
  const statusBadge = hasPick
    ? (marked ? ' · <span class="badge del">Marked for delete</span>' : ' · <span class="badge">Keeping</span>')
    : '';
  const secs = getViewerSections();
  const secPos = secs.findIndex(s => s.gi === vw.gi);
  if(isDupGroup){
    $('#vcount').textContent = 'Group ' + (vw.gi+1) + ' of ' + lastStable.length + ' — photo ' + (vw.idx+1) + ' of ' + vw.list.length;
  } else if(isSingles){
    $('#vcount').textContent = 'Singles — photo ' + (vw.idx+1) + ' of ' + vw.list.length;
  } else {
    $('#vcount').textContent = 'Photo ' + (vw.idx+1) + ' of ' + vw.list.length;
  }
  const gp = $('#vgprev'), gn = $('#vgnext');
  if(gp) gp.disabled = secPos <= 0;
  if(gn) gn.disabled = secPos < 0 || secPos >= secs.length - 1;
  $('#vmeta').innerHTML = esc(f.orig) + ' · ' + f.w + '×' + f.h + ' · ' + fmt(f.size)
    + (takenStr ? ' · 🕒 ' + esc(takenStr) : '')
    + (isKeeper ? ' · <span class="badge">Suggested keeper</span>' : '')
    + (isSharpest ? ' · <span class="badge sharp" title="Laplacian sharpness score: ' + (f.sharpness || '') + '">Sharpest</span>' : '')
    + matchBadge + statusBadge;
  $('#vprev').disabled = vw.idx === 0;
  $('#vnext').disabled = vw.idx === vw.list.length - 1;
  $('#vkeeper').disabled = !isDupGroup || lastStable[vw.gi].members.length < 2;
  const tbtn = $('#vtoggle');
  if(tbtn){
    tbtn.disabled = !hasPick;
    tbtn.textContent = marked ? 'Keep this photo (Space)' : 'Mark for delete (Space)';
  }
  const cbtn = $('#vcompare');
  const cpane = $('#vcompare-pane');
  const mlabel = $('#vmain-label');
  const canCompare = isDupGroup && !isKeeper;
  if(cbtn){
    cbtn.disabled = !canCompare;
    cbtn.textContent = (vw.compare && canCompare) ? 'Hide keeper compare (C)' : 'Compare with keeper (C)';
  }
  if(vw.compare && canCompare){
    const kid = lastStable[vw.gi].keeper;
    const kf = lastData.files[kid];
    cpane.style.display = 'flex';
    mlabel.style.display = 'block';
    $('#vcompare-img').src = displayUrl(kid);
    $('#vcompare-label').textContent = 'Keeper: ' + kf.orig + ' (' + kf.w + '×' + kf.h + ')';
    mlabel.textContent = 'Current: ' + f.orig + ' (' + f.w + '×' + f.h + ')';
  } else {
    cpane.style.display = 'none';
    mlabel.style.display = 'none';
  }
  const dl = $('#vdl');
  dl.href = 'uploads/' + id;
  dl.setAttribute('download', f.orig);
  $('#vstrip').innerHTML = vw.list.map((m, i) =>
    '<button data-i="' + i + '" class="' + (i === vw.idx ? 'on ' : '') + (isMarkedForDelete(m) ? 'marked' : '') + '" aria-label="Photo ' + (i+1) + '">'
    + '<img src="thumbs/' + esc(m) + '.jpg" alt=""></button>').join('');
  const activeThumb = $('#vstrip button.on');
  if(activeThumb) activeThumb.scrollIntoView({block:'nearest', inline:'center'});
}
function toggleMarkCurrent(){
  const id = vw.list[vw.idx];
  const cb = document.querySelector('#results .pick[data-id="' + id + '"]');
  if(!cb) return;
  cb.checked = !cb.checked;
  updateBulkDeleteBtn();
  showViewer();
}
function toggleCompare(){
  if(vw.gi < 0) return;
  vw.compare = !vw.compare;
  showViewer();
}
function stepViewer(d){
  const n = Math.min(vw.list.length - 1, Math.max(0, vw.idx + d));
  if(n !== vw.idx){ vw.idx = n; showViewer(); }
}
function setKeeperCurrent(){
  if(vw.gi < 0 || !lastStable[vw.gi]) return;
  const id = vw.list[vw.idx];
  const checkedMap = {};
  document.querySelectorAll('#results .pick').forEach(c => { checkedMap[c.dataset.id] = c.checked; });
  lastStable[vw.gi].members.forEach(m => { checkedMap[m] = (m !== id); });
  lastStable[vw.gi].keeper = id;
  render(lastData, true, checkedMap);
  showViewer();
  $('#status').textContent = 'Keeper set to ' + lastData.files[id].orig + ' — the rest in this group are checked for delete.';
}
let viewerDeleting = false;
async function viewerDelete(){
  if(viewerDeleting) return;
  const id = vw.list[vw.idx];
  if(!id) return;
  viewerDeleting = true;
  const delBtn = $('#vdel');
  if(delBtn) delBtn.disabled = true;
  try {
    const oldGi = vw.gi;
    const oldList = vw.list.slice();
    if(!(await deleteFiles([id]))) return;
    if(!dlg.open) return;
    const still = oldList.filter(x => lastData.files[x]);
    if(oldGi === -2){
      if(lastSingles.length){
        vw = {list: lastSingles.slice(), idx: Math.min(vw.idx, lastSingles.length - 1), gi: -2, compare: false};
        showViewer();
      } else {
        const secs = getViewerSections();
        if(secs.length){ vw = {list: secs[secs.length - 1].list, idx: 0, gi: secs[secs.length - 1].gi, compare: false}; showViewer(); }
        else closeViewer();
      }
      return;
    }
    if(still.length){
      const gi = lastStable.findIndex(g => g.members.some(m => still.includes(m)));
      if(gi >= 0){
        vw = {list: lastStable[gi].members.slice(), idx: Math.min(vw.idx, lastStable[gi].members.length - 1), gi, compare: vw.compare};
        showViewer();
        return;
      }
    }
    // Entire group was deleted — advance to next section or close.
    const secs = getViewerSections();
    if(secs.length){
      const nextSec = secs[Math.min(oldGi, secs.length - 1)] || secs[0];
      vw = {list: nextSec.list, idx: 0, gi: nextSec.gi, compare: false};
      showViewer();
    } else {
      closeViewer();
    }
  } finally {
    viewerDeleting = false;
    if(delBtn) delBtn.disabled = false;
  }
}
dlg.addEventListener('close', unlockScroll);
dlg.addEventListener('click', e => { if(e.target === dlg) closeViewer(); });
$('#trashdlg').addEventListener('click', e => { if(e.target === $('#trashdlg')) $('#trashdlg').close(); });
$('#vclose').addEventListener('click', closeViewer);
$('#vgprev').addEventListener('click', () => stepGroup(-1));
$('#vgnext').addEventListener('click', () => stepGroup(1));
$('#vprev').addEventListener('click', () => stepViewer(-1));
$('#vnext').addEventListener('click', () => stepViewer(1));
$('#vkeeper').addEventListener('click', setKeeperCurrent);
$('#vtoggle').addEventListener('click', toggleMarkCurrent);
$('#vcompare').addEventListener('click', toggleCompare);
$('#vdel').addEventListener('click', viewerDelete);
$('#vimg').addEventListener('click', () => $('#vimg').classList.toggle('zoom'));
$('#vstrip').addEventListener('click', e => {
  const b = e.target.closest('button[data-i]');
  if(!b) return;
  vw.idx = +b.dataset.i;
  showViewer();
});
dlg.addEventListener('keydown', e => {
  if(e.key === 'ArrowLeft'){ e.preventDefault(); stepViewer(-1); }
  else if(e.key === 'ArrowRight'){ e.preventDefault(); stepViewer(1); }
  else if(e.key === 'ArrowUp' || e.key === '['){ e.preventDefault(); stepGroup(-1); }
  else if(e.key === 'ArrowDown' || e.key === ']'){ e.preventDefault(); stepGroup(1); }
  else if(e.key === 'k' || e.key === 'K'){ setKeeperCurrent(); }
  else if(e.key === ' '){ e.preventDefault(); toggleMarkCurrent(); }
  else if(e.key === 'c' || e.key === 'C'){ toggleCompare(); }
  else if(e.key === 'x' || e.key === 'X' || e.key === 'Delete'){ e.preventDefault(); viewerDelete(); }
  else if(e.key === 'z' || e.key === 'Z'){ $('#vimg').classList.toggle('zoom'); }
});
let touchX = 0, touchY = 0;
$('#vimgwrap').addEventListener('touchstart', e => { const t = e.touches[0]; touchX = t.clientX; touchY = t.clientY; }, {passive: true});
$('#vimgwrap').addEventListener('touchend', e => {
  const t = e.changedTouches[0];
  const dx = t.clientX - touchX, dy = t.clientY - touchY;
  if(Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) stepViewer(dx < 0 ? 1 : -1);
}, {passive: true});
// Click a photo in the grid to open the preview; hover starts preloading its 1600px preview.
$('#results').addEventListener('click', e => {
  const im = e.target.closest('img.pv');
  if(im) openViewer(im.dataset.id);
});
$('#results').addEventListener('pointerover', e => {
  const im = e.target.closest('img.pv');
  if(!im || !lastData) return;
  preloadUrl(displayUrl(im.dataset.id));
});

function switchTab(which){
  const isVid = which === 'videos';
  $('#tab-photos').style.display = isVid ? 'none' : 'block';
  $('#tab-videos').style.display = isVid ? 'block' : 'none';
  $('#tab-btn-photos').classList.toggle('active', !isVid);
  $('#tab-btn-videos').classList.toggle('active', isVid);
  $('#tab-btn-photos').setAttribute('aria-selected', String(!isVid));
  $('#tab-btn-videos').setAttribute('aria-selected', String(isVid));
  try { history.replaceState(null, '', isVid ? '#videos' : '#photos'); } catch(e){}
}
$('#tab-btn-photos').addEventListener('click', () => switchTab('photos'));
$('#tab-btn-videos').addEventListener('click', () => switchTab('videos'));
if(location.hash === '#videos') switchTab('videos');
window.TripKeepersApp = { switchTab, uploadPhotos: handleFiles };

function routeDroppedFiles(files){
  const imgs = files.filter(f => f.type.startsWith('image/') || /\.(heic|heif|hif)$/i.test(f.name));
  const vids = files.filter(f => f.type.startsWith('video/') || /\.(mp4|mov|m4v|webm|mkv|avi|3gp)$/i.test(f.name));
  if(vids.length && window.VideoDedup){
    window.VideoDedup.ingestFiles(vids);
    if(!imgs.length){ switchTab('videos'); return; }
  }
  if(imgs.length){
    handleFiles(imgs);
    if(vids.length) $('#status').textContent = 'Uploading ' + imgs.length + ' photo(s) to server · ' + vids.length + ' video(s) scanning locally in the Videos tab.';
  }
}

$('#drop').addEventListener('click', () => $('#picker').click());
$('#picker').addEventListener('change', e => { routeDroppedFiles([...e.target.files]); e.target.value = ''; });
['dragover','dragenter'].forEach(ev => $('#drop').addEventListener(ev, e => { e.preventDefault(); $('#drop').classList.add('over'); }));
['dragleave','drop'].forEach(ev => $('#drop').addEventListener(ev, e => { e.preventDefault(); $('#drop').classList.remove('over'); }));
$('#drop').addEventListener('drop', e => { e.preventDefault(); routeDroppedFiles([...e.dataTransfer.files]); });
$('#regroup').addEventListener('click', () => { resetGroupOrder(); refreshGroups(); });
$('#del-all-checked').addEventListener('click', async () => {
  const ids = [...document.querySelectorAll('#results .pick:checked')].map(c => c.dataset.id);
  await deleteFiles(ids);
});
$('#threshold').addEventListener('change', () => { resetGroupOrder(); refreshGroups(); });
$('#algo').addEventListener('change', () => { resetGroupOrder(); rebuildThresholds(); refreshGroups(); });
$('#burst').addEventListener('change', () => { resetGroupOrder(); refreshGroups(); });
$('#download').addEventListener('click', async () => {
  if(!lastData || !lastData.files || !Object.keys(lastData.files).length){
    $('#status').textContent = 'Nothing to download yet.';
    return;
  }
  const btn = $('#download');
  btn.disabled = true;
  $('#status').textContent = 'Building zip archive on server (fast uncompressed STORE mode)…';
  try {
    const r = await fetch('?action=download&mode=prepare');
    const j = await r.json();
    if(!r.ok || !j.url){
      $('#status').textContent = j.error || 'Could not build zip archive.';
      return;
    }
    const a = document.createElement('a');
    a.href = j.url;
    a.setAttribute('download', j.name || 'tripkeepers.zip');
    document.body.appendChild(a); a.click(); a.remove();
    $('#status').textContent = 'Download started (' + fmt(j.size) + ') — resumable static zip with full progress.';
  } catch(err){
    $('#status').textContent = 'Download failed: ' + err.message;
  } finally {
    btn.disabled = false;
  }
});
$('#clear').addEventListener('click', async () => {
  // Soft clear, no popup: the grid fades out, everything moves to trash.
  const box = $('#results');
  box.style.transition = 'opacity .3s ease';
  box.style.opacity = '0';
  await new Promise(r => setTimeout(r, 300));
  try {
    const j = await postJson('?action=clear');
    resetGroupOrder();
    await refreshGroups();
    box.style.opacity = '';
    showUndoStatus('Cleared — everything moved to trash, recoverable for 7 days.', j.deleted || []);
  } catch(err){
    box.style.opacity = '';
    $('#status').textContent = 'Clear failed: ' + err.message;
  }
});
rebuildThresholds();
processAll().then(refreshGroups);
</script>
<script src="video-dedup.js"></script>
</body>
</html>

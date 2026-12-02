<?php
/**
 * The Santana Team website backend: shared library.
 * Plain PHP 8.0+ with PDO SQLite. No framework, no Composer.
 */
declare(strict_types=1);

// Never show PHP errors to visitors (they can leak file paths); log them instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('expose_php', '0');
@header_remove('X-Powered-By');

const SITE_ROOT = __DIR__ . '/..';
const DATA_DIR  = __DIR__ . '/data';
const APP_VERSION = '1.0';

// ---------- database ----------
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0750, true);
    $file = DATA_DIR . '/' . db_name();
    $pdo = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
    migrate($pdo);
    return $pdo;
}

/** Random database file name, so the file cannot be guessed on servers that ignore .htaccess. */
function db_name(): string {
    $f = DATA_DIR . '/.dbname';
    if (is_file($f)) return trim((string)file_get_contents($f));
    $name = 'site-' . bin2hex(random_bytes(8)) . '.sqlite';
    file_put_contents($f, $name);
    return $name;
}

function migrate(PDO $pdo): void {
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, email TEXT UNIQUE NOT NULL, pass TEXT NOT NULL, created_at TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS leads (
        id INTEGER PRIMARY KEY, created_at TEXT NOT NULL, type TEXT, name TEXT, phone TEXT, email TEXT,
        address TEXT, message TEXT, language TEXT, page TEXT, ip TEXT, status TEXT NOT NULL DEFAULT 'new', notes TEXT DEFAULT '');
    CREATE INDEX IF NOT EXISTS leads_created ON leads(created_at);
    CREATE TABLE IF NOT EXISTS sales (
        id INTEGER PRIMARY KEY, status TEXT NOT NULL, price TEXT, spec TEXT, addr TEXT NOT NULL, city TEXT NOT NULL,
        zip TEXT, sold_date TEXT, side TEXT, sort_date TEXT, visible INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE IF NOT EXISTS hits (ip TEXT NOT NULL, kind TEXT NOT NULL, at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, at TEXT NOT NULL, ip TEXT, user TEXT, action TEXT NOT NULL, detail TEXT);
    CREATE INDEX IF NOT EXISTS hits_ip ON hits(ip, kind, at);
    ");
    $pdo->exec("CREATE TABLE IF NOT EXISTS team (id INTEGER PRIMARY KEY, name TEXT NOT NULL, role TEXT, phone TEXT, email TEXT, languages TEXT, bio TEXT, photo TEXT, featured INTEGER NOT NULL DEFAULT 0, sort INTEGER NOT NULL DEFAULT 10, visible INTEGER NOT NULL DEFAULT 1)");
    if ((int)$pdo->query('SELECT COUNT(*) FROM team')->fetchColumn() === 0 && is_file(__DIR__ . '/seed-team.php') && !$pdo->query("SELECT 1 FROM settings WHERE k='team_seeded'")->fetchColumn()) {
        $ins = $pdo->prepare('INSERT INTO team(name,role,phone,email,languages,bio,photo,featured,sort,visible) VALUES(?,?,?,?,?,?,?,?,?,?)');
        foreach ((array)(include __DIR__ . '/seed-team.php') as $m) $ins->execute([$m['name'], $m['role'], $m['phone'], $m['email'], $m['languages'], $m['bio'], $m['photo'], $m['featured'], $m['sort'], $m['visible']]);
        $pdo->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('team_seeded','1')");
    }
    // columns added in the security update
    $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('totp_secret', $cols, true)) $pdo->exec("ALTER TABLE users ADD COLUMN totp_secret TEXT DEFAULT ''");
    if (!in_array('totp_last', $cols, true)) $pdo->exec('ALTER TABLE users ADD COLUMN totp_last INTEGER DEFAULT 0');
    if (!in_array('backup_codes', $cols, true)) $pdo->exec("ALTER TABLE users ADD COLUMN backup_codes TEXT DEFAULT ''");
}

function setting(string $k, ?string $default = null): ?string {
    $st = db()->prepare('SELECT v FROM settings WHERE k=?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}
function set_setting(string $k, string $v): void {
    db()->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}

function is_installed(): bool {
    return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

// ---------- helpers ----------
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function now(): string { return gmdate('Y-m-d H:i:s'); }
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 64); }
function clean_line(?string $s, int $max = 200): string {
    $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$s) ?? '');
    return mb_substr($s, 0, $max);
}
function clean_text(?string $s, int $max = 4000): string {
    $s = str_replace(["\r\n", "\r"], "\n", (string)$s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}

/** Rate limiting: true if this IP has done $kind fewer than $max times in $window seconds. Records the attempt. */
function rate_ok(string $kind, int $max, int $window, bool $record = true): bool {
    $pdo = db();
    $pdo->prepare('DELETE FROM hits WHERE at < ?')->execute([time() - 86400]);
    $st = $pdo->prepare('SELECT COUNT(*) FROM hits WHERE ip=? AND kind=? AND at>?');
    $st->execute([client_ip(), $kind, time() - $window]);
    $ok = (int)$st->fetchColumn() < $max;
    if ($record) $pdo->prepare('INSERT INTO hits(ip,kind,at) VALUES(?,?,?)')->execute([client_ip(), $kind, time()]);
    return $ok;
}

// ---------- sessions, auth, CSRF ----------
function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('st_admin');
    $path = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'))), '/') . '/';
    session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    // sign out after 2 hours of inactivity, or 12 hours in total
    $idle = time() - ($_SESSION['seen'] ?? time());
    $age = time() - ($_SESSION['born'] ?? time());
    if (!empty($_SESSION['uid']) && ($idle > 7200 || $age > 43200)) { $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['born'] ??= time();
    $_SESSION['seen'] = time();
}
function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare('SELECT id,email,totp_secret FROM users WHERE id=?');
    $st->execute([$_SESSION['uid']]);
    return $st->fetch() ?: null;
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Security check failed. Go back, reload the page and try again.'); }
}

// ---------- email ----------
/** Send a plain-text email using SMTP if configured, otherwise PHP mail(). Returns '' on success or an error message. */
function send_mail(string $to, string $subject, string $body, ?string $replyTo = null): string {
    $from = setting('mail_from') ?: ('no-reply@' . preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $fromName = 'The Santana Team Website';
    $host = setting('smtp_host');
    if ($host) return smtp_send($host, (int)(setting('smtp_port') ?: 587), (string)setting('smtp_user'), dec((string)setting('smtp_pass')), (string)setting('smtp_secure', 'tls'), $from, $fromName, $to, $subject, $body, $replyTo);
    $headers = [
        'From: ' . mb_encode_mimeheader($fromName) . " <$from>",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = "Reply-To: $replyTo";
    return @mail($to, mb_encode_mimeheader($subject), $body, implode("\r\n", $headers)) ? '' : 'PHP mail() failed. Add SMTP details under Settings.';
}

function smtp_send(string $host, int $port, string $user, string $pass, string $secure, string $from, string $fromName, string $to, string $subject, string $body, ?string $replyTo): string {
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return "SMTP connection failed: $errstr";
    stream_set_timeout($fp, 15);
    $read = function () use ($fp): string { $out = ''; while (($line = fgets($fp, 515)) !== false) { $out .= $line; if (isset($line[3]) && $line[3] === ' ') break; } return $out; };
    $cmd = function (string $c, array $okCodes) use ($fp, $read): string { fwrite($fp, $c . "\r\n"); $r = $read(); return in_array((int)substr($r, 0, 3), $okCodes, true) ? '' : trim($r); };
    $r = $read(); if ((int)substr($r, 0, 3) !== 220) return 'SMTP: ' . trim($r);
    $ehlo = 'EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'localhost');
    if ($e = $cmd($ehlo, [250])) return "SMTP EHLO: $e";
    if ($secure === 'tls') {
        if ($e = $cmd('STARTTLS', [220])) return "SMTP STARTTLS: $e";
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) return 'SMTP: TLS handshake failed';
        if ($e = $cmd($ehlo, [250])) return "SMTP EHLO: $e";
    }
    if ($user !== '') {
        if ($e = $cmd('AUTH LOGIN', [334])) return "SMTP AUTH: $e";
        if ($e = $cmd(base64_encode($user), [334])) return "SMTP user: $e";
        if ($e = $cmd(base64_encode($pass), [235])) return 'SMTP login failed. Check the username and password.';
    }
    if ($e = $cmd("MAIL FROM:<$from>", [250])) return "SMTP MAIL FROM: $e";
    if ($e = $cmd("RCPT TO:<$to>", [250, 251])) return "SMTP RCPT TO: $e";
    if ($e = $cmd('DATA', [354])) return "SMTP DATA: $e";
    $hdr = 'Date: ' . date('r') . "\r\nFrom: " . mb_encode_mimeheader($fromName) . " <$from>\r\nTo: <$to>\r\nSubject: " . mb_encode_mimeheader($subject)
         . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
    if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $hdr .= "Reply-To: $replyTo\r\n";
    fwrite($fp, $hdr . "\r\n" . chunk_split(base64_encode($body)) . "\r\n.\r\n");
    $r = $read(); if ((int)substr($r, 0, 3) !== 250) return 'SMTP send: ' . trim($r);
    $cmd('QUIT', [221]);
    fclose($fp);
    return '';
}

// ---------- static page files ----------
/** All public HTML pages in the site root. */
function site_pages(): array {
    $out = [];
    foreach (glob(SITE_ROOT . '/*.html') ?: [] as $f) { $b = basename($f); if (preg_match('/^[a-z0-9-]+\.html$/', $b)) $out[] = $b; }
    sort($out);
    return $out;
}
function page_path(string $name): ?string {
    if (!preg_match('/^[a-z0-9-]+\.html$/', $name)) return null;
    $p = SITE_ROOT . '/' . $name;
    return is_file($p) ? $p : null;
}
/** Write a page atomically, keeping a backup of the previous version. */
function write_page(string $path, string $html): bool {
    $bk = DATA_DIR . '/backups';
    if (!is_dir($bk)) mkdir($bk, 0750, true);
    @copy($path, $bk . '/' . basename($path) . '.' . date('Ymd-His') . '.bak');
    // keep the 10 newest backups per page
    $old = glob($bk . '/' . basename($path) . '.*.bak') ?: [];
    rsort($old);
    foreach (array_slice($old, 10) as $o) @unlink($o);
    $tmp = $path . '.tmp' . bin2hex(random_bytes(3));
    if (file_put_contents($tmp, $html, LOCK_EX) === false) return false;
    return rename($tmp, $path);
}

/** Editable blocks marked <!--e:key-->...<!--/e:key--> in a page. */
function page_blocks(string $html): array {
    preg_match_all('/<!--e:([a-z0-9-]+)-->(.*?)<!--\/e:\1-->/s', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $x) if (!isset($out[$x[1]])) $out[$x[1]] = $x[2];
    return $out;
}
/** Allow only simple, safe formatting in edited blocks. */
function sanitize_block(string $s): string {
    $s = strip_tags($s, '<p><br><strong><b><em><i><a>');
    // drop every attribute except a safe href on links
    $s = preg_replace_callback('/<(\/?)(p|br|strong|b|em|i|a)\b([^>]*)>/i', function ($m) {
        if (strtolower($m[2]) === 'a' && $m[1] === '' && preg_match('/href\s*=\s*"([^"]*)"/i', $m[3], $hm)) {
            $href = $hm[1];
            if (!preg_match('#^(https?://|mailto:|tel:|/|[a-z0-9-]+\.html)#i', $href)) $href = '#';
            return '<a href="' . h($href) . '">';
        }
        return '<' . $m[1] . strtolower($m[2]) . '>';
    }, $s) ?? '';
    return trim(str_replace(['<!--', '-->'], '', $s));
}
function replace_block(string $html, string $key, string $content): string {
    $q = preg_quote($key, '/');
    return preg_replace_callback('/<!--e:' . $q . '-->.*?<!--\/e:' . $q . '-->/s', fn() => "<!--e:$key-->$content<!--/e:$key-->", $html) ?? $html;
}
function page_seo(string $html): array {
    preg_match('/<title>(.*?)<\/title>/s', $html, $t);
    preg_match('/<meta name="description" content="([^"]*)">/', $html, $d);
    return ['title' => html_entity_decode($t[1] ?? '', ENT_QUOTES, 'UTF-8'), 'description' => html_entity_decode($d[1] ?? '', ENT_QUOTES, 'UTF-8')];
}
function set_page_seo(string $html, string $title, string $desc): string {
    $t = h($title); $d = h($desc);
    $html = preg_replace('/<title>.*?<\/title>/s', '<title>' . str_replace('$', '\$', $t) . '</title>', $html, 1);
    $html = preg_replace('/<meta property="og:title" content="[^"]*">/', '<meta property="og:title" content="' . str_replace('$', '\$', $t) . '">', $html, 1);
    $html = preg_replace('/<meta name="description" content="[^"]*">/', '<meta name="description" content="' . str_replace('$', '\$', $d) . '">', $html, 1);
    return preg_replace('/<meta property="og:description" content="[^"]*">/', '<meta property="og:description" content="' . str_replace('$', '\$', $d) . '">', $html, 1);
}

// ---------- sales & listings ----------
function all_sales(bool $visibleOnly = false): array {
    $sql = 'SELECT * FROM sales' . ($visibleOnly ? ' WHERE visible=1' : '') . " ORDER BY CASE WHEN status='Sold' THEN 1 ELSE 0 END, sort_date DESC, id DESC";
    return db()->query($sql)->fetchAll();
}
function sale_rows_html(array $items): string {
    $rows = '';
    foreach ($items as $x) {
        $sold = $x['status'] === 'Sold';
        $st = $sold && $x['sold_date'] ? 'Sold ' . $x['sold_date'] : $x['status'];
        $side = $x['side'] ? ' · Represented ' . strtolower($x['side']) : '';
        $rows .= '<li class="sale"><span class="st' . ($sold ? '' : ' active') . '">' . h($st) . '</span>'
              . '<span class="ad"><b>' . h($x['addr']) . '</b>' . h($x['city']) . ', CA ' . h($x['zip']) . '</span>'
              . '<span class="sp">' . h($x['spec']) . h($side) . '</span><span class="pr">' . h($x['price']) . '</span></li>';
    }
    return '<ul class="ledger">' . $rows . '</ul>';
}
function sales_stats_html(): string {
    $s = trim((string)setting('sales_stats', ''));
    return $s === '' ? '' : '<p class="lead">' . h(rtrim($s, '.')) . '.</p>';
}
/** Rewrite every SALES region in every page. Returns number of pages changed. */
function publish_sales(): int {
    $sales = all_sales(true);
    $byCity = [];
    foreach ($sales as $s) $byCity[mb_strtolower($s['city'])][] = $s;
    $realtor = setting('realtor_url', 'https://www.realtor.com/realestateagents/56829b527e54f701001ff6e7');
    $changed = 0;
    foreach (site_pages() as $p) {
        $path = SITE_ROOT . '/' . $p;
        $html = (string)file_get_contents($path);
        if (strpos($html, '<!--SALES:') === false) continue;
        $new = preg_replace_callback('/<!--SALES:(all|city=([^>]*?))-->.*?<!--\/SALES-->/s', function ($m) use ($sales, $byCity, $realtor) {
            if ($m[1] === 'all') return '<!--SALES:all-->' . sales_stats_html() . sale_rows_html($sales) . '<!--/SALES-->';
            $city = $m[2];
            $list = $byCity[mb_strtolower($city)] ?? [];
            if (!$list) return "<!--SALES:city=$city--><!--/SALES-->";
            return "<!--SALES:city=$city--><section class=\"band\"><div class=\"wrap\"><div class=\"shead\"><p class=\"label\">Local track record</p>"
                 . '<a class="tlink" href="' . h($realtor) . '" rel="noopener">All sales on Realtor.com</a></div>'
                 . '<h2>Our recent sales in ' . h($city) . '</h2>' . sales_stats_html() . sale_rows_html($list) . '</div></section><!--/SALES-->';
        }, $html);
        if ($new !== null && $new !== $html) { write_page($path, $new); $changed++; }
    }
    return $changed;
}

// ---------- site-wide details (phone, email, license) ----------
/** Replace an old value with a new one in every public page and the site script. */
function replace_everywhere(array $pairs): int {
    $files = array_map(fn($p) => SITE_ROOT . '/' . $p, site_pages());
    $files[] = SITE_ROOT . '/js/site.js';
    $n = 0;
    foreach ($files as $f) {
        if (!is_file($f)) continue;
        $c = (string)file_get_contents($f);
        $new = strtr($c, array_filter($pairs, fn($v, $k) => $k !== '' && $k !== $v, ARRAY_FILTER_USE_BOTH));
        if ($new !== $c) { write_page($f, $new); $n++; }
    }
    return $n;
}
function phone_variants(string $display): array {
    $d = preg_replace('/\D/', '', $display);
    if (strlen($d) === 10) $d = '1' . $d;
    return ['display' => $display, 'tel' => '+' . $d, 'ld' => '+' . substr($d, 0, 1) . '-' . substr($d, 1, 3) . '-' . substr($d, 4, 3) . '-' . substr($d, 7)];
}

// ---------- photos ----------
const SITE_PHOTOS = [
    'front-door.jpg'     => 'Home page cover & some page headers',
    'interior.jpg'       => 'About page header, home page feature',
    'exterior.jpg'       => 'Buyer guide & listings headers',
    'courtyard-wide.jpg' => 'Seller guide header & closing banners (wide)',
    'og-image.jpg'       => 'Preview image when the site is shared (1200×630)',
    'areas/hacienda-heights.jpg' => 'Home page area card: Hacienda Heights',
    'areas/rowland-heights.jpg'  => 'Home page area card: Rowland Heights',
    'areas/walnut.jpg'           => 'Home page area card: Walnut',
    'areas/diamond-bar.jpg'      => 'Home page area card: Diamond Bar',
    'areas/west-covina.jpg'      => 'Home page area card: West Covina',
    'areas/covina.jpg'           => 'Home page area card: Covina',
    'areas/la-puente.jpg'        => 'Home page area card: La Puente',
    'areas/whittier.jpg'         => 'Home page area card: Whittier',
];
function save_photo(array $file, string $target): string {
    if (!isset(SITE_PHOTOS[$target])) return 'Unknown photo.';
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) return 'Upload failed. Try a smaller file (under 10 MB).';
    if ($file['size'] > 10 * 1024 * 1024) return 'That file is larger than 10 MB.';
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return 'Please upload a JPG, PNG or WebP image.';
    $dest = SITE_ROOT . '/img/' . $target;
    if (!function_exists('imagecreatetruecolor')) {
        if ($info[2] !== IMAGETYPE_JPEG) return 'This server cannot convert images. Please upload a JPG.';
        return move_uploaded_file($file['tmp_name'], $dest) ? '' : 'Could not save the photo.';
    }
    $src = match ($info[2]) { IMAGETYPE_PNG => imagecreatefrompng($file['tmp_name']), IMAGETYPE_WEBP => imagecreatefromwebp($file['tmp_name']), default => imagecreatefromjpeg($file['tmp_name']) };
    if (!$src) return 'Could not read that image.';
    [$w, $hgt] = [$info[0], $info[1]];
    $isArea = str_starts_with($target, 'areas/');
    if ($target === 'og-image.jpg') { $tw = 1200; $th = 630; }
    elseif ($isArea) { $tw = 800; $th = 600; }
    else { $max = $target === 'courtyard-wide.jpg' ? 2000 : 1600; $tw = min($max, $w); $th = (int)round($hgt * $tw / $w); }
    $dst = imagecreatetruecolor($tw, $th);
    // cover-crop when a fixed ratio is required
    $scale = max($tw / $w, $th / $hgt); $cw = (int)($tw / $scale); $ch = (int)($th / $scale);
    imagecopyresampled($dst, $src, 0, 0, (int)(($w - $cw) / 2), (int)(($hgt - $ch) / 2), $tw, $th, $cw, $ch);
    imagedestroy($src);
    $bk = DATA_DIR . '/backups'; if (!is_dir($bk)) mkdir($bk, 0750, true);
    @copy($dest, $bk . '/' . str_replace('/', '_', $target) . '.' . date('Ymd-His') . '.bak');
    $ok = imagejpeg($dst, $dest, 82);
    if ($isArea) { // area cards use 800 and 480 wide WebP versions
        $base = SITE_ROOT . '/img/' . substr($target, 0, -4);
        if ($ok && function_exists('imagewebp')) {
            imagewebp($dst, $base . '-800.webp', 78);
            $xs = imagecreatetruecolor(480, 360); imagecopyresampled($xs, $dst, 0, 0, 0, 0, 480, 360, 800, 600); imagewebp($xs, $base . '-480.webp', 72); imagedestroy($xs);
        } elseif ($ok) { @copy($dest, $base . '-800.webp'); @copy($dest, $base . '-480.webp'); }
        imagedestroy($dst);
        return $ok ? '' : 'Could not save the photo.';
    }
    $base = SITE_ROOT . '/img/' . substr($target, 0, -4);
    if ($ok && $target !== 'og-image.jpg' && function_exists('imagewebp')) {
        imagewebp($dst, $base . '.webp', 76);
        $sw = 640; $sh = (int)round($th * $sw / $tw); $sm = imagecreatetruecolor($sw, $sh);
        imagecopyresampled($sm, $dst, 0, 0, 0, 0, $sw, $sh, $tw, $th); imagewebp($sm, $base . '-640.webp', 74); imagedestroy($sm);
        $xw = 480; $xh = (int)round($th * $xw / $tw); $xs = imagecreatetruecolor($xw, $xh);
        imagecopyresampled($xs, $dst, 0, 0, 0, 0, $xw, $xh, $tw, $th); imagewebp($xs, $base . '-480.webp', 66); imagedestroy($xs);
    } elseif ($ok && $target !== 'og-image.jpg') { @copy($dest, $base . '.webp'); @copy($dest, $base . '-640.webp'); @copy($dest, $base . '-480.webp'); } // keep the fast versions in step with the new photo
    imagedestroy($dst);
    return $ok ? '' : 'Could not save the photo.';
}


// ---------- security hardening ----------
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
}
function is_local(): bool { return in_array(client_ip(), ['127.0.0.1', '::1'], true) && in_array(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0], ['localhost', '127.0.0.1'], true); }

/** The admin only works over an encrypted connection, so passwords can never be read in transit. */
function require_https(): void {
    if (is_https() || is_local()) return;
    $host = preg_replace('/[^a-z0-9.\-:]/i', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/admin/'), true, 301);
    exit;
}

function admin_security_headers(): void {
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store, max-age=0');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
}

/** Record security-relevant activity. */
function audit(string $action, string $detail = '', ?string $user = null): void {
    try {
        db()->prepare('INSERT INTO events(at,ip,user,action,detail) VALUES(?,?,?,?,?)')->execute([now(), client_ip(), $user ?? ($_SESSION['email'] ?? ''), $action, mb_substr($detail, 0, 500)]);
        db()->exec("DELETE FROM events WHERE id NOT IN (SELECT id FROM events ORDER BY id DESC LIMIT 2000)");
    } catch (Throwable $e) { error_log('audit failed: ' . $e->getMessage()); }
}

/** Site-wide brute-force lock: too many failed sign-ins from anywhere pauses all sign-ins briefly. */
function global_login_locked(): bool {
    $st = db()->prepare("SELECT COUNT(*) FROM hits WHERE kind='login' AND at>?");
    $st->execute([time() - 900]);
    return (int)$st->fetchColumn() >= 40;
}

// ---------- encryption for stored secrets (SMTP password, 2-step keys) ----------
function secret_key(): string {
    $f = __DIR__ . '/secret-key.php';
    if (!is_file($f)) {
        $k = base64_encode(random_bytes(32));
        file_put_contents($f, "<?php\n// Private encryption key. Never share or upload elsewhere.\nreturn '$k';\n", LOCK_EX);
        @chmod($f, 0640);
    }
    return base64_decode((string)(include $f));
}
function enc(string $plain): string {
    if ($plain === '') return '';
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}
function dec(string $stored): string {
    if ($stored === '' || !str_starts_with($stored, 'v1:')) return $stored;
    $raw = base64_decode(substr($stored, 3));
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? '' : $out;
}

// ---------- two-step sign-in (authenticator app, RFC 6238) ----------
function b32_encode(string $bin): string {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}
function b32_decode(string $s): string {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s))) as $c) $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}
function totp_at(string $secretB32, int $counter): string {
    $h = hash_hmac('sha1', pack('N*', 0, $counter), b32_decode($secretB32), true);
    $o = ord($h[19]) & 0xf;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}
/** Returns the matched time step, or 0. Accepts one step of clock drift; never accepts a step already used. */
function totp_check(string $secretB32, string $code, int $lastUsed): int {
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) return 0;
    $now = intdiv(time(), 30);
    foreach ([0, -1, 1] as $d) { $c = $now + $d; if ($c > $lastUsed && hash_equals(totp_at($secretB32, $c), $code)) return $c; }
    return 0;
}
function make_backup_codes(): array {
    $codes = [];
    for ($i = 0; $i < 8; $i++) $codes[] = strtoupper(bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(2)));
    return $codes;
}


// ---------- team ----------
function team_members(bool $visibleOnly = false): array {
    return db()->query('SELECT * FROM team' . ($visibleOnly ? ' WHERE visible=1' : '') . ' ORDER BY sort, id')->fetchAll();
}
function team_split(): array {
    $vis = team_members(true);
    $feat = null;
    foreach ($vis as $m) if ($m['featured']) { $feat = $m; break; }
    if (!$feat && $vis) $feat = $vis[0];
    $others = array_values(array_filter($vis, fn($m) => !$feat || $m['id'] !== $feat['id']));
    return [$feat, $others];
}
function tel_href(string $p): string { $d = preg_replace('/\D/', '', $p); if (strlen($d) === 10) $d = '1' . $d; return '+' . $d; }
function bio_html(string $bio): string {
    $out = '';
    foreach (preg_split('/\n\s*\n/', str_replace("\r", '', $bio)) as $para) if (trim($para) !== '') $out .= '<p>' . h(trim($para)) . '</p>';
    return $out;
}
function team_featured_html(?array $m): string {
    if (!$m) return '';
    $parts = explode(' ', trim($m['name']), 2); $first = $parts[0]; $last = $parts[1] ?? '';
    $broker = 'RE/MAX 2000 Realty';
    $years = (int)setting('team_years', '28');
    return '<article class="lead-agent"><div class="la-photo"><div class="la-frame"><img src="' . h($m['photo']) . '" alt="' . h($m['name']) . ', ' . h($m['role']) . '" width="480" height="480" loading="lazy"></div>'
        . '<div class="la-badge"><b>' . $years . '</b><span>years of experience</span></div></div>'
        . '<div class="la-body"><span class="eyebrow">Team lead</span><h2 class="la-name">' . h($first) . ($last !== '' ? ' <em>' . h($last) . '</em>' : '') . '</h2><p class="la-role">' . h($m['role']) . ' · ' . $broker . '</p>'
        . '<div class="la-bio">' . bio_html((string)$m['bio']) . '</div>'
        . '<dl class="la-meta">' . ($m['phone'] ? '<div><dt>Phone</dt><dd><a href="tel:' . h(tel_href($m['phone'])) . '">' . h($m['phone']) . '</a></dd></div>' : '')
        . ($m['email'] ? '<div><dt>Email</dt><dd><a href="mailto:' . h($m['email']) . '">' . h($m['email']) . '</a></dd></div>' : '')
        . ($m['languages'] ? '<div><dt>Languages</dt><dd>' . h($m['languages']) . '</dd></div>' : '') . '<div><dt>Rating</dt><dd>5.0 · 38 Zillow reviews</dd></div></dl>'
        . '<div class="btns">' . ($m['phone'] ? '<a class="btn fill gold" href="tel:' . h(tel_href($m['phone'])) . '">Call ' . h($first) . ' <span class="ar"></span></a>' : '')
        . ($m['email'] ? '<a class="btn light" href="mailto:' . h($m['email']) . '">Send an email</a>' : '') . '</div></div></article>';
}
function team_grid_html(array $members): string {
    if (!$members) return '';
    $cards = '';
    foreach ($members as $m) {
        $first = trim(explode("\n", str_replace("\r", '', (string)$m['bio']))[0]);
        $cards .= '<article class="tm"><div class="tm-photo">' . ($m['photo'] ? '<img src="' . h($m['photo']) . '" alt="' . h($m['name']) . '" width="400" height="400" loading="lazy">' : '') . '</div>'
            . '<div class="tm-body"><h3>' . h($m['name']) . '</h3><p class="tm-role">' . h($m['role']) . '</p>'
            . ($first !== '' ? '<p class="tm-bio">' . h(mb_substr($first, 0, 220)) . '</p>' : '')
            . '<p class="tm-links">' . ($m['phone'] ? '<a href="tel:' . h(tel_href($m['phone'])) . '">' . h($m['phone']) . '</a>' : '') . ($m['email'] ? '<a href="mailto:' . h($m['email']) . '">' . h($m['email']) . '</a>' : '') . '</p></div></article>';
    }
    return '<div class="tm-head"><span class="eyebrow">The team</span><h2>The people behind <em>every move.</em></h2></div><div class="team-grid">' . $cards . '</div>';
}
function team_herotag_html(?array $m): string {
    if (!$m) return '';
    return '<div class="h3d-tag"><img src="' . h($m['photo']) . '" alt="" width="52" height="52"><div><b>' . h($m['name']) . '</b><span>' . h(trim(explode('·', $m['role'])[0])) . ' · RE/MAX 2000 Realty</span></div></div>';
}
function team_homecard_html(?array $m): string {
    if (!$m) return '';
    return '<a class="agent-chip" href="about.html#team"><img src="' . h($m['photo']) . '" alt="" width="64" height="64" loading="lazy"><span><b>' . h($m['name']) . '</b><small>' . h($m['role']) . '</small></span><i aria-hidden="true">→</i></a>';
}
/** Rewrite every TEAM region in every page. Returns the number of pages changed. */
function publish_team(): int {
    [$feat, $others] = team_split();
    $parts = ['featured' => team_featured_html($feat), 'grid' => team_grid_html($others), 'herotag' => team_herotag_html($feat), 'homecard' => team_homecard_html($feat)];
    $n = 0;
    foreach (site_pages() as $p) {
        $path = SITE_ROOT . '/' . $p; $html = (string)file_get_contents($path);
        if (strpos($html, '<!--TEAM:') === false) continue;
        $new = preg_replace_callback('/<!--TEAM:([a-z]+)-->.*?<!--\/TEAM-->/s', fn($m) => '<!--TEAM:' . $m[1] . '-->' . ($parts[$m[1]] ?? '') . '<!--/TEAM-->', $html);
        if ($new !== null && $new !== $html) { write_page($path, $new); $n++; }
    }
    return $n;
}
/** Save a team photo as a square, face-friendly crop. Returns [path, error]. */
function save_team_photo(array $file, string $name): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return ['', ''];
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) return ['', 'Upload failed. Try a smaller file (under 10 MB).'];
    if ($file['size'] > 10 * 1024 * 1024) return ['', 'That photo is larger than 10 MB.'];
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return ['', 'Please upload a JPG, PNG or WebP photo.'];
    $dir = SITE_ROOT . '/img/team'; if (!is_dir($dir)) mkdir($dir, 0755, true);
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'member';
    $fname = $slug . '-' . bin2hex(random_bytes(3)) . '.jpg';
    if (!function_exists('imagecreatetruecolor')) {
        if ($info[2] !== IMAGETYPE_JPEG) return ['', 'This server cannot convert images. Please upload a JPG.'];
        return move_uploaded_file($file['tmp_name'], "$dir/$fname") ? ["img/team/$fname", ''] : ['', 'Could not save the photo.'];
    }
    $src = match ($info[2]) { IMAGETYPE_PNG => imagecreatefrompng($file['tmp_name']), IMAGETYPE_WEBP => imagecreatefromwebp($file['tmp_name']), default => imagecreatefromjpeg($file['tmp_name']) };
    if (!$src) return ['', 'Could not read that photo.'];
    [$w, $hh] = [$info[0], $info[1]];
    $side = min($w, $hh); $sx = (int)(($w - $side) / 2); $sy = $hh > $w ? (int)(($hh - $side) * 0.15) : 0; // keep faces in frame
    $out = min(900, $side);
    $dst = imagecreatetruecolor($out, $out);
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $out, $out, $side, $side);
    $ok = imagejpeg($dst, "$dir/$fname", 86);
    imagedestroy($src); imagedestroy($dst);
    return $ok ? ["img/team/$fname", ''] : ['', 'Could not save the photo.'];
}

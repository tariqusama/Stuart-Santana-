<?php
/** The Santana Team website admin. */
declare(strict_types=1);
require __DIR__ . '/lib.php';

require_https();
admin_security_headers();
start_session();

$p = preg_replace('/[^a-z-]/', '', (string)($_GET['p'] ?? 'dashboard'));
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($post) csrf_check();

function flash(string $msg, string $kind = 'ok'): void { $_SESSION['flash'][] = [$kind, $msg]; }
function go(string $to): void {
    if (str_starts_with($to, './')) $to = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'))), '/') . '/' . substr($to, 2);
    header('Location: ' . $to); exit;
}

// ---------- first-time setup ----------
if (!is_installed()) {
    $err = '';
    if ($post) {
        $code = getenv('SANTANA_INSTALL_CODE');
        if ($code === false && is_file(__DIR__ . '/install-code.php')) $code = include __DIR__ . '/install-code.php';
        $email = clean_line($_POST['email'] ?? '', 160);
        $pass = (string)($_POST['pass'] ?? '');
        if (!is_string($code) || $code === '') $err = 'Admin setup is disabled. Configure SANTANA_INSTALL_CODE on the server or add a private admin/install-code.php file.';
        elseif (!rate_ok('setup', 8, 900)) $err = 'Too many attempts. Wait 15 minutes.';
        elseif (!hash_equals(strtoupper($code), strtoupper(trim((string)($_POST['code'] ?? ''))))) $err = 'The install code is not correct.';
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Enter a valid email address.';
        elseif ($e = weak_password($pass, $email)) $err = $e;
        elseif ($pass !== ($_POST['pass2'] ?? '')) $err = 'The two passwords do not match.';
        else {
            db()->prepare('INSERT INTO users(email,pass,created_at) VALUES(?,?,?)')->execute([$email, password_hash($pass, PASSWORD_DEFAULT), now()]);
            // defaults and seed data
            $defaults = ['notify_email' => $email, 'phone' => '(626) 274-6590', 'email' => 'stusantana@gmail.com', 'dre' => '',
                         'realtor_url' => 'https://www.realtor.com/realestateagents/56829b527e54f701001ff6e7', 'smtp_secure' => 'tls', 'smtp_port' => '587'];
            foreach ($defaults as $k => $v) if (setting($k) === null) set_setting($k, $v);
            $seed = is_file(__DIR__ . '/seed-sales.php') ? (include __DIR__ . '/seed-sales.php') : null;
            if ($seed && (int)db()->query('SELECT COUNT(*) FROM sales')->fetchColumn() === 0) {
                set_setting('sales_stats', (string)($seed['stats'] ?? ''));
                $ins = db()->prepare('INSERT INTO sales(status,price,spec,addr,city,zip,sold_date,side,sort_date) VALUES(?,?,?,?,?,?,?,?,?)');
                foreach ($seed['sales'] ?? [] as $s) {
                    $sd = $s['date'] ? date('Y-m-d', strtotime($s['date']) ?: time()) : date('Y-m-d');
                    $ins->execute([$s['status'], $s['price'], $s['spec'], $s['addr'], $s['city'], $s['zip'], $s['date'], $s['side'], $sd]);
                }
            }
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)db()->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
            $_SESSION['email'] = $email;
            audit('Admin account created', '', $email);
            @unlink(__DIR__ . '/install-code.php'); // the install code can never be used again
            known_ip($_SESSION['uid']);
            flash('Your admin account is ready. Next, check Settings so new leads reach the right inbox.');
            go('./?p=settings');
        }
    }
    page_start('Set up', null);
    echo '<div class="auth"><h1>Set up your admin</h1><p>Create the login for the Santana Team website. You need the one-time install code configured privately on the server.</p>';
    if ($err) echo '<p class="msg err">' . h($err) . '</p>';
    echo '<form method="post">' . csrf_field()
       . field('Install code', '<input name="code" required autocomplete="off" placeholder="XXXX-XXXX-XXXX-XXXX">')
       . field('Your email', '<input name="email" type="email" required autocomplete="username" value="' . h($_POST['email'] ?? '') . '">')
       . field('Password (12+ characters)', '<input name="pass" type="password" required minlength="12" autocomplete="new-password">', 'Use a long passphrase you do not use anywhere else.')
       . field('Repeat password', '<input name="pass2" type="password" required minlength="12" autocomplete="new-password">')
       . '<button class="btn">Create admin account</button></form></div>';
    page_end(); exit;
}

// ---------- login / logout ----------
if ($p === 'logout') { if ($post) { audit('Signed out'); $_SESSION = []; session_regenerate_id(true); } go('./'); }
$user = current_user();
if (!$user) {
    $err = '';
    $pending = (int)($_SESSION['pending_uid'] ?? 0);
    if ($pending && time() - (int)($_SESSION['pending_at'] ?? 0) > 300) { unset($_SESSION['pending_uid']); $pending = 0; $err = 'That took too long. Please sign in again.'; }
    if ($post && $pending && isset($_POST['code'])) {
        // second step: authenticator code or backup code
        $st = db()->prepare('SELECT * FROM users WHERE id=?'); $st->execute([$pending]); $u = $st->fetch();
        if (!$u || !rate_ok('totp', 5, 900, false)) { $err = 'Too many wrong codes. Wait 15 minutes and sign in again.'; unset($_SESSION['pending_uid']); $pending = 0; }
        else {
            $code = trim((string)$_POST['code']);
            $step = totp_check(dec((string)$u['totp_secret']), $code, (int)$u['totp_last']);
            $usedBackup = false;
            if (!$step) {
                $codes = json_decode((string)$u['backup_codes'], true) ?: [];
                foreach ($codes as $i => $hash) if (password_verify(strtoupper(str_replace(' ', '', $code)), $hash)) { unset($codes[$i]); $usedBackup = true; db()->prepare('UPDATE users SET backup_codes=? WHERE id=?')->execute([json_encode(array_values($codes)), $u['id']]); break; }
            }
            if ($step || $usedBackup) {
                if ($step) db()->prepare('UPDATE users SET totp_last=? WHERE id=?')->execute([$step, $u['id']]);
                finish_login($u, $usedBackup ? 'with a backup code' : 'with password and authenticator code');
            }
            rate_ok('totp', 5, 900, true);
            audit('Wrong 2-step code', '', $u['email']);
            $err = 'That code is not correct. Try the newest code in your authenticator app.';
        }
    } elseif ($post && !$pending) {
        $email = clean_line($_POST['email'] ?? '', 160);
        if (!rate_ok('login', 6, 900, false)) $err = 'Too many failed attempts. Please wait 15 minutes.';
        elseif (global_login_locked()) $err = 'Sign-in is paused for a few minutes because of unusual activity. Please try again shortly.';
        else {
            $st = db()->prepare('SELECT * FROM users WHERE email=?');
            $st->execute([$email]);
            $u = $st->fetch();
            // always run a hash check so response time does not reveal whether an email exists
            $ok = password_verify((string)($_POST['pass'] ?? ''), $u['pass'] ?? '$2y$10$78Bv/CBjTbFTc7PcUE6g0.h5C3aw.In9mRXzhCxsdI7UGCLWoG/Fy');
            if ($u && $ok) {
                if (password_needs_rehash($u['pass'], PASSWORD_DEFAULT)) db()->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash((string)$_POST['pass'], PASSWORD_DEFAULT), $u['id']]);
                if (!empty($u['totp_secret'])) { session_regenerate_id(true); $_SESSION['pending_uid'] = (int)$u['id']; $_SESSION['pending_at'] = time(); go('./'); }
                finish_login($u, 'with password');
            }
            rate_ok('login', 6, 900, true);
            audit('Failed sign-in', 'Email tried: ' . $email, '');
            $err = 'Email or password is not correct.';
        }
    }
    page_start('Sign in', null);
    if ($pending) {
        echo '<div class="auth"><h1>Two-step sign-in</h1><p>Enter the 6-digit code from your authenticator app, or one of your backup codes.</p>';
        if ($err) echo '<p class="msg err">' . h($err) . '</p>';
        echo '<form method="post">' . csrf_field() . field('Code', '<input name="code" required autocomplete="one-time-code" inputmode="numeric" autofocus maxlength="12">')
           . '<button class="btn">Verify</button></form><form method="post" action="./?p=logout" class="sub">' . csrf_field() . '<button class="linkbtn">Cancel</button></form></div>';
    } else {
        echo '<div class="auth"><h1>Sign in</h1>';
        if ($err) echo '<p class="msg err">' . h($err) . '</p>';
        echo '<form method="post">' . csrf_field()
           . field('Email', '<input name="email" type="email" required autocomplete="username" autofocus>')
           . field('Password', '<input name="pass" type="password" required autocomplete="current-password">')
           . '<button class="btn">Sign in</button></form></div>';
    }
    page_end(); exit;
}
$needs2fa = empty($user['totp_secret']);

// ---------- routes ----------
switch ($p) {

case 'dashboard':
    $new = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status='new'")->fetchColumn();
    $week = (int)db()->query("SELECT COUNT(*) FROM leads WHERE created_at >= datetime('now','-7 days')")->fetchColumn();
    $total = (int)db()->query('SELECT COUNT(*) FROM leads')->fetchColumn();
    $sales = (int)db()->query('SELECT COUNT(*) FROM sales WHERE visible=1')->fetchColumn();
    page_start('Dashboard', 'dashboard');
    echo '<h1>Welcome back</h1><div class="kpis">'
       . kpi((string)$new, 'New leads', './?p=leads&status=new') . kpi((string)$week, 'Leads this week', './?p=leads')
       . kpi((string)$total, 'All leads', './?p=leads') . kpi((string)$sales, 'Sales & listings on site', './?p=sales') . '</div>';
    if ($e = setting('last_mail_error')) echo '<p class="msg err">Last email notification failed: ' . h($e) . ' <a href="./?p=settings">Check email settings</a></p>';
    if (!empty($needs2fa)) echo '<p class="msg warn"><b>Protect your account:</b> turn on two-step sign-in under <a href="./?p=settings#two-step">Settings</a>. Even if someone learns your password, they cannot sign in without your phone.</p>';
    if (!setting('dre')) echo '<p class="msg warn">Add Stuart\'s California DRE license number under <a href="./?p=settings">Settings</a>. It is required on real estate advertising.</p>';
    echo '<h2>Latest leads</h2>';
    leads_table(db()->query('SELECT * FROM leads ORDER BY id DESC LIMIT 8')->fetchAll());
    page_end(); break;

case 'leads':
    $status = in_array($_GET['status'] ?? '', ['new', 'contacted', 'won', 'lost'], true) ? $_GET['status'] : '';
    $q = clean_line($_GET['q'] ?? '', 100);
    $where = []; $args = [];
    if ($status) { $where[] = 'status=?'; $args[] = $status; }
    if ($q !== '') { $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ? OR address LIKE ? OR message LIKE ?)'; array_push($args, ...array_fill(0, 5, "%$q%")); }
    $sql = 'SELECT * FROM leads' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 500';
    if (($_GET['export'] ?? '') === 'csv') {
        audit('Exported leads to CSV');
        $st = db()->prepare($sql); $st->execute($args);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="santana-leads-' . date('Y-m-d') . '.csv"');
        $o = fopen('php://output', 'w');
        fputcsv($o, ['ID', 'Received (UTC)', 'Type', 'Name', 'Phone', 'Email', 'Property', 'Message', 'Language', 'Page', 'Status', 'Notes']);
        foreach ($st as $r) fputcsv($o, array_map(fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v,
            [$r['id'], $r['created_at'], $r['type'], $r['name'], $r['phone'], $r['email'], $r['address'], $r['message'], $r['language'], $r['page'], $r['status'], $r['notes']]));
        exit;
    }
    $st = db()->prepare($sql); $st->execute($args);
    page_start('Leads', 'leads');
    echo '<div class="bar"><h1>Leads</h1><a class="btn ghost" href="./?p=leads&export=csv&status=' . h($status) . '&q=' . urlencode($q) . '">Export CSV</a></div>';
    echo '<form class="filters" method="get"><input type="hidden" name="p" value="leads"><input name="q" placeholder="Search name, email, phone, address…" value="' . h($q) . '">'
       . '<select name="status"><option value="">All statuses</option>';
    foreach (['new' => 'New', 'contacted' => 'Contacted', 'won' => 'Won', 'lost' => 'Lost'] as $k => $v) echo '<option value="' . $k . '"' . ($status === $k ? ' selected' : '') . ">$v</option>";
    echo '</select><button class="btn">Filter</button></form>';
    leads_table($st->fetchAll());
    page_end(); break;

case 'lead':
    $id = (int)($_GET['id'] ?? 0);
    $st = db()->prepare('SELECT * FROM leads WHERE id=?'); $st->execute([$id]); $l = $st->fetch();
    if (!$l) go('./?p=leads');
    if ($post) {
        if (isset($_POST['delete'])) { db()->prepare('DELETE FROM leads WHERE id=?')->execute([$id]); audit('Deleted lead', "#$id " . $l['name']); flash('Lead deleted.'); go('./?p=leads'); }
        $s = in_array($_POST['status'] ?? '', ['new', 'contacted', 'won', 'lost'], true) ? $_POST['status'] : 'new';
        db()->prepare('UPDATE leads SET status=?, notes=? WHERE id=?')->execute([$s, clean_text($_POST['notes'] ?? '', 8000), $id]);
        flash('Lead updated.'); go('./?p=lead&id=' . $id);
    }
    page_start('Lead #' . $id, 'leads');
    echo '<p><a href="./?p=leads">← All leads</a></p><h1>' . h($l['name']) . '</h1><div class="cols"><div class="card"><dl class="dl">';
    foreach (['Received' => $l['created_at'] . ' UTC', 'Type' => type_label($l['type']), 'Phone' => $l['phone'], 'Email' => $l['email'], 'Property' => $l['address'], 'Language' => $l['language'], 'Sent from page' => $l['page']] as $k => $v)
        if ($v !== '' && $v !== null) echo '<dt>' . h($k) . '</dt><dd>' . ($k === 'Phone' ? '<a href="tel:' . h(preg_replace('/[^\d+]/', '', $v)) . '">' . h($v) . '</a>' : ($k === 'Email' ? '<a href="mailto:' . h($v) . '">' . h($v) . '</a>' : h($v))) . '</dd>';
    echo '</dl>' . ($l['message'] !== '' ? '<h3>Message</h3><p class="pre">' . h($l['message']) . '</p>' : '') . '</div>';
    echo '<form class="card" method="post">' . csrf_field() . '<h3>Follow-up</h3>' . field('Status', status_select($l['status']))
       . field('Private notes', '<textarea name="notes" rows="8">' . h($l['notes']) . '</textarea>')
       . '<button class="btn">Save</button> <button class="btn danger" name="delete" value="1" data-confirm="Delete this lead permanently?">Delete lead</button></form></div>';
    page_end(); break;

case 'sales':
    if ($post) {
        if (isset($_POST['delete'])) { db()->prepare('DELETE FROM sales WHERE id=?')->execute([(int)$_POST['delete']]); audit('Removed sale', '#' . (int)$_POST['delete']); $n = publish_sales(); flash("Removed. The website was updated ($n pages)."); go('./?p=sales'); }
        if (isset($_POST['stats'])) { set_setting('sales_stats', clean_line($_POST['stats'], 300)); $n = publish_sales(); flash("Summary saved. The website was updated ($n pages)."); go('./?p=sales'); }
    }
    page_start('Sales & listings', 'sales');
    echo '<div class="bar"><h1>Sales &amp; listings</h1><a class="btn" href="./?p=sale">Add a sale or listing</a></div>'
       . '<p class="hint">These appear in the "Recent listings &amp; sales" section on the home and listings pages, and on the page for each city. Changes go live as soon as you save.</p>';
    $rows = all_sales();
    if (!$rows) echo '<p class="empty">No sales yet. Add the first one.</p>';
    else {
        echo '<table class="tbl"><thead><tr><th>Status</th><th>Address</th><th>Details</th><th class="r">Price</th><th>On site</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) echo '<tr><td>' . h($r['status'] === 'Sold' ? 'Sold ' . $r['sold_date'] : $r['status']) . '</td><td><b>' . h($r['addr']) . '</b><br><small>' . h($r['city']) . ', CA ' . h($r['zip']) . '</small></td><td><small>' . h($r['spec']) . ($r['side'] ? ' · ' . h($r['side']) : '') . '</small></td><td class="r">' . h($r['price']) . '</td><td>' . ($r['visible'] ? 'Shown' : '<span class="muted">Hidden</span>') . '</td>'
            . '<td class="r nowrap"><a class="btn sm ghost" href="./?p=sale&id=' . $r['id'] . '">Edit</a> <form method="post" class="inline">' . csrf_field() . '<button class="btn sm danger" name="delete" value="' . $r['id'] . '" data-confirm="Remove this from the website?">Remove</button></form></td></tr>';
        echo '</tbody></table>';
    }
    echo '<form class="card narrow" method="post">' . csrf_field() . '<h3>Summary line</h3>'
       . field('Shown above the list', '<input name="stats" value="' . h(setting('sales_stats', '')) . '" maxlength="300">', 'For example: 24 transactions in the last 24 months: 1 active listing, 12 buyers and 11 sellers represented. Leave empty to hide it.')
       . '<button class="btn">Save summary</button></form>';
    page_end(); break;

case 'sale':
    $id = (int)($_GET['id'] ?? 0);
    $r = ['status' => 'Sold', 'price' => '', 'spec' => '', 'addr' => '', 'city' => '', 'zip' => '', 'sold_date' => '', 'side' => '', 'sort_date' => date('Y-m-d'), 'visible' => 1];
    if ($id) { $st = db()->prepare('SELECT * FROM sales WHERE id=?'); $st->execute([$id]); $r = $st->fetch() ?: go('./?p=sales'); }
    $err = '';
    if ($post) {
        $d = [
            'status' => in_array($_POST['status'] ?? '', ['Sold', 'For sale', 'Pending'], true) ? $_POST['status'] : 'Sold',
            'price' => clean_line($_POST['price'] ?? '', 30), 'addr' => clean_line($_POST['addr'] ?? '', 120), 'city' => clean_line($_POST['city'] ?? '', 60),
            'zip' => clean_line($_POST['zip'] ?? '', 10), 'side' => in_array($_POST['side'] ?? '', ['Buyer', 'Seller', 'Buyer and seller'], true) ? $_POST['side'] : '',
            'visible' => isset($_POST['visible']) ? 1 : 0,
        ];
        $beds = clean_line($_POST['beds'] ?? '', 5); $baths = clean_line($_POST['baths'] ?? '', 5); $sqft = clean_line($_POST['sqft'] ?? '', 12); $other = clean_line($_POST['other'] ?? '', 60);
        $d['spec'] = $other !== '' ? $other : implode(' · ', array_filter([$beds !== '' ? "$beds bd" : '', $baths !== '' ? "$baths ba" : '', $sqft !== '' ? number_format((int)preg_replace('/\D/', '', $sqft)) . ' sq ft' : '']));
        $date = (string)($_POST['date'] ?? '');
        $ts = $date !== '' ? strtotime($date) : false;
        $d['sold_date'] = ($d['status'] === 'Sold' && $ts) ? date('M j, Y', $ts) : '';
        $d['sort_date'] = $ts ? date('Y-m-d', $ts) : date('Y-m-d');
        if (preg_match('/^\d[\d,]*$/', $d['price'])) $d['price'] = '$' . number_format((int)str_replace(',', '', $d['price']));
        if ($d['addr'] === '' || $d['city'] === '') $err = 'Address and city are required.';
        else {
            if ($id) db()->prepare('UPDATE sales SET status=?,price=?,spec=?,addr=?,city=?,zip=?,sold_date=?,side=?,sort_date=?,visible=? WHERE id=?')->execute([...array_values(array_intersect_key($d, array_flip(['status', 'price', 'spec', 'addr', 'city', 'zip', 'sold_date', 'side', 'sort_date', 'visible']))), $id]);
            else db()->prepare('INSERT INTO sales(status,price,spec,addr,city,zip,sold_date,side,sort_date,visible) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$d['status'], $d['price'], $d['spec'], $d['addr'], $d['city'], $d['zip'], $d['sold_date'], $d['side'], $d['sort_date'], $d['visible']]);
            audit($id ? 'Edited sale' : 'Added sale', $d['addr'] . ', ' . $d['city']);
            $n = publish_sales();
            $cityPage = 'real-estate-agent-' . trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($d['city'])), '-') . '.html';
            flash("Saved. The website was updated ($n pages)." . (page_path($cityPage) ? '' : ' Note: there is no city page for ' . $d['city'] . ', so it shows on the home and listings pages only.'));
            go('./?p=sales');
        }
        $r = array_merge($r, $d);
    }
    preg_match('/(\d+) bd/', (string)$r['spec'], $bd); preg_match('/([\d.]+) ba/', (string)$r['spec'], $ba); preg_match('/([\d,]+) sq ft/', (string)$r['spec'], $sf);
    $isStd = $r['spec'] === '' || ($bd || $ba || $sf);
    page_start($id ? 'Edit sale' : 'Add sale', 'sales');
    echo '<p><a href="./?p=sales">← Sales &amp; listings</a></p><h1>' . ($id ? 'Edit' : 'Add') . ' a sale or listing</h1>';
    if ($err) echo '<p class="msg err">' . h($err) . '</p>';
    $opt = fn($name, $vals, $cur) => '<select name="' . $name . '">' . implode('', array_map(fn($v, $l) => '<option value="' . h($v) . '"' . ($cur === $v ? ' selected' : '') . '>' . h($l) . '</option>', array_keys($vals), $vals)) . '</select>';
    echo '<form class="card narrow" method="post">' . csrf_field() . '<div class="g2">'
       . field('Status', $opt('status', ['Sold' => 'Sold', 'For sale' => 'For sale (active)', 'Pending' => 'Pending'], $r['status']))
       . field('Date (sold or listed)', '<input type="date" name="date" value="' . h($r['sort_date']) . '">')
       . field('Street address', '<input name="addr" required value="' . h($r['addr']) . '" placeholder="228 E Hurst St">')
       . field('Price', '<input name="price" value="' . h($r['price']) . '" placeholder="770000">')
       . field('City', '<input name="city" required value="' . h($r['city']) . '" placeholder="Covina" list="cities">')
       . field('ZIP', '<input name="zip" value="' . h($r['zip']) . '" inputmode="numeric" maxlength="10">')
       . field('Beds', '<input name="beds" inputmode="numeric" value="' . h($bd[1] ?? '') . '">')
       . field('Baths', '<input name="baths" inputmode="decimal" value="' . h($ba[1] ?? '') . '">')
       . field('Square feet', '<input name="sqft" inputmode="numeric" value="' . h($sf[1] ?? '') . '">')
       . field('Or a custom description', '<input name="other" value="' . h($isStd ? '' : $r['spec']) . '" placeholder="40-acre lot">', 'Use this for land or commercial; it replaces beds, baths and square feet.')
       . field('Stuart represented', $opt('side', ['' => 'Not shown', 'Buyer' => 'The buyer', 'Seller' => 'The seller', 'Buyer and seller' => 'Both sides'], $r['side']))
       . '<label class="check"><input type="checkbox" name="visible"' . ($r['visible'] ? ' checked' : '') . '> Show on the website</label></div>'
       . '<datalist id="cities">' . implode('', array_map(fn($p) => '<option value="' . h(ucwords(str_replace('-', ' ', substr($p, 18, -5)))) . '">', array_filter(site_pages(), fn($p) => str_starts_with($p, 'real-estate-agent-')))) . '</datalist>'
       . '<button class="btn">Save and update website</button></form>';
    page_end(); break;

case 'content':
    $pages = site_pages();
    $page = (string)($_GET['page'] ?? '');
    $path = $page ? page_path($page) : null;
    if ($path && $post) {
        $html = (string)file_get_contents($path);
        $html = set_page_seo($html, clean_line($_POST['seo_title'] ?? '', 120), clean_line($_POST['seo_desc'] ?? '', 320));
        foreach (page_blocks($html) as $k => $_) if (isset($_POST['b'][$k])) $html = replace_block($html, $k, sanitize_block((string)$_POST['b'][$k]));
        audit('Edited page', $page);
        write_page($path, $html) ? flash('Page saved and live.') : flash('Could not save. Check that the web server can write to the site files.', 'err');
        go('./?p=content&page=' . urlencode($page));
    }
    page_start('Page content', 'content');
    if (!$path) {
        $q = mb_strtolower(clean_line($_GET['q'] ?? '', 60));
        echo '<div class="bar"><h1>Page content</h1></div><p class="hint">Choose a page to edit its headline, key text, reviews and its Google title and description.</p>'
           . '<form class="filters" method="get"><input type="hidden" name="p" value="content"><input name="q" placeholder="Find a page, e.g. covina" value="' . h($q) . '"><button class="btn">Find</button></form><ul class="pagelist">';
        foreach ($pages as $pg) {
            if ($q !== '' && !str_contains($pg, str_replace(' ', '-', $q))) continue;
            $t = page_seo((string)file_get_contents(SITE_ROOT . '/' . $pg))['title'];
            echo '<li><a href="./?p=content&page=' . urlencode($pg) . '"><b>' . h(page_label($pg)) . '</b><small>' . h($t) . '</small></a></li>';
        }
        echo '</ul>';
    } else {
        $html = (string)file_get_contents($path);
        $seo = page_seo($html);
        echo '<p><a href="./?p=content">← All pages</a></p><div class="bar"><h1>' . h(page_label($page)) . '</h1><a class="btn ghost" href="../' . h($page) . '" target="_blank" rel="noopener">View page</a></div>'
           . '<form method="post" class="card">' . csrf_field()
           . '<h3>Google search listing</h3>' . field('Page title', '<input name="seo_title" maxlength="120" value="' . h($seo['title']) . '" data-count="60">', 'Keep it under about 60 characters. Put the main keyword first.')
           . field('Description', '<textarea name="seo_desc" rows="3" maxlength="320" data-count="160">' . h($seo['description']) . '</textarea>', 'About 150–160 characters.');
        $blocks = page_blocks($html);
        if ($blocks) echo '<h3>Page text</h3><p class="hint">You can use &lt;b&gt;bold&lt;/b&gt;, &lt;i&gt;italic&lt;/i&gt;, &lt;a href="…"&gt;links&lt;/a&gt; and &lt;p&gt;paragraphs&lt;/p&gt;.</p>';
        foreach ($blocks as $k => $v) {
            $long = strlen($v) > 120 || str_contains($v, '<p');
            echo field(block_label($k), $long ? '<textarea name="b[' . h($k) . ']" rows="' . min(14, 3 + (int)(strlen($v) / 90)) . '">' . h($v) . '</textarea>' : '<input name="b[' . h($k) . ']" value="' . h(html_entity_decode($v, ENT_QUOTES, 'UTF-8')) . '">');
        }
        echo '<button class="btn">Save and publish</button></form>';
    }
    page_end(); break;

case 'photos':
    if ($post) {
        $t = (string)($_POST['target'] ?? '');
        $e = save_photo($_FILES['photo'] ?? [], $t);
        if (!$e) audit('Replaced photo', $t);
        $e ? flash($e, 'err') : flash('Photo replaced. Refresh the website to see it (your browser may show the old one for a moment).');
        go('./?p=photos');
    }
    page_start('Photos', 'photos');
    echo '<h1>Photos</h1><p class="hint">Replace the main photos and the home page area card pictures. Large photos are resized and cropped automatically (area cards use a 4:3 landscape crop). Use photos you own or have the rights to.</p><div class="photos">';
    foreach (SITE_PHOTOS as $f => $where) {
        $v = @filemtime(SITE_ROOT . '/img/' . $f) ?: 0;
        echo '<form class="card photo" method="post" enctype="multipart/form-data">' . csrf_field() . '<img src="../img/' . h($f) . '?v=' . $v . '" alt=""><b>' . h($where) . '</b>'
           . '<input type="hidden" name="target" value="' . h($f) . '"><input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required><button class="btn sm">Upload replacement</button></form>';
    }
    echo '</div>';
    page_end(); break;

case 'settings':
    if ($post) {
        $what = $_POST['what'] ?? '';
        if ($what === 'details') {
            $oldP = phone_variants((string)setting('phone', '(626) 274-6590'));
            $phone = clean_line($_POST['phone'] ?? '', 20);
            $email = clean_line($_POST['email'] ?? '', 160);
            $dre = preg_replace('/[^0-9]/', '', (string)($_POST['dre'] ?? ''));
            if (strlen(preg_replace('/\D/', '', $phone)) < 10 || !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('Enter a full phone number and a valid email.', 'err'); go('./?p=settings'); }
            $newP = phone_variants($phone);
            $oldDre = setting('dre', '');
            $pairs = [$oldP['display'] => $newP['display'], $oldP['tel'] => $newP['tel'], $oldP['ld'] => $newP['ld'], (string)setting('email') => $email];
            $pairs[$oldDre ? "CA DRE #$oldDre" : 'CA DRE #&mdash;'] = $dre ? "CA DRE #$dre" : 'CA DRE #&mdash;';
            $n = replace_everywhere($pairs);
            set_setting('phone', $newP['display']); set_setting('email', $email); set_setting('dre', $dre);
            audit('Changed business details', "phone $phone, email $email");
            flash("Business details saved and updated on $n files.");
        } elseif ($what === 'mail') {
            $to = clean_line($_POST['notify_email'] ?? '', 160);
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { flash('Enter a valid email for lead notifications.', 'err'); go('./?p=settings'); }
            set_setting('notify_email', $to);
            set_setting('mail_from', clean_line($_POST['mail_from'] ?? '', 160));
            set_setting('smtp_host', clean_line($_POST['smtp_host'] ?? '', 120));
            set_setting('smtp_port', (string)(int)($_POST['smtp_port'] ?? 587));
            set_setting('smtp_secure', in_array($_POST['smtp_secure'] ?? '', ['tls', 'ssl', 'none'], true) ? $_POST['smtp_secure'] : 'tls');
            set_setting('smtp_user', clean_line($_POST['smtp_user'] ?? '', 160));
            if (($_POST['smtp_pass'] ?? '') !== '') set_setting('smtp_pass', enc((string)$_POST['smtp_pass']));
            audit('Changed email settings', 'notify ' . $to);
            set_setting('last_mail_error', '');
            if (isset($_POST['test'])) {
                $e = send_mail($to, 'Test email from your website', "This is a test from the Santana Team website admin.\n\nIf you can read this, lead notifications will reach this inbox.");
                $e ? flash('Settings saved, but the test email failed: ' . $e, 'err') : flash('Settings saved. Test email sent to ' . $to . '. Check the inbox and the spam folder.');
            } else flash('Email settings saved.');
        } elseif ($what === 'password') {
            $st = db()->prepare('SELECT pass FROM users WHERE id=?'); $st->execute([$user['id']]);
            if (!password_verify((string)($_POST['current'] ?? ''), (string)$st->fetchColumn())) flash('Your current password is not correct.', 'err');
            elseif ($e = weak_password((string)($_POST['new'] ?? ''), $user['email'])) flash($e, 'err');
            else { db()->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash((string)$_POST['new'], PASSWORD_DEFAULT), $user['id']]); session_regenerate_id(true); audit('Changed password'); flash('Password changed.'); }
        } elseif ($what === 'years') {
            set_setting('team_years', (string)max(0, min(99, (int)($_POST['years'] ?? 28))));
            $n = publish_team(); flash("Experience badge updated ($n pages).");
            go('./?p=team');
        } elseif ($what === '2fa-start') {
            $_SESSION['new_totp'] = b32_encode(random_bytes(20));
            go('./?p=settings#two-step');
        } elseif ($what === '2fa-confirm' && !empty($_SESSION['new_totp'])) {
            if ($step = totp_check($_SESSION['new_totp'], (string)($_POST['code'] ?? ''), 0)) {
                $codes = make_backup_codes();
                db()->prepare('UPDATE users SET totp_secret=?, totp_last=?, backup_codes=? WHERE id=?')->execute([enc($_SESSION['new_totp']), $step, json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes)), $user['id']]);
                unset($_SESSION['new_totp']); $_SESSION['show_codes'] = $codes;
                audit('Turned on two-step sign-in');
                flash('Two-step sign-in is on. Save your backup codes below.');
            } else flash('That code did not match. Make sure your phone clock is correct and try the newest code.', 'err');
            go('./?p=settings#two-step');
        } elseif ($what === '2fa-off' || $what === '2fa-codes') {
            $st = db()->prepare('SELECT * FROM users WHERE id=?'); $st->execute([$user['id']]); $u = $st->fetch();
            if (!password_verify((string)($_POST['current'] ?? ''), $u['pass'])) flash('Your password is not correct.', 'err');
            elseif ($what === '2fa-off') { db()->prepare("UPDATE users SET totp_secret='', backup_codes='' WHERE id=?")->execute([$user['id']]); audit('Turned off two-step sign-in'); flash('Two-step sign-in is off.', 'warn'); }
            else { $codes = make_backup_codes(); db()->prepare('UPDATE users SET backup_codes=? WHERE id=?')->execute([json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes)), $user['id']]); $_SESSION['show_codes'] = $codes; audit('Made new backup codes'); flash('New backup codes created. The old ones no longer work.'); }
            go('./?p=settings#two-step');
        }
        go('./?p=settings');
    }
    page_start('Settings', 'settings');
    echo '<h1>Settings</h1><div class="cols">';
    echo '<form class="card" method="post">' . csrf_field() . '<input type="hidden" name="what" value="details"><h3>Business details</h3><p class="hint">Changing these updates every page of the website.</p>'
       . field('Phone', '<input name="phone" value="' . h(setting('phone')) . '" required>')
       . field('Public email', '<input name="email" type="email" value="' . h(setting('email')) . '" required>')
       . field('California DRE license #', '<input name="dre" inputmode="numeric" value="' . h(setting('dre')) . '" placeholder="01234567">', 'Shown in the footer of every page.')
       . '<button class="btn">Save details</button></form>';
    echo '<form class="card" method="post">' . csrf_field() . '<input type="hidden" name="what" value="mail"><h3>Lead notifications</h3>'
       . field('Send new leads to', '<input name="notify_email" type="email" required value="' . h(setting('notify_email')) . '">')
       . '<details' . (setting('smtp_host') ? ' open' : '') . '><summary>SMTP (recommended for reliable delivery)</summary><p class="hint">Use the email account from your hosting (cPanel → Email Accounts) or Gmail with an app password. Leave the server empty to use the host\'s built-in mail.</p>'
       . field('From address', '<input name="mail_from" type="email" value="' . h(setting('mail_from')) . '" placeholder="leads@santanarealestatesales.com">')
       . '<div class="g2">' . field('SMTP server', '<input name="smtp_host" value="' . h(setting('smtp_host')) . '" placeholder="mail.santanarealestatesales.com">')
       . field('Port', '<input name="smtp_port" inputmode="numeric" value="' . h(setting('smtp_port', '587')) . '">') . '</div>'
       . field('Security', '<select name="smtp_secure">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . (setting('smtp_secure', 'tls') === $k ? ' selected' : '') . ">$l</option>", ['tls', 'ssl', 'none'], ['STARTTLS (port 587)', 'SSL (port 465)', 'None'])) . '</select>')
       . field('Username', '<input name="smtp_user" value="' . h(setting('smtp_user')) . '" autocomplete="off">')
       . field('Password', '<input name="smtp_pass" type="password" autocomplete="new-password" placeholder="' . (setting('smtp_pass') ? 'Saved. Leave empty to keep it' : '') . '">')
       . '</details><button class="btn">Save</button> <button class="btn ghost" name="test" value="1">Save and send a test email</button></form>';
    echo '<form class="card" method="post">' . csrf_field() . '<input type="hidden" name="what" value="password"><h3>Change password</h3>'
       . field('Current password', '<input name="current" type="password" required autocomplete="current-password">')
       . field('New password (12+ characters)', '<input name="new" type="password" required minlength="12" autocomplete="new-password">')
       . '<button class="btn">Change password</button></form>';
    // two-step sign-in
    $st = db()->prepare('SELECT totp_secret, backup_codes FROM users WHERE id=?'); $st->execute([$user['id']]); $me = $st->fetch();
    echo '<div class="card" id="two-step"><h3>Two-step sign-in</h3>';
    if (!empty($_SESSION['show_codes'])) {
        echo '<p class="msg warn">Your backup codes. Each works once if you lose your phone. Save them somewhere safe now; they will not be shown again.</p><ul class="codes">';
        foreach ($_SESSION['show_codes'] as $c) echo '<li>' . h($c) . '</li>';
        echo '</ul>';
        unset($_SESSION['show_codes']);
    }
    if (!empty($me['totp_secret'])) {
        $left = count(json_decode((string)$me['backup_codes'], true) ?: []);
        echo '<p><span class="pill won">On</span> Signing in needs your password and a code from your authenticator app. Backup codes left: ' . $left . '.</p>'
           . '<form method="post">' . csrf_field() . field('Confirm with your password', '<input name="current" type="password" required autocomplete="current-password">')
           . '<button class="btn ghost" name="what" value="2fa-codes">Make new backup codes</button> <button class="btn danger" name="what" value="2fa-off" data-confirm="Turn off two-step sign-in? Your account will be less protected.">Turn off</button></form>';
    } elseif (!empty($_SESSION['new_totp'])) {
        $uri = 'otpauth://totp/' . rawurlencode('Santana Team Admin:' . $user['email']) . '?secret=' . $_SESSION['new_totp'] . '&issuer=' . rawurlencode('Santana Team Admin');
        echo '<p>1. Install an authenticator app on your phone (Google Authenticator, Microsoft Authenticator or 1Password).<br>2. Scan this code, or type the setup key into the app.<br>3. Enter the 6-digit code the app shows.</p>'
           . '<div class="qr" data-qr="' . h($uri) . '"></div><p class="key">Setup key: <code>' . h(trim(chunk_split($_SESSION['new_totp'], 4, ' '))) . '</code></p>'
           . '<form method="post">' . csrf_field() . '<input type="hidden" name="what" value="2fa-confirm">' . field('6-digit code', '<input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="6">')
           . '<button class="btn">Turn on</button></form>';
    } else {
        echo '<p>Add a second lock: after your password, you will also enter a code from your phone. Even if someone steals your password, they cannot get in.</p>'
           . '<form method="post">' . csrf_field() . '<input type="hidden" name="what" value="2fa-start"><button class="btn">Set up two-step sign-in</button></form>';
    }
    echo '</div></div>';
    page_end(); break;

case 'team':
    if ($post) {
        $act = (string)($_POST['act'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        if ($act === 'delete' && $id) { $st = db()->prepare('SELECT name FROM team WHERE id=?'); $st->execute([$id]); db()->prepare('DELETE FROM team WHERE id=?')->execute([$id]); audit('Removed team member', (string)$st->fetchColumn()); }
        if (($act === 'up' || $act === 'down') && $id) {
            $rows = team_members(); $ids = array_column($rows, 'id'); $i = array_search($id, $ids, true);
            $j = $act === 'up' ? $i - 1 : $i + 1;
            if ($i !== false && isset($ids[$j])) { [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; }
            $u = db()->prepare('UPDATE team SET sort=? WHERE id=?'); foreach ($ids as $k => $v) $u->execute([$k + 1, $v]);
        }
        $n = publish_team(); flash("Team updated on the website ($n pages)."); go('./?p=team');
    }
    page_start('Team', 'team');
    echo '<div class="bar"><h1>Team</h1><a class="btn" href="./?p=member">Add a team member</a></div>'
       . '<p class="hint">The featured member appears large on the About page and on the home page. Everyone else appears in "The team" grid on the About page, in this order. Changes go live when you save.</p>';
    $rows = team_members();
    if (!$rows) echo '<p class="empty">No team members yet.</p>';
    else {
        echo '<div class="team-admin">';
        foreach ($rows as $k => $r) {
            echo '<div class="tcard' . ($r['visible'] ? '' : ' off') . '"><div class="tph">' . ($r['photo'] ? '<img src="../' . h($r['photo']) . '" alt="">' : '') . '</div><div class="tinfo"><b>' . h($r['name']) . '</b>'
               . ($r['featured'] ? ' <span class="pill new">Featured</span>' : '') . ($r['visible'] ? '' : ' <span class="pill lost">Hidden</span>') . '<small>' . h($r['role']) . '</small></div>'
               . '<div class="tact"><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
               . ($k > 0 ? '<button class="btn sm ghost" name="act" value="up" title="Move up" aria-label="Move up">↑</button> ' : '') . ($k < count($rows) - 1 ? '<button class="btn sm ghost" name="act" value="down" title="Move down" aria-label="Move down">↓</button> ' : '')
               . '<a class="btn sm ghost" href="./?p=member&id=' . (int)$r['id'] . '">Edit</a> <button class="btn sm danger" name="act" value="delete" data-confirm="Remove ' . h($r['name']) . ' from the website?">Remove</button></form></div></div>';
        }
        echo '</div>';
    }
    echo '<form class="card narrow" method="post" action="./?p=settings">' . csrf_field() . '<input type="hidden" name="what" value="years"><h3>Experience badge</h3>'
       . field('Years shown on the featured photo', '<input name="years" inputmode="numeric" value="' . h(setting('team_years', '28')) . '" maxlength="3">') . '<button class="btn">Save</button></form>';
    page_end(); break;

case 'member':
    $id = (int)($_GET['id'] ?? 0);
    $r = ['name' => '', 'role' => 'REALTOR®', 'phone' => '', 'email' => '', 'languages' => 'English', 'bio' => '', 'photo' => '', 'featured' => 0, 'visible' => 1];
    if ($id) { $st = db()->prepare('SELECT * FROM team WHERE id=?'); $st->execute([$id]); $r = $st->fetch() ?: go('./?p=team'); }
    $err = '';
    if ($post) {
        $d = ['name' => clean_line($_POST['name'] ?? '', 80), 'role' => clean_line($_POST['role'] ?? '', 80), 'phone' => clean_line($_POST['phone'] ?? '', 30),
              'email' => clean_line($_POST['email'] ?? '', 120), 'languages' => clean_line($_POST['languages'] ?? '', 80), 'bio' => clean_text($_POST['bio'] ?? '', 2500),
              'featured' => isset($_POST['featured']) ? 1 : 0, 'visible' => isset($_POST['visible']) ? 1 : 0];
        if ($d['name'] === '') $err = 'Please enter a name.';
        elseif ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $err = 'Please check the email address.';
        else {
            [$photo, $perr] = save_team_photo($_FILES['photo'] ?? [], $d['name']);
            if ($perr) $err = $perr;
            else {
                $d['photo'] = $photo ?: (string)$r['photo'];
                if ($d['featured']) db()->exec('UPDATE team SET featured=0');
                if ($id) db()->prepare('UPDATE team SET name=?,role=?,phone=?,email=?,languages=?,bio=?,photo=?,featured=?,visible=? WHERE id=?')->execute([$d['name'], $d['role'], $d['phone'], $d['email'], $d['languages'], $d['bio'], $d['photo'], $d['featured'], $d['visible'], $id]);
                else db()->prepare('INSERT INTO team(name,role,phone,email,languages,bio,photo,featured,visible,sort) VALUES(?,?,?,?,?,?,?,?,?,(SELECT COALESCE(MAX(sort),0)+1 FROM team))')->execute([$d['name'], $d['role'], $d['phone'], $d['email'], $d['languages'], $d['bio'], $d['photo'], $d['featured'], $d['visible']]);
                audit($id ? 'Edited team member' : 'Added team member', $d['name']);
                $n = publish_team();
                flash("Saved. The website was updated ($n pages)."); go('./?p=team');
            }
        }
        $r = array_merge($r, $d);
    }
    page_start($id ? 'Edit team member' : 'Add team member', 'team');
    echo '<p><a href="./?p=team">← Team</a></p><h1>' . ($id ? 'Edit ' . h($r['name']) : 'Add a team member') . '</h1>';
    if ($err) echo '<p class="msg err">' . h($err) . '</p>';
    echo '<form class="card narrow" method="post" enctype="multipart/form-data">' . csrf_field()
       . '<div class="member-photo">' . ($r['photo'] ? '<img src="../' . h($r['photo']) . '" alt="">' : '<div class="ph-empty">No photo</div>') . '<div>'
       . field($r['photo'] ? 'Replace photo' : 'Photo', '<input type="file" name="photo" accept="image/jpeg,image/png,image/webp">', 'A clear, well-lit headshot works best: at least 800×800 pixels, JPG or PNG. It is cropped to a square automatically.') . '</div></div>'
       . '<div class="g2">' . field('Full name', '<input name="name" required maxlength="80" value="' . h($r['name']) . '">')
       . field('Title', '<input name="role" maxlength="80" value="' . h($r['role']) . '" placeholder="REALTOR® · Buyer specialist">')
       . field('Phone', '<input name="phone" maxlength="30" value="' . h($r['phone']) . '">')
       . field('Email', '<input name="email" type="email" maxlength="120" value="' . h($r['email']) . '">') . '</div>'
       . field('Languages', '<input name="languages" maxlength="80" value="' . h($r['languages']) . '" placeholder="English · Español">')
       . field('About (bio)', '<textarea name="bio" rows="8" maxlength="2500">' . h($r['bio']) . '</textarea>', 'Leave a blank line between paragraphs. The first paragraph is shown on team cards.')
       . '<label class="check"><input type="checkbox" name="featured"' . ($r['featured'] ? ' checked' : '') . '> Featured (shown large on the About and home pages)</label>'
       . '<label class="check"><input type="checkbox" name="visible"' . ($r['visible'] ? ' checked' : '') . '> Show on the website</label>'
       . '<button class="btn">Save and update website</button></form>';
    page_end(); break;

case 'activity':
    page_start('Activity', 'activity');
    echo '<h1>Security activity</h1><p class="hint">Sign-ins, failed attempts and changes to the website. Anything you do not recognise? Change your password and turn on two-step sign-in.</p>';
    $rows = db()->query('SELECT * FROM events ORDER BY id DESC LIMIT 200')->fetchAll();
    if (!$rows) echo '<p class="empty">No activity yet.</p>';
    else {
        echo '<table class="tbl"><thead><tr><th>When (UTC)</th><th>What</th><th>Who</th><th>IP address</th></tr></thead><tbody>';
        foreach ($rows as $r) echo '<tr' . (str_starts_with($r['action'], 'Failed') || str_starts_with($r['action'], 'Wrong') ? ' class="warnrow"' : '') . '><td class="nowrap"><small>' . h(substr($r['at'], 0, 16)) . '</small></td><td>' . h($r['action']) . ($r['detail'] ? '<br><small>' . h($r['detail']) . '</small>' : '') . '</td><td><small>' . h($r['user']) . '</small></td><td><small>' . h($r['ip']) . '</small></td></tr>';
        echo '</tbody></table>';
    }
    page_end(); break;

default:
    go('./');
}

// ---------- view helpers ----------
function page_start(string $title, ?string $active): void {
    $u = current_user();
    $nav = ['dashboard' => 'Dashboard', 'leads' => 'Leads', 'sales' => 'Sales & listings', 'team' => 'Team', 'content' => 'Page content', 'photos' => 'Photos', 'settings' => 'Settings', 'activity' => 'Activity'];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
       . '<title>' . h($title) . ' · Santana Team admin</title><link rel="icon" href="../img/favicon.svg"><link rel="stylesheet" href="admin.css?v=' . APP_VERSION . '"></head><body>';
    if ($active !== null && $u) {
        $newCount = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status='new'")->fetchColumn();
        echo '<header class="top"><a class="brand" href="./"><svg viewBox="0 0 75 82.21" aria-hidden="true"><path fill="currentColor" d="M0 27.4 37.5 0l25.96 18.97v11.17L37.5 11.54 10.1 31.73v9.38h48.31l-10.09 10.09H0Z"/><path fill="#B8965C" d="M63.46 18.97 75 27.4v10.82l-11.54-8.08Z"/><path fill="currentColor" d="M75 41.11v41.1H0V72.12h64.9V52.64h-9.37l11.54-11.53Z"/></svg><span>Santana Team <small>Admin</small></span></a>'
           . '<button class="menu" aria-expanded="false">Menu</button><nav>';
        foreach ($nav as $k => $l) echo '<a href="./?p=' . $k . '"' . ($active === $k ? ' aria-current="page"' : '') . '>' . h($l) . ($k === 'leads' && $newCount ? ' <span class="badge">' . $newCount . '</span>' : '') . '</a>';
        echo '<a href="../" target="_blank" rel="noopener">View website ↗</a><form method="post" action="./?p=logout">' . csrf_field() . '<button>Sign out</button></form></nav></header>';
    }
    echo '<main class="' . ($active === null ? 'center' : 'wrap') . '">';
    foreach ($_SESSION['flash'] ?? [] as [$k, $m]) echo '<p class="msg ' . h($k) . '">' . h($m) . '</p>';
    unset($_SESSION['flash']);
}
function page_end(): void {
    global $p;
    echo '</main>' . ($p === 'settings' ? '<script src="qrcode.js"></script>' : '') . '<script src="admin.js?v=' . APP_VERSION . '"></script></body></html>';
}
function field(string $label, string $control, string $help = ''): string {
    return '<label class="f"><span>' . h($label) . '</span>' . $control . ($help ? '<small>' . h($help) . '</small>' : '') . '</label>';
}
function kpi(string $n, string $label, string $href): string { return '<a class="kpi" href="' . h($href) . '"><b>' . h($n) . '</b><span>' . h($label) . '</span></a>'; }
function type_label(string $t): string {
    $m = ['valuation' => 'Home valuation', 'buyer' => 'Buyer inquiry', 'contact' => 'Contact', 'showing' => 'Showing request', 'investor' => 'Investment inquiry', 'valuacion-es' => 'Valuation (Spanish)'];
    if (isset($m[$t])) return $m[$t];
    if (str_starts_with($t, 'valuation-')) return 'Valuation · ' . ucwords(str_replace('-', ' ', substr($t, 10)));
    return ucfirst($t);
}
function status_select(string $cur): string {
    $o = '';
    foreach (['new' => 'New', 'contacted' => 'Contacted', 'won' => 'Won (client)', 'lost' => 'Lost / not a fit'] as $k => $v) $o .= '<option value="' . $k . '"' . ($cur === $k ? ' selected' : '') . ">$v</option>";
    return '<select name="status">' . $o . '</select>';
}
function leads_table(array $rows): void {
    if (!$rows) { echo '<p class="empty">No leads yet. New form submissions from the website will appear here.</p>'; return; }
    echo '<table class="tbl leads"><thead><tr><th>Received</th><th>Name</th><th>Type</th><th>Contact</th><th>Status</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr class="' . ($r['status'] === 'new' ? 'is-new' : '') . '"><td class="nowrap"><small>' . h(substr($r['created_at'], 0, 16)) . '</small></td>'
           . '<td><a href="./?p=lead&id=' . (int)$r['id'] . '"><b>' . h($r['name']) . '</b></a>' . ($r['address'] ? '<br><small>' . h($r['address']) . '</small>' : '') . '</td>'
           . '<td><small>' . h(type_label((string)$r['type'])) . '</small></td><td><small>' . h($r['phone']) . '<br>' . h($r['email']) . '</small></td>'
           . '<td><span class="pill ' . h($r['status']) . '">' . h(ucfirst($r['status'])) . '</span></td></tr>';
    }
    echo '</tbody></table>';
}
function page_label(string $file): string {
    $m = ['index.html' => 'Home', 'about.html' => 'About', 'buy-a-home.html' => 'Buy a home', 'sell-your-home.html' => 'Sell your home', 'home-value.html' => 'Home valuation',
          'contact.html' => 'Contact', 'areas.html' => 'Areas we serve', 'listings.html' => 'Listings', 'es.html' => 'Español', '404.html' => 'Page not found'];
    if (isset($m[$file])) return $m[$file];
    if (str_starts_with($file, 'real-estate-agent-')) return 'City: ' . ucwords(str_replace('-', ' ', substr($file, 18, -5)));
    return $file;
}
function block_label(string $k): string {
    $m = ['hero-title' => 'Main headline', 'hero-text' => 'Text under the headline', 'intro-title' => 'Introduction headline', 'intro-text' => 'Introduction text',
          'services-title' => 'Services headline', 'services-text' => 'Services intro', 'story-title' => 'Story headline', 'story-text' => 'Story text', 'city-intro' => 'City introduction'];
    if (isset($m[$k])) return $m[$k];
    if (preg_match('/^review-(\d+)(-by)?$/', $k, $x)) return 'Review ' . $x[1] . (isset($x[2]) ? ': who and when' : ': text');
    return ucfirst(str_replace('-', ' ', $k));
}

function finish_login(array $u, string $how): void {
    session_regenerate_id(true);
    unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
    $_SESSION['uid'] = (int)$u['id']; $_SESSION['email'] = $u['email']; $_SESSION['born'] = time();
    audit('Signed in', $how, $u['email']);
    if (!known_ip((int)$u['id'])) {
        $body = "Someone signed in to your Santana Team website admin.\n\nAccount: {$u['email']}\nTime: " . now() . " UTC\nIP address: " . client_ip() . "\nBrowser: " . clean_line($_SERVER['HTTP_USER_AGENT'] ?? '', 200)
              . "\n\nIf this was you, no action is needed.\nIf it was NOT you: sign in, change your password and turn on two-step sign-in under Settings.";
        $to = array_unique(array_filter([$u['email'], setting('notify_email')]));
        foreach ($to as $t) send_mail($t, 'New sign-in to your website admin', $body);
    }
    go('./');
}
/** Remembers the IPs this account signs in from; returns true if this IP was already known. */
function known_ip(int $uid): bool {
    $k = 'known_ips_' . $uid;
    $list = json_decode((string)setting($k, '[]'), true) ?: [];
    $ip = client_ip();
    $known = in_array($ip, $list, true);
    if (!$known) { $list[] = $ip; set_setting($k, json_encode(array_slice($list, -20))); }
    return $known;
}
function weak_password(string $pass, string $email): string {
    if (strlen($pass) < 12) return 'Use a password of at least 12 characters. A short phrase works well.';
    $l = strtolower($pass);
    foreach (['password', 'santana', 'realestate', 'qwerty', '123456', 'remax', 'hacienda', 'letmein', 'welcome', 'admin'] as $bad) if (str_contains($l, $bad)) return 'That password contains a common word attackers try first ("' . $bad . '"). Please choose another.';
    if (str_contains($l, strtolower(strstr($email, '@', true) ?: '~~'))) return 'Do not use your email name in the password.';
    if (count(array_unique(str_split($pass))) < 6) return 'That password is too repetitive.';
    return '';
}

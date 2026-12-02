<?php
/** Receives website form submissions, stores them and emails the team. Responds with JSON. */
declare(strict_types=1);
require __DIR__ . '/../admin/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

function out(bool $ok, string $error = '', int $code = 200): void {
    http_response_code($code);
    echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => $error]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(false, 'Method not allowed.', 405);

// Only accept submissions sent from this website's own pages.
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]) out(false, 'Not allowed.', 403);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 20000) out(false, 'Too large.', 413);

$es = (($_POST['language'] ?? '') === 'Español') || str_ends_with((string)($_POST['request_type'] ?? ''), '-es');
$t = fn(string $en, string $sp) => $es ? $sp : $en;

// Spam traps: hidden field must be empty, and a human takes at least 3 seconds to fill the form.
if (trim((string)($_POST['website'] ?? '')) !== '') out(true);
$ts = (int)($_POST['ts'] ?? 0);
if ($ts > 0 && (time() * 1000 - $ts) < 3000) out(true);

// Site-wide safety cap so a flood of fake submissions cannot fill the database or your inbox.
$day = db()->prepare("SELECT COUNT(*) FROM leads WHERE created_at >= datetime('now','-1 day')"); $day->execute();
if ((int)$day->fetchColumn() >= 300) out(false, 'We are receiving a lot of requests. Please call us at ' . setting('phone', '(626) 274-6590') . '.', 503);
if (!rate_ok('lead', 6, 3600)) out(false, $t('Too many requests. Please call us at ' . setting('phone', '(626) 274-6590') . '.', 'Demasiadas solicitudes. Por favor llámenos.'), 429);

$lead = [
    'type'     => clean_line($_POST['request_type'] ?? 'contact', 40),
    'name'     => clean_line($_POST['name'] ?? '', 120),
    'phone'    => clean_line($_POST['phone'] ?? '', 40),
    'email'    => clean_line($_POST['email'] ?? '', 160),
    'address'  => clean_line($_POST['address'] ?? '', 200),
    'message'  => clean_text($_POST['message'] ?? '', 4000),
    'language' => clean_line($_POST['language'] ?? 'English', 20),
    'page'     => clean_line($_POST['page'] ?? '', 120),
];

if ($lead['name'] === '' || $lead['phone'] === '' || $lead['email'] === '') out(false, $t('Please fill in your name, phone and email.', 'Por favor escriba su nombre, teléfono y correo.'), 422);
if (!filter_var($lead['email'], FILTER_VALIDATE_EMAIL)) out(false, $t('Please check your email address.', 'Por favor revise su correo electrónico.'), 422);
if (strlen(preg_replace('/\D/', '', $lead['phone'])) < 7) out(false, $t('Please check your phone number.', 'Por favor revise su número de teléfono.'), 422);
if (preg_match_all('#https?://#i', $lead['message']) > 2) out(true); // link spam

db()->prepare('INSERT INTO leads(created_at,type,name,phone,email,address,message,language,page,ip) VALUES(?,?,?,?,?,?,?,?,?,?)')
    ->execute([now(), $lead['type'], $lead['name'], $lead['phone'], $lead['email'], $lead['address'], $lead['message'], $lead['language'], $lead['page'], client_ip()]);
$id = (int)db()->lastInsertId();

$to = setting('notify_email');
if ($to) {
    $labels = ['valuation' => 'Home valuation request', 'buyer' => 'Buyer inquiry', 'contact' => 'Contact message', 'showing' => 'Showing request', 'investor' => 'Investment inquiry', 'valuacion-es' => 'Valuation request (Spanish)'];
    $kind = $labels[$lead['type']] ?? (str_starts_with($lead['type'], 'valuation-') ? 'Home valuation request (' . ucwords(str_replace('-', ' ', substr($lead['type'], 10))) . ')' : 'Website inquiry');
    $body = "New lead from santanarealestatesales.com\n\n"
          . "Type:      $kind\nName:      {$lead['name']}\nPhone:     {$lead['phone']}\nEmail:     {$lead['email']}\n"
          . ($lead['address'] ? "Property:  {$lead['address']}\n" : '')
          . "Language:  {$lead['language']}\nPage:      {$lead['page']}\n\n"
          . ($lead['message'] !== '' ? "Message:\n{$lead['message']}\n\n" : '')
          . "Lead #$id is saved in your admin dashboard.\n";
    $err = send_mail($to, "$kind: {$lead['name']}", $body, $lead['email']);
    if ($err) set_setting('last_mail_error', now() . ' ' . $err);
}

out(true);

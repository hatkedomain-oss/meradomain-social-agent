<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (PHP_SAPI !== 'cli') {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    if (session_status() === PHP_SESSION_NONE) {
        session_name('MD_LEADS_SESS');
        session_set_cookie_params([
            'lifetime' => 86400 * 30,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
}
// Flexible configuration discovery: environment override, cPanel subfolder, or local root
$configCandidates = array_filter([
    getenv('MERADOMAIN_CONFIG') ?: null,
    dirname(__DIR__, 2).'/meradomain-leads-config.php', // cPanel /home/USER/public_html/leads
    dirname(__DIR__, 1).'/meradomain-leads-config.php', // cPanel /home/USER/leads.meradomain.com or local root
    __DIR__.'/../meradomain-leads-config.php',
    __DIR__.'/meradomain-leads-config.php',
    __DIR__.'/config.php',
    __DIR__.'/config.example.php'
]);
$configPath = '';
foreach ($configCandidates as $cand) {
    if (is_file($cand)) { $configPath = $cand; break; }
}
if (!$configPath) {
    http_response_code(503); exit('Setup needed. Follow INSTALL.md and place meradomain-leads-config.php in /home4/hatkev6t/meradomain-leads-config.php');
}
try {
    $config = require $configPath;
} catch (Throwable $e) {
    http_response_code(500);
    exit("Configuration error in " . htmlspecialchars(basename($configPath)) . " on line " . $e->getLine() . ": " . htmlspecialchars($e->getMessage()));
}
if (!is_array($config) || empty($config['password_hash']) || $config['password_hash']==='REPLACE_WITH_PASSWORD_HASH') { 
    http_response_code(503); 
    exit('Set your app password hash in ' . htmlspecialchars(basename($configPath))); 
}
try {
 $db = new PDO($config['dsn'], $config['db_user'] ?? null, $config['db_password'] ?? null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
 $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INTEGER PRIMARY KEY AUTO_INCREMENT';
 $db->exec("CREATE TABLE IF NOT EXISTS leads (id $id, company VARCHAR(240) NOT NULL, website VARCHAR(1000) NOT NULL, country VARCHAR(120) NOT NULL, industry VARCHAR(240) NOT NULL, offer VARCHAR(240) NOT NULL, evidence TEXT NOT NULL, opportunity TEXT NOT NULL, sources TEXT NOT NULL, score INTEGER NOT NULL, status VARCHAR(40) NOT NULL, notes TEXT NOT NULL, followup VARCHAR(10) NOT NULL, created VARCHAR(30) NOT NULL)");
 $db->exec('CREATE TABLE IF NOT EXISTS research_usage (month VARCHAR(7) PRIMARY KEY, runs INTEGER NOT NULL)');
 $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (client VARCHAR(64) PRIMARY KEY, attempts INTEGER NOT NULL, window_start INTEGER NOT NULL)');
 $db->exec("CREATE TABLE IF NOT EXISTS outreach_logs (id $id, lead_id INTEGER NOT NULL, channel VARCHAR(40) NOT NULL, recipient VARCHAR(255) NOT NULL, subject VARCHAR(300) NOT NULL, message TEXT NOT NULL, status VARCHAR(40) NOT NULL, provider_response TEXT, created VARCHAR(30) NOT NULL)");

 $existingCols = [];
 if ($sqlite) {
  foreach ($db->query('PRAGMA table_info(leads)') as $col) { $existingCols[$col['name']] = true; }
 } else {
  foreach ($db->query('SHOW COLUMNS FROM leads') as $col) { $existingCols[$col['Field']] = true; }
 }
 $extraCols = [
  'contact_email' => "VARCHAR(255) NOT NULL DEFAULT ''",
  'contact_phone' => "VARCHAR(100) NOT NULL DEFAULT ''",
  'decision_maker' => "VARCHAR(240) NOT NULL DEFAULT ''",
  'audit_summary' => 'TEXT',
  'email_subject' => "VARCHAR(300) NOT NULL DEFAULT ''",
  'email_body' => 'TEXT',
  'whatsapp_msg' => 'TEXT',
  'outreach_channel' => "VARCHAR(40) NOT NULL DEFAULT ''",
  'outreach_sent_at' => "VARCHAR(30) NOT NULL DEFAULT ''",
  'followup_count' => 'INTEGER NOT NULL DEFAULT 0',
  'reply_text' => 'TEXT',
  'verified_at' => "VARCHAR(30) NOT NULL DEFAULT ''"
 ];
 foreach ($extraCols as $colName => $colDef) {
  if (empty($existingCols[$colName])) {
   $db->exec("ALTER TABLE leads ADD COLUMN $colName $colDef");
  }
 }
} catch (Throwable $e) {
    http_response_code(503); 
    exit('Database unavailable: ' . htmlspecialchars($e->getMessage())); 
}
if (PHP_SAPI !== 'cli') {
    $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
}
function esc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function logged(): bool { return !empty($_SESSION['user']); }
function csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(403); exit('Invalid request. Refresh and try again.'); } }
function urlSafe(string $url): string { $p=parse_url($url); return in_array(strtolower($p['scheme']??''), ['http','https'],true) && !empty($p['host']) ? $url : ''; }
function saveConfigValues(string $configPath, array &$config, array $updates): bool {
 if (!is_file($configPath) || !is_writable($configPath)) return false;
 $merged = array_merge($config, $updates);
 $content = "<?php\n// MeraDomain Lead Studio private configuration.\nreturn " . var_export($merged, true) . ";\n";
 if (@file_put_contents($configPath, $content, LOCK_EX) === false) return false;
 $config = $merged;
 return true;
}
function addLead(PDO $db, array $l): bool {
 $website=urlSafe(trim((string)($l['website']??'')));
 $company=trim((string)($l['company']??''));
 if (!$website || !$company) return false;
 $host=strtolower(preg_replace('/^www\./i','',(string)parse_url($website,PHP_URL_HOST)));
 $q=$db->query('SELECT website FROM leads');
 foreach($q as $row) if(strtolower(preg_replace('/^www\./i','',(string)parse_url($row['website'],PHP_URL_HOST)))===$host) return false;
 $sources=$l['sources']??[];
 if(is_string($sources)) $sources=preg_split('/\r?\n/', $sources);
 $sources=array_values(array_filter(array_map(fn($x)=>is_string($x)?urlSafe($x):'', is_array($sources)?$sources:[])));
 $q=$db->prepare('INSERT INTO leads (company,website,country,industry,offer,evidence,opportunity,sources,score,status,notes,followup,created,contact_email,contact_phone,decision_maker,audit_summary,email_subject,email_body,whatsapp_msg) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
 $q->execute([
  mb_substr($company,0,240),
  mb_substr($website,0,1000),
  mb_substr((string)($l['country']??''),0,120),
  mb_substr((string)($l['industry']??''),0,240),
  mb_substr((string)($l['offer']??'Website design and development'),0,240),
  mb_substr((string)($l['evidence']??''),0,10000),
  mb_substr((string)($l['opportunity']??''),0,10000),
  json_encode($sources),
  max(0,min(100,(int)($l['score']??0))),
  'New',
  '',
  '',
  gmdate('c'),
  mb_substr(trim((string)($l['contact_email']??'')),0,255),
  mb_substr(trim((string)($l['contact_phone']??'')),0,100),
  mb_substr(trim((string)($l['decision_maker']??'')),0,240),
  mb_substr((string)($l['audit_summary']??''),0,5000),
  mb_substr((string)($l['email_subject']??''),0,300),
  mb_substr((string)($l['email_body']??''),0,10000),
  mb_substr((string)($l['whatsapp_msg']??''),0,4000)
 ]);
 return true;
}

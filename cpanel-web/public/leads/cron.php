<?php
/**
 * MeraDomain Lead Studio - Automated Enrichment & Outreach Cron Runner
 * Schedule in cPanel Cron Jobs (e.g., every hour):
 * 0 * * * * /usr/local/bin/php -q /home4/hatkev6t/social.meradomain.in/leads/cron.php > /dev/null 2>&1
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/engine.php';

if (PHP_SAPI !== 'cli') {
    $secret = (string)($config['cron_secret'] ?? '');
    $given = (string)($_GET['secret'] ?? $_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    if (!$secret || !hash_equals($secret, $given)) {
        http_response_code(403);
        exit('Forbidden');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

echo '[' . gmdate('c') . "] Starting Lead Studio automation run...\n";

// 1. Auto-enrich up to 5 New leads
$newLeads = $db->query("SELECT id, company FROM leads WHERE status = 'New' ORDER BY score DESC, id ASC LIMIT 5")->fetchAll();
foreach ($newLeads as $row) {
    $res = enrichLead($db, $config, (int)$row['id']);
    echo "  [ENRICH] #{$row['id']} {$row['company']}: " . ($res['message'] ?? $res['error'] ?? 'done') . "\n";
}

// 2. Send initial email to up to 5 Reviewed leads with valid email
$readyLeads = $db->query("SELECT id, company FROM leads WHERE status = 'Reviewed' AND contact_email != '' AND outreach_sent_at = '' ORDER BY score DESC, id ASC LIMIT 5")->fetchAll();
foreach ($readyLeads as $row) {
    $res = sendOutreachEmail($db, $config, (int)$row['id'], false);
    echo "  [EMAIL-1] #{$row['id']} {$row['company']}: " . ($res['message'] ?? $res['error'] ?? 'done') . "\n";
}

// 3. Send automated Day-3 follow-up email (max 2 follow-ups) to Contacted leads due today
$today = gmdate('Y-m-d');
$stmt = $db->prepare("SELECT id, company FROM leads WHERE status = 'Contacted' AND contact_email != '' AND followup != '' AND followup <= ? AND followup_count < 2 ORDER BY followup ASC LIMIT 5");
$stmt->execute([$today]);
foreach ($stmt->fetchAll() as $row) {
    $res = sendOutreachEmail($db, $config, (int)$row['id'], true);
    echo "  [FOLLOWUP] #{$row['id']} {$row['company']}: " . ($res['message'] ?? $res['error'] ?? 'done') . "\n";
}

echo '[' . gmdate('c') . "] Automation run finished.\n";

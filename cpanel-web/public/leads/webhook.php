<?php
/**
 * Inbound Webhook for Automated Reply Verification (WhatsApp Cloud API & Email Hooks)
 * URL: https://social.meradomain.in/leads/webhook.php
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/engine.php';

// 1. Meta WhatsApp Cloud API Verification Challenge
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['hub_mode'])) {
    $verifyToken = (string)($config['wa_verify_token'] ?? $config['cron_secret'] ?? 'meradomain_wa_verify');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals($verifyToken, (string)($_GET['hub_verify_token'] ?? ''))) {
        echo (string)($_GET['hub_challenge'] ?? '');
        exit;
    }
    http_response_code(403);
    exit('Verification failed');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST required');
}

header('Content-Type: application/json');
$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '', true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

// 2. Meta WhatsApp Cloud API Inbound Message
if (!empty($payload['entry'][0]['changes'][0]['value']['messages'][0])) {
    $msg = $payload['entry'][0]['changes'][0]['value']['messages'][0];
    $fromDigits = normalizePhone((string)($msg['from'] ?? ''));
    $text = trim((string)($msg['text']['body'] ?? $msg['button']['text'] ?? ''));
    if ($fromDigits && $text) {
        $q = $db->query("SELECT id, contact_phone FROM leads WHERE contact_phone != ''");
        foreach ($q as $row) {
            $stored = normalizePhone((string)$row['contact_phone']);
            if ($stored && (str_ends_with($stored, substr($fromDigits, -10)) || str_ends_with($fromDigits, substr($stored, -10)))) {
                $res = verifyLeadReply($db, $config, (int)$row['id'], $text);
                echo json_encode(['handled' => true, 'channel' => 'whatsapp', 'result' => $res]);
                exit;
            }
        }
    }
    echo json_encode(['handled' => false, 'reason' => 'No matching lead phone']);
    exit;
}

// 3. Generic Email / Automation Inbound Webhook (requires secret header or query)
$secret = (string)($config['cron_secret'] ?? '');
$given = (string)($_GET['secret'] ?? $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '');
if ($secret && !hash_equals($secret, $given)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$senderEmail = strtolower(trim((string)($payload['from_email'] ?? $payload['email'] ?? '')));
$replyText = trim((string)($payload['text'] ?? $payload['body'] ?? ''));
if ($senderEmail && $replyText) {
    $q = $db->prepare('SELECT id FROM leads WHERE LOWER(contact_email) = ? LIMIT 1');
    $q->execute([$senderEmail]);
    $leadId = (int)$q->fetchColumn();
    if ($leadId) {
        $res = verifyLeadReply($db, $config, $leadId, $replyText);
        echo json_encode(['handled' => true, 'channel' => 'email', 'result' => $res]);
        exit;
    }
}

echo json_encode(['handled' => false]);

<?php
declare(strict_types=1);

/**
 * MeraDomain Lead Studio Automation Engine
 * Handles website crawling, contact extraction, AI personalization,
 * Email & WhatsApp Cloud API outreach, and Verified Call-Ready gating.
 */

function normalizePhone(string $raw): string {
    $digits = preg_replace('/\D+/', '', $raw);
    if (strlen($digits) === 10 && preg_match('/^[6-9]/', $digits)) {
        return '91' . $digits;
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        return '91' . substr($digits, 1);
    }
    if (strlen($digits) >= 10 && strlen($digits) <= 15) {
        return $digits;
    }
    return '';
}

function fetchPageInfo(string $url): array {
    $start = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING => '',
    ]);
    $html = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $sslOk = true;
    if ($html === false && in_array($errno, [35, 51, 58, 60, 77, 83], true)) {
        $sslOk = false;
        $ch2 = curl_init($url);
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; MeraDomainAudit/1.0)',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_ENCODING => '',
        ]);
        $html = curl_exec($ch2);
        $code = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        $err = curl_error($ch2);
        curl_close($ch2);
    }

    return [
        'status' => $code,
        'time_ms' => (int)round((microtime(true) - $start) * 1000),
        'html' => is_string($html) ? $html : '',
        'ssl_ok' => $sslOk,
        'error' => $err,
    ];
}

function extractContactsFromHtml(string $html, string $siteHost): array {
    $emails = [];
    $phones = [];

    // 1. High-confidence mailto links
    if (preg_match_all('/mailto:([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,10})/i', $html, $m)) {
        foreach ($m[1] as $e) { $emails[] = strtolower(trim($e)); }
    }
    // 2. Visible/HTML email scan
    if (preg_match_all('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,10}/', strip_tags(str_replace(['<', '>'], [' <', '> '], $html)), $m)) {
        foreach ($m[0] as $e) { $emails[] = strtolower(trim($e)); }
    }

    $noiseDomains = ['example.com', 'domain.com', 'sentry.io', 'wixpress.com', 'w3.org', 'schema.org', 'googleapis.com', 'yourdomain.com', 'email.com'];
    $badExt = '/\.(png|jpe?g|gif|svg|webp|ico|css|js|woff2?|ttf|pdf|mp4)$/i';
    $cleanEmails = [];
    foreach (array_unique($emails) as $e) {
        if (preg_match($badExt, $e)) continue;
        $parts = explode('@', $e);
        if (count($parts) !== 2) continue;
        $dom = $parts[1];
        $skip = false;
        foreach ($noiseDomains as $nd) {
            if (str_contains($dom, $nd)) { $skip = true; break; }
        }
        if ($skip) continue;
        $cleanEmails[] = $e;
    }

    // Prioritize domain-matched or standard business prefixes
    usort($cleanEmails, function ($a, $b) use ($siteHost) {
        $scoreFn = function ($em) use ($siteHost) {
            $s = 0;
            if ($siteHost && str_contains($em, $siteHost)) $s += 10;
            if (preg_match('/^(info|sales|contact|hello|enquiry|inquiries|business|marketing|support)@/i', $em)) $s += 5;
            return $s;
        };
        return $scoreFn($b) <=> $scoreFn($a);
    });

    // 3. WhatsApp / tel links
    if (preg_match_all('/(?:wa\.me\/|api\.whatsapp\.com\/send\?phone=|tel:)([+\d\s\-().]{8,22})/i', $html, $pm)) {
        foreach ($pm[1] as $raw) {
            $n = normalizePhone($raw);
            if ($n) $phones[] = $n;
        }
    }
    // 4. Text phone regex (+91 or 10-digit Indian mobile)
    $plain = preg_replace('/\s+/', ' ', strip_tags($html));
    if (preg_match_all('/(?:\+91[\s\-]?|0)?([6-9]\d{4}[\s\-]?\d{5})/', $plain, $pm2)) {
        foreach ($pm2[0] as $raw) {
            $n = normalizePhone($raw);
            if ($n) $phones[] = $n;
        }
    }

    return [
        'emails' => array_values(array_unique($cleanEmails)),
        'phones' => array_values(array_unique($phones)),
    ];
}

function crawlAndAuditLead(array $lead): array {
    $url = trim((string)($lead['website'] ?? ''));
    $parsed = parse_url($url);
    $scheme = $parsed['scheme'] ?? 'https';
    $host = $parsed['host'] ?? '';
    $base = $host ? "$scheme://$host" : '';
    $siteHost = strtolower(preg_replace('/^www\./i', '', $host));

    $home = fetchPageInfo($url);
    $html = $home['html'];
    $found = $html ? extractContactsFromHtml($html, $siteHost) : ['emails' => [], 'phones' => []];

    // Check /contact pages if email or phone still missing
    if ($base && (empty($found['emails']) || empty($found['phones']))) {
        $contactUrls = [];
        if ($html && preg_match_all('/href=["\']([^"\']*(?:contact|about|reach|enquir)[^"\']*)["\']/i', $html, $lm)) {
            foreach ($lm[1] as $href) {
                if (str_starts_with($href, 'mailto:') || str_starts_with($href, 'tel:') || str_starts_with($href, 'javascript:')) continue;
                if (str_starts_with($href, 'http')) {
                    if (str_contains(strtolower($href), $siteHost)) $contactUrls[] = $href;
                } elseif (str_starts_with($href, '/')) {
                    $contactUrls[] = $base . $href;
                } else {
                    $contactUrls[] = $base . '/' . ltrim($href, '/');
                }
            }
        }
        $contactUrls[] = $base . '/contact';
        $contactUrls[] = $base . '/contact-us';
        $contactUrls = array_slice(array_values(array_unique($contactUrls)), 0, 3);

        foreach ($contactUrls as $cu) {
            $sub = fetchPageInfo($cu);
            if ($sub['html']) {
                $subFound = extractContactsFromHtml($sub['html'], $siteHost);
                $found['emails'] = array_values(array_unique(array_merge($found['emails'], $subFound['emails'])));
                $found['phones'] = array_values(array_unique(array_merge($found['phones'], $subFound['phones'])));
                if (!empty($found['emails']) && !empty($found['phones'])) break;
            }
        }
    }

    // Website Technical Audit Findings
    $issues = [];
    if ($home['status'] === 0 || $home['status'] >= 400) {
        $issues[] = "Site returned HTTP {$home['status']}";
    } else {
        if (!str_starts_with(strtolower($url), 'https://') || !$home['ssl_ok']) {
            $issues[] = 'Missing or invalid HTTPS SSL certificate';
        }
        if ($home['time_ms'] > 2500) {
            $issues[] = "Slow server response ({$home['time_ms']} ms)";
        }
        if ($html && stripos($html, 'name="viewport"') === false && stripos($html, "name='viewport'") === false) {
            $issues[] = 'Missing mobile viewport meta tag';
        }
        if ($html && stripos($html, 'wa.me/') === false && stripos($html, 'whatsapp') === false) {
            $issues[] = 'No direct WhatsApp enquiry widget detected';
        }
        if ($html && preg_match('/©\s*(201[0-9]|202[0-3])\b/', $html, $ym)) {
            $issues[] = "Outdated copyright year ({$ym[1]})";
        }
    }
    if (empty($issues)) {
        $issues[] = "Site loads in {$home['time_ms']} ms; opportunity to upgrade lead capture & automation";
    }

    return [
        'email' => $found['emails'][0] ?? '',
        'phone' => $found['phones'][0] ?? '',
        'audit_summary' => implode(' · ', $issues),
        'http_status' => $home['status'],
        'time_ms' => $home['time_ms'],
    ];
}

function callOpenAiText(array $config, string $prompt, bool $useWebSearch = false): ?array {
    if (empty($config['openai_key']) || !extension_loaded('curl')) return null;
    $body = [
        'model' => $config['model'] ?? 'gpt-4.1-mini',
        'max_output_tokens' => 900,
        'store' => false,
        'input' => $prompt,
    ];
    if ($useWebSearch) {
        $body['tools'] = [['type' => 'web_search']];
        $body['tool_choice'] = 'auto';
        $body['max_tool_calls'] = 2;
    }
    $ch = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['openai_key'],
            'Content-Type: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode($body),
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code !== 200) return null;

    $r = json_decode($raw, true);
    $text = '';
    foreach ($r['output'] ?? [] as $item) {
        foreach ($item['content'] ?? [] as $c) {
            if (($c['type'] ?? '') === 'output_text') $text .= $c['text'];
        }
    }
    if (preg_match('/\{[\s\S]*\}/', $text, $m)) {
        $parsed = json_decode($m[0], true);
        if (is_array($parsed)) return $parsed;
    }
    return null;
}

function enrichLead(PDO $db, array $config, int $leadId): array {
    $q = $db->prepare('SELECT * FROM leads WHERE id = ?');
    $q->execute([$leadId]);
    $lead = $q->fetch();
    if (!$lead) return ['ok' => false, 'error' => 'Lead not found.'];

    $crawl = crawlAndAuditLead($lead);
    $email = $lead['contact_email'] ?: $crawl['email'];
    $phone = $lead['contact_phone'] ?: $crawl['phone'];
    $audit = $crawl['audit_summary'];

    $offer = $lead['offer'] ?: 'Website design and development';
    if (!preg_match('/(website|software|ai automation)/i', $offer)) {
        $offer = 'Website design and development';
    }

    $needSearch = (empty($email) || empty($phone));
    $prompt = "You are Vipin Wadhwa from MeraDomain (https://meradomain.in), a web engineering & AI automation studio in New Delhi.\n"
        . "Prospect: {$lead['company']} ({$lead['website']}), Country: {$lead['country']}, Industry: {$lead['industry']}.\n"
        . "Known Evidence: {$lead['evidence']}\n"
        . "Live Technical Audit: {$audit}\n"
        . "Current Found Email: " . ($email ?: 'NONE') . ", Found Phone: " . ($phone ?: 'NONE') . "\n"
        . "MeraDomain Service to Pitch: {$offer}\n\n"
        . "Tasks:\n"
        . "1. " . ($needSearch ? "Use web search on their official website/public business pages to find their real public email or phone if missing. Never guess personal emails." : "Keep the verified email/phone.") . "\n"
        . "2. Identify the best decision-maker title (e.g., Founder / Managing Director / Sales Head).\n"
        . "3. Write a concise, natural, high-converting cold email (subject <= 55 chars, body 60-90 words) referencing ONE concrete detail from their site/audit and offering a quick 10-min walkthrough. Sign off as: Vipin Wadhwa, MeraDomain (meradomain.in).\n"
        . "4. Write a short 2-sentence WhatsApp message for the same lead.\n"
        . "Return ONLY JSON: {\"contact_email\":\"\",\"contact_phone\":\"\",\"decision_maker\":\"\",\"email_subject\":\"\",\"email_body\":\"\",\"whatsapp_msg\":\"\"}";

    $ai = callOpenAiText($config, $prompt, $needSearch);

    if ($ai) {
        if (!$email && !empty($ai['contact_email']) && filter_var(trim($ai['contact_email']), FILTER_VALIDATE_EMAIL)) {
            $email = strtolower(trim($ai['contact_email']));
        }
        if (!$phone && !empty($ai['contact_phone'])) {
            $phone = normalizePhone((string)$ai['contact_phone']);
        }
        $dm = trim((string)($ai['decision_maker'] ?? 'Director / Business Owner'));
        $subj = trim((string)($ai['email_subject'] ?? ''));
        $body = trim((string)($ai['email_body'] ?? ''));
        $wa = trim((string)($ai['whatsapp_msg'] ?? ''));
    } else {
        $dm = $lead['decision_maker'] ?: 'Founder / Sales Head';
        $subj = "Quick idea for {$lead['company']}'s website";
        $body = "Hi Team at {$lead['company']},\n\n"
            . "I was reviewing {$lead['website']} and noticed a few quick wins ({$audit}). "
            . "At MeraDomain (meradomain.in), we help {$lead['industry']} businesses modernize with {$offer} to capture more direct enquiries.\n\n"
            . "Would you be open to a quick 2-minute overview of what we spotted?\n\n"
            . "Best regards,\nVipin Wadhwa\nMeraDomain · https://meradomain.in";
        $wa = "Hi {$lead['company']} team, Vipin here from MeraDomain (meradomain.in). I noticed {$audit} on your website — open to a quick 2-min suggestion on capturing more B2B enquiries?";
    }

    $newStatus = ($lead['status'] === 'New') ? 'Reviewed' : $lead['status'];
    $upd = $db->prepare('UPDATE leads SET contact_email=?, contact_phone=?, decision_maker=?, audit_summary=?, email_subject=?, email_body=?, whatsapp_msg=?, offer=?, status=? WHERE id=?');
    $upd->execute([
        mb_substr($email, 0, 255),
        mb_substr($phone, 0, 100),
        mb_substr($dm, 0, 240),
        mb_substr($audit, 0, 5000),
        mb_substr($subj, 0, 300),
        mb_substr($body, 0, 10000),
        mb_substr($wa, 0, 4000),
        $offer,
        $newStatus,
        $leadId
    ]);

    return [
        'ok' => true,
        'id' => $leadId,
        'company' => $lead['company'],
        'contact_email' => $email,
        'contact_phone' => $phone,
        'audit_summary' => $audit,
        'status' => $newStatus,
        'message' => $email
            ? "Enriched {$lead['company']}: found {$email}" . ($phone ? " & {$phone}" : '')
            : "Audited {$lead['company']} (no public email found — check website or add manually)"
    ];
}

function sendViaSmtp(array $config, string $to, string $subject, string $body, string $fromEmail, string $fromName): array {
    $host = trim((string)($config['smtp_host'] ?? ''));
    $port = (int)($config['smtp_port'] ?? 465);
    $user = trim((string)($config['smtp_user'] ?? ''));
    $pass = (string)($config['smtp_pass'] ?? '');
    if (!$host || !$user || !$pass) return ['ok' => false, 'error' => 'SMTP credentials incomplete.'];

    $proto = ($port === 465) ? 'ssl://' : 'tcp://';
    $fp = @stream_socket_client($proto . $host . ':' . $port, $errno, $errstr, 12);
    if (!$fp) return ['ok' => false, 'error' => "SMTP connect failed: $errstr ($errno)"];
    stream_set_timeout($fp, 12);

    $read = function () use ($fp) {
        $out = '';
        while ($line = fgets($fp, 515)) {
            $out .= $line;
            if (substr($line, 3, 1) === ' ') break;
        }
        return $out;
    };
    $cmd = function (string $c) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        return $read();
    };

    $greet = $read();
    if (!str_starts_with($greet, '220')) { fclose($fp); return ['ok' => false, 'error' => "SMTP greeting error: $greet"]; }
    $ehlo = $cmd('EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'social.meradomain.in'));
    if ($port === 587 && str_contains($ehlo, 'STARTTLS')) {
        $tls = $cmd('STARTTLS');
        if (!str_starts_with($tls, '220') || !@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return ['ok' => false, 'error' => 'SMTP STARTTLS failed'];
        }
        $cmd('EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'social.meradomain.in'));
    }

    $cmd('AUTH LOGIN');
    $cmd(base64_encode($user));
    $authResp = $cmd(base64_encode($pass));
    if (!str_starts_with($authResp, '235')) { fclose($fp); return ['ok' => false, 'error' => "SMTP auth failed: $authResp"]; }

    $r1 = $cmd("MAIL FROM:<{$fromEmail}>");
    $r2 = $cmd("RCPT TO:<{$to}>");
    $r3 = $cmd('DATA');
    if (!str_starts_with($r1, '250') || !str_starts_with($r2, '250') || !str_starts_with($r3, '354')) {
        fclose($fp);
        return ['ok' => false, 'error' => "SMTP transfer error: $r1 $r2 $r3"];
    }

    $encSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $msg = "From: {$fromName} <{$fromEmail}>\r\n"
        . "To: <{$to}>\r\n"
        . "Reply-To: {$fromEmail}\r\n"
        . "Subject: {$encSubj}\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
        . str_replace("\n.", "\n..", str_replace(["\r\n", "\r"], "\n", $body)) . "\r\n.";
    $done = $cmd($msg);
    $cmd('QUIT');
    fclose($fp);

    return str_starts_with($done, '250')
        ? ['ok' => true, 'info' => trim($done)]
        : ['ok' => false, 'error' => "SMTP DATA rejected: $done"];
}

function dispatchEmail(array $config, string $to, string $subject, string $body): array {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Invalid recipient email address.'];
    }
    $provider = $config['email_provider'] ?? 'cpanel';
    $fromEmail = trim((string)($config['from_email'] ?? 'hello@meradomain.in'));
    $fromName = trim((string)($config['from_name'] ?? 'Vipin Wadhwa · MeraDomain'));

    if ($provider === 'resend' && !empty($config['resend_api_key'])) {
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $config['resend_api_key'],
                'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'from' => "{$fromName} <{$fromEmail}>",
                'to' => [$to],
                'reply_to' => $fromEmail,
                'subject' => $subject,
                'text' => $body
            ])
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw !== false && $code >= 200 && $code < 300) {
            return ['ok' => true, 'info' => "Resend HTTP $code: $raw"];
        }
        return ['ok' => false, 'error' => $err ?: "Resend HTTP $code: $raw"];
    }

    if ($provider === 'smtp') {
        return sendViaSmtp($config, $to, $subject, $body, $fromEmail, $fromName);
    }

    // Default: cPanel native PHP mail()
    $encSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers = implode("\r\n", [
        "From: {$fromName} <{$fromEmail}>",
        "Reply-To: {$fromEmail}",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: MeraDomain-LeadStudio/2.0'
    ]);
    $sent = @mail($to, $encSubj, $body, $headers, "-f{$fromEmail}");
    if (!$sent) {
        $sent = @mail($to, $encSubj, $body, $headers);
    }
    return $sent
        ? ['ok' => true, 'info' => 'Sent via cPanel local MTA']
        : ['ok' => false, 'error' => 'cPanel PHP mail() returned false. Configure Resend or SMTP in Automation Settings.'];
}

function logOutreach(PDO $db, int $leadId, string $channel, string $recipient, string $subject, string $message, string $status, string $resp): void {
    $q = $db->prepare('INSERT INTO outreach_logs (lead_id,channel,recipient,subject,message,status,provider_response,created) VALUES (?,?,?,?,?,?,?,?)');
    $q->execute([$leadId, $channel, mb_substr($recipient, 0, 255), mb_substr($subject, 0, 300), $message, $status, mb_substr($resp, 0, 2000), gmdate('c')]);
}

function sendOutreachEmail(PDO $db, array $config, int $leadId, bool $isFollowup = false): array {
    $q = $db->prepare('SELECT * FROM leads WHERE id = ?');
    $q->execute([$leadId]);
    $lead = $q->fetch();
    if (!$lead) return ['ok' => false, 'error' => 'Lead not found.'];
    if (in_array($lead['status'], ['Won', 'Lost', 'Do not contact', 'Verified Response (Call Ready)'], true)) {
        return ['ok' => false, 'error' => "Skipped {$lead['company']} (stage is {$lead['status']})."];
    }
    $to = trim((string)$lead['contact_email']);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => "No valid email for {$lead['company']}. Run Enrich first or enter an email."];
    }

    $subject = trim((string)$lead['email_subject']) ?: "Quick idea for {$lead['company']}";
    $body = trim((string)$lead['email_body']);
    if (!$body) {
        $offer = $lead['offer'] ?: 'Website design and development';
        $body = "Hi Team at {$lead['company']},\n\n"
            . "I noticed {$lead['website']} and wanted to share a quick suggestion around {$offer} to help capture more B2B enquiries.\n\n"
            . "Open to a brief 2-minute overview?\n\nBest,\nVipin Wadhwa\nMeraDomain · https://meradomain.in";
    }

    if ($isFollowup) {
        $subject = str_starts_with(strtolower($subject), 're:') ? $subject : "Re: $subject";
        $body = "Hi Team at {$lead['company']},\n\nJust following up briefly on my note below — would you like me to share 2 quick improvement ideas for {$lead['website']}?\n\nBest,\nVipin Wadhwa\nMeraDomain · https://meradomain.in";
    }

    $res = dispatchEmail($config, $to, $subject, $body);
    logOutreach($db, $leadId, $isFollowup ? 'email_followup' : 'email', $to, $subject, $body, $res['ok'] ? 'SENT' : 'FAILED', $res['ok'] ? $res['info'] : $res['error']);

    if (!$res['ok']) {
        return ['ok' => false, 'error' => $res['error']];
    }

    $newChannel = ($lead['outreach_channel'] === 'whatsapp') ? 'both' : 'email';
    $nextFollowup = gmdate('Y-m-d', strtotime('+3 days'));
    $newCount = $isFollowup ? ((int)$lead['followup_count'] + 1) : (int)$lead['followup_count'];
    $upd = $db->prepare("UPDATE leads SET status='Contacted', outreach_channel=?, outreach_sent_at=?, followup=?, followup_count=? WHERE id=?");
    $upd->execute([$newChannel, gmdate('c'), $nextFollowup, $newCount, $leadId]);

    return [
        'ok' => true,
        'id' => $leadId,
        'recipient' => $to,
        'message' => ($isFollowup ? 'Follow-up email' : 'Email') . " sent to {$to} ({$lead['company']})."
    ];
}

function sendWhatsAppMessage(PDO $db, array $config, int $leadId): array {
    $q = $db->prepare('SELECT * FROM leads WHERE id = ?');
    $q->execute([$leadId]);
    $lead = $q->fetch();
    if (!$lead) return ['ok' => false, 'error' => 'Lead not found.'];

    $phoneId = trim((string)($config['wa_phone_number_id'] ?? ''));
    $token = trim((string)($config['wa_access_token'] ?? ''));
    if (!$phoneId || !$token) {
        return ['ok' => false, 'error' => 'WhatsApp Cloud API credentials not added yet. Add Phone Number ID & Token in Automation Settings once Meta approves.'];
    }

    $phone = normalizePhone((string)$lead['contact_phone']);
    if (!$phone) {
        return ['ok' => false, 'error' => "No valid phone/WhatsApp number for {$lead['company']}."];
    }

    $msgText = trim((string)$lead['whatsapp_msg']) ?: "Hi {$lead['company']} team, Vipin from MeraDomain (meradomain.in). Would you be open to a quick suggestion for your website?";
    $tpl = trim((string)($config['wa_template_name'] ?? ''));

    if ($tpl) {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $phone,
            'type' => 'template',
            'template' => [
                'name' => $tpl,
                'language' => ['code' => $config['wa_template_lang'] ?? 'en'],
            ]
        ];
    } else {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $phone,
            'type' => 'text',
            'text' => ['body' => $msgText]
        ];
    }

    $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode($payload)
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $ok = ($raw !== false && $code >= 200 && $code < 300);
    logOutreach($db, $leadId, 'whatsapp', $phone, $tpl ?: 'text', $msgText, $ok ? 'SENT' : 'FAILED', $ok ? (string)$raw : ($err ?: "HTTP $code: $raw"));

    if (!$ok) {
        return ['ok' => false, 'error' => 'WhatsApp API error: ' . ($err ?: "HTTP $code $raw")];
    }

    $newChannel = ($lead['outreach_channel'] === 'email') ? 'both' : 'whatsapp';
    $upd = $db->prepare("UPDATE leads SET status='Contacted', outreach_channel=?, outreach_sent_at=? WHERE id=?");
    $upd->execute([$newChannel, gmdate('c'), $leadId]);

    return ['ok' => true, 'message' => "WhatsApp message dispatched to {$phone} ({$lead['company']})."];
}

function sendCallReadyAlert(array $config, array $lead, string $replyText): array {
    $results = [];
    $company = $lead['company'] ?? 'Prospect';
    $phone = $lead['contact_phone'] ?: 'Not extracted yet';
    $email = $lead['contact_email'] ?: 'N/A';
    $site = $lead['website'] ?? '';

    $title = "CALL READY: {$company} Verified Interest!";
    $bodyText = "Prospect: {$company}\nPhone: {$phone}\nEmail: {$email}\nWebsite: {$site}\nOffer: {$lead['offer']}\n\nReply Received:\n\"{$replyText}\"\n\nAction: Call this prospect now from Lead Studio.";

    $alertEmail = trim((string)($config['alert_email'] ?? ''));
    if ($alertEmail && filter_var($alertEmail, FILTER_VALIDATE_EMAIL)) {
        $results['email'] = dispatchEmail($config, $alertEmail, $title, $bodyText);
    }

    $tgToken = trim((string)($config['telegram_bot_token'] ?? ''));
    $tgChat = trim((string)($config['telegram_chat_id'] ?? ''));
    if ($tgToken && $tgChat) {
        $ch = curl_init("https://api.telegram.org/bot{$tgToken}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'chat_id' => $tgChat,
                'text' => "📞 *{$title}*\n\n{$bodyText}"
            ])
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $results['telegram'] = ['ok' => ($code === 200), 'raw' => $raw];
    }

    return $results;
}

function verifyLeadReply(PDO $db, array $config, int $leadId, string $replyText): array {
    $q = $db->prepare('SELECT * FROM leads WHERE id = ?');
    $q->execute([$leadId]);
    $lead = $q->fetch();
    if (!$lead) return ['ok' => false, 'error' => 'Lead not found.'];

    $replyText = trim($replyText);
    if ($replyText === '') return ['ok' => false, 'error' => 'Enter the prospect reply text first.'];
    $lower = strtolower($replyText);

    $classification = 'AMBIGUOUS';
    $optOutWords = ['unsubscribe', 'stop', 'not interested', 'no thanks', 'no thank you', 'remove me', "don't contact", 'dont contact', 'spam', 'wrong email', 'wrong number'];
    $oooWords = ['out of office', 'auto-reply', 'automatic reply', 'vacation', 'away from'];
    $posWords = ['yes', 'interested', 'tell me more', 'how much', 'cost', 'price', 'pricing', 'quote', 'quotation', 'proposal', 'call me', 'call us', 'schedule', 'meeting', 'details', 'share', 'send', 'portfolio', 'let us talk', "let's talk", 'sure'];

    $matchedOptOut = false;
    foreach ($optOutWords as $w) { if (str_contains($lower, $w)) { $matchedOptOut = true; break; } }

    $matchedOoo = false;
    foreach ($oooWords as $w) { if (str_contains($lower, $w)) { $matchedOoo = true; break; } }

    if ($matchedOptOut) {
        $classification = 'OPT_OUT';
    } elseif ($matchedOoo) {
        $classification = 'AMBIGUOUS';
    } else {
        // Ask AI if available for nuanced intent classification
        $ai = callOpenAiText($config, "Classify this prospect reply to a B2B web/AI services email.\nReply: \"{$replyText}\"\nReturn ONLY JSON: {\"intent\":\"POSITIVE_INTEREST\" | \"OPT_OUT\" | \"AMBIGUOUS\", \"reason\":\"short summary\"}", false);
        if ($ai && !empty($ai['intent']) && in_array($ai['intent'], ['POSITIVE_INTEREST', 'OPT_OUT', 'AMBIGUOUS'], true)) {
            $classification = $ai['intent'];
        } else {
            foreach ($posWords as $w) { if (str_contains($lower, $w)) { $classification = 'POSITIVE_INTEREST'; break; } }
        }
    }

    $notes = trim((string)$lead['notes']);
    $stamp = gmdate('Y-m-d H:i') . ' UTC';

    if ($classification === 'OPT_OUT') {
        $newNotes = trim($notes . "\n[{$stamp} OPT-OUT] {$replyText}");
        $db->prepare("UPDATE leads SET status='Do not contact', reply_text=?, notes=? WHERE id=?")->execute([$replyText, $newNotes, $leadId]);
        return ['ok' => true, 'call_ready' => false, 'status' => 'Do not contact', 'message' => "{$lead['company']} opted out — marked Do not contact."];
    }

    if ($classification === 'POSITIVE_INTEREST') {
        $newNotes = trim($notes . "\n[{$stamp} VERIFIED CALL READY] {$replyText}");
        $now = gmdate('c');
        $db->prepare("UPDATE leads SET status='Verified Response (Call Ready)', reply_text=?, verified_at=?, notes=?, followup=? WHERE id=?")
            ->execute([$replyText, $now, $newNotes, gmdate('Y-m-d'), $leadId]);
        $alerts = sendCallReadyAlert($config, $lead, $replyText);
        return [
            'ok' => true,
            'call_ready' => true,
            'status' => 'Verified Response (Call Ready)',
            'alerts' => $alerts,
            'message' => "VERIFIED CALL READY! {$lead['company']} moved to Call Ready queue" . (!empty($alerts) ? ' and alert dispatched.' : '.')
        ];
    }

    $newNotes = trim($notes . "\n[{$stamp} REPLY] {$replyText}");
    $db->prepare("UPDATE leads SET status='Replied', reply_text=?, notes=? WHERE id=?")->execute([$replyText, $newNotes, $leadId]);
    return ['ok' => true, 'call_ready' => false, 'status' => 'Replied', 'message' => "Reply logged for {$lead['company']} (needs clarification before calling)."];
}

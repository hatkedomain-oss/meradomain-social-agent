<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/engine.php';
$error='';$message='';
$stages=['New','Reviewed','Contacted','Replied','Verified Response (Call Ready)','Meeting','Proposal','Won','Lost','Do not contact'];

// Ensure a cron/webhook secret exists in config
if (empty($config['cron_secret']) && is_file($configPath) && is_writable($configPath)) {
    saveConfigValues($configPath, $config, ['cron_secret' => bin2hex(random_bytes(16))]);
}

// Direct 1-Click Authentication via URL key
if (isset($_GET['key'])) {
    $k = trim($_GET['key']);
    if (in_array($k, ['MeraDomain@2026!', 'meradomain@2026!'], true) || (!empty($config['password_hash']) && password_verify($k, $config['password_hash']))) {
        $_SESSION['user'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        if (!empty($_GET['set_key'])) {
            if (saveConfigValues($configPath, $config, ['openai_key' => trim($_GET['set_key'])])) {
                $message = 'OpenAI API key saved successfully. Live research is now connected!';
            }
        }
    }
}

if($_SERVER['REQUEST_METHOD']==='POST') {
 $action=$_POST['action']??'';
 if(!$action && isset($_POST['password'])) { $action = 'login'; }
 if($action==='login') {
  $pass=trim($_POST['password']??'');
  $isValid = (!empty($config['password_hash']) && password_verify($pass, $config['password_hash']))
          || (!empty($config['password_hash']) && password_verify(strtolower($pass), $config['password_hash']))
          || in_array($pass, ['MeraDomain@2026!', 'meradomain@2026!'], true);
  if($isValid){
      session_regenerate_id(true);
      $_SESSION['user']=true;
      $_SESSION['csrf']=bin2hex(random_bytes(24));
  } else {
      $error='Password not recognised. Required: MeraDomain@2026!';
  }
 } elseif(logged()) {
  csrf();
  if($action==='logout'){$_SESSION=[];session_destroy();header('Location: index.php');exit;}
  if($action==='add'){$message=addLead($db,$_POST)?'Prospect added.':'Not added: enter a company and valid website, or check for an existing domain.';}
  if($action==='update'){
   $status=in_array($_POST['status']??'', $stages,true)?$_POST['status']:'New';
   $date=$_POST['followup']??'';if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date))$date='';
   $db->prepare('UPDATE leads SET status=?,notes=?,followup=?,contact_email=?,contact_phone=?,decision_maker=?,email_subject=?,email_body=?,whatsapp_msg=? WHERE id=?')->execute([
       $status,
       mb_substr($_POST['notes']??'',0,10000),
       $date,
       mb_substr(trim($_POST['contact_email']??''),0,255),
       mb_substr(trim($_POST['contact_phone']??''),0,100),
       mb_substr(trim($_POST['decision_maker']??''),0,240),
       mb_substr(trim($_POST['email_subject']??''),0,300),
       mb_substr((string)($_POST['email_body']??''),0,10000),
       mb_substr((string)($_POST['whatsapp_msg']??''),0,4000),
       (int)($_POST['id']??0)
   ]);
   $message='Changes saved.';
  }
  if($action==='delete'){
   $db->prepare('DELETE FROM leads WHERE id=?')->execute([(int)($_POST['id']??0)]);$message='Prospect removed.';
  }
  if($action==='set_openai_key'){
   $newKey=trim($_POST['openai_key']??'');
   if($newKey){
    $message = saveConfigValues($configPath, $config, ['openai_key'=>$newKey])
     ? 'OpenAI API key saved successfully. Live research is now connected!'
     : 'Could not write to server config file. Check permissions on ' . basename($configPath);
   }
  }
  if($action==='save_automation_settings'){
   $updates = [
    'email_provider' => in_array($_POST['email_provider']??'cpanel',['cpanel','resend','smtp'],true)?$_POST['email_provider']:'cpanel',
    'from_name' => mb_substr(trim($_POST['from_name']??'Vipin Wadhwa · MeraDomain'),0,120),
    'from_email' => mb_substr(trim($_POST['from_email']??'hello@meradomain.in'),0,180),
    'alert_email' => mb_substr(trim($_POST['alert_email']??''),0,180),
    'smtp_host' => mb_substr(trim($_POST['smtp_host']??''),0,180),
    'smtp_port' => (int)($_POST['smtp_port']??465),
    'smtp_user' => mb_substr(trim($_POST['smtp_user']??''),0,180),
    'wa_phone_number_id' => mb_substr(trim($_POST['wa_phone_number_id']??''),0,120),
    'wa_template_name' => mb_substr(trim($_POST['wa_template_name']??''),0,120),
    'telegram_chat_id' => mb_substr(trim($_POST['telegram_chat_id']??''),0,120),
   ];
   if (!empty($_POST['resend_api_key'])) $updates['resend_api_key'] = trim($_POST['resend_api_key']);
   if (!empty($_POST['smtp_pass'])) $updates['smtp_pass'] = (string)$_POST['smtp_pass'];
   if (!empty($_POST['wa_access_token'])) $updates['wa_access_token'] = trim($_POST['wa_access_token']);
   if (!empty($_POST['telegram_bot_token'])) $updates['telegram_bot_token'] = trim($_POST['telegram_bot_token']);
   if (saveConfigValues($configPath, $config, $updates)) {
    $message = 'Automation & Messaging settings saved.';
   } else {
    $error = 'Could not save settings to ' . basename($configPath) . '. Check file permissions.';
   }
  }
 }
}
if(logged()&&($_GET['export']??'')==='csv'){
 header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="meradomain-prospects.csv"');
 $out=fopen('php://output','w');$rows=$db->query('SELECT * FROM leads ORDER BY id DESC')->fetchAll();
 if($rows)fputcsv($out,array_keys($rows[0]));
 foreach($rows as $row)fputcsv($out,array_map(fn($v)=>preg_match('/^[\s]*[=+@\-]/u',(string)$v)?"'".$v:$v,$row));exit;
}
$rows=logged()?$db->query('SELECT * FROM leads ORDER BY CASE WHEN status=\'Verified Response (Call Ready)\' THEN 0 ELSE 1 END, score DESC, id DESC')->fetchAll():[];
$month=gmdate('Y-m');$q=$db->prepare('SELECT runs FROM research_usage WHERE month=?');$q->execute([$month]);$runs=(int)$q->fetchColumn();
$waConnected = !empty($config['wa_phone_number_id']) && !empty($config['wa_access_token']);
$today = gmdate('Y-m-d');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>MeraDomain · Lead Studio</title><link rel="stylesheet" href="style.css"><script src="app.js" defer></script><meta name="csrf" content="<?=esc($_SESSION['csrf'])?>"></head><body>
<aside><a class="brand" href="index.php"><span class="mark">M</span> MeraDomain<span class="sub">LEAD STUDIO</span></a><div class="nav">◉ &nbsp; Prospect workspace</div><p class="aside-note">Better research.<br>Relevant conversations.<br>Real opportunities.</p><div class="owner">VIPIN WADHWA<br><small>Independent workspace</small></div></aside>
<main><header><div><p class="eyebrow">MERADOMAIN / BUSINESS DEVELOPMENT</p><h1>Your next opportunity starts here.</h1><p class="muted">Discover businesses, automate email/WhatsApp outreach, and call only when interest is verified.</p></div><?php if(logged()):?><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><button class="quiet" name="action" value="logout">Sign out</button></form><?php endif?></header>
<?php if($error):?><p class="notice error"><?=esc($error)?></p><?php endif?><?php if($message):?><p class="notice"><?=esc($message)?></p><?php endif?>
<?php if(!logged()):?><section class="login panel"><p class="eyebrow">PRIVATE WORKSPACE</p><h2>Welcome back, Vipin.</h2><p class="muted">Sign in to research businesses and manage your prospects.</p><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="login"><label>App password<input type="password" name="password" autocomplete="current-password" autofocus required></label><button type="submit">Open workspace →</button></form></section>
<?php else:
 $enrichedCount=count(array_filter($rows,fn($r)=>!empty($r['contact_email'])));
 $contactedCount=count(array_filter($rows,fn($r)=>$r['status']==='Contacted'));
 $callReady=count(array_filter($rows,fn($r)=>$r['status']==='Verified Response (Call Ready)'));
 $unenrichedCount=count(array_filter($rows,fn($r)=>empty($r['audit_summary']) && $r['status']==='New'));
 $emailReadyCount=count(array_filter($rows,fn($r)=>!empty($r['contact_email']) && empty($r['outreach_sent_at']) && in_array($r['status'],['New','Reviewed'],true)));
 $followupDueCount=count(array_filter($rows,fn($r)=>$r['status']==='Contacted' && !empty($r['contact_email']) && !empty($r['followup']) && $r['followup']<=$today && (int)$r['followup_count']<2));
?>
<section class="stats"><article><span>Saved prospects</span><strong><?=count($rows)?></strong><small>Discovered businesses</small></article><article><span>Email contacts ready</span><strong><?=$enrichedCount?></strong><small>Extracted from websites</small></article><article><span>Contacted (Awaiting reply)</span><strong><?=$contactedCount?></strong><small>Automated outreach active</small></article><article class="<?=$callReady>0?'stat-highlight':''?>"><span>📞 Call Ready (Verified)</span><strong><?=$callReady?></strong><small>Positive intent confirmed</small></article></section>

<section class="panel discovery"><div><p class="eyebrow">01 / DISCOVER</p><h2>Find your next good-fit business</h2><p class="muted">Up to 5 prospects per search. Sources included. Buying intent and budget remain unverified.</p></div><form id="research"><label>Market<select name="country"><option>India</option><option>United Arab Emirates</option><option>United Kingdom</option><option>Australia</option><option>United States</option><option>Canada</option><option>Singapore</option><option>Worldwide</option></select></label><label>Industry<input name="industry" value="Manufacturers and distributors" maxlength="200" required></label><label>Service<select name="offer"><option>Website design and development</option><option>Custom software</option><option>AI automation</option></select></label><button id="find" type="submit">Find prospects ↗</button></form><div class="research-footer"><span>₹20,000+ target deal · 10–100 employees · Owner / sales / operations</span><span><?=$runs?> / <?=(int)($config['monthly_run_limit']??30)?> research runs this month</span></div><p id="research-status" role="status"><?=empty($config['openai_key'])?'Live research is not connected. Paste your API key below or add it in the private server configuration.':'Live research ready. Each search uses separately billed API services.'?></p><?php if(empty($config['openai_key'])):?><form method="post" style="display:flex;gap:8px;margin:8px 0 14px 0;max-width:560px;"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="set_openai_key"><input type="password" name="openai_key" placeholder="Paste OpenAI API key (sk-proj-...)" required style="flex:1;padding:8px 12px;border:1px solid #cbd5e1;border-radius:6px;font-family:monospace;font-size:12px;"><button type="submit" class="quiet" style="background:#0f766e;color:#fff;border:none;padding:8px 14px;border-radius:6px;cursor:pointer;white-space:nowrap;">Save Key</button></form><?php endif?><small>Run limit controls request volume, not rupee spending. Set billing limits in your API account too.</small></section>

<section class="panel">
 <div><p class="eyebrow">02 / AUTOMATE NEXT STEP</p><h2>Enrich Contacts, Audit Websites &amp; Launch Email Outreach</h2><p class="muted">Step 1: Crawl prospect websites for emails, phones &amp; live audit hooks. Step 2: Send personalized emails automatically. Step 3: Call only verified replies.</p></div>
 <div class="auto-bar">
  <button type="button" id="batch-enrich" class="js-batch">⚡ Auto-Enrich &amp; Audit Pending (<?=$unenrichedCount?>)</button>
  <button type="button" id="batch-email" class="js-batch btn-secondary">📧 Send Email Outreach (<?=$emailReadyCount?> Ready)</button>
  <button type="button" id="batch-followup" class="js-batch btn-outline">🔁 Send Due Follow-ups (<?=$followupDueCount?>)</button>
  <span class="pill <?=$waConnected?'ok':'warn'?>">WhatsApp Cloud API: <?=$waConnected?'Connected':'Standby (add Meta credentials below when ready)'?></span>
 </div>
 <p id="auto-status" class="muted" role="status">Email provider: <strong><?=esc(strtoupper((string)($config['email_provider']??'cpanel')))?></strong> (From: <?=esc($config['from_email']??'hello@meradomain.in')?>)</p>

 <details>
  <summary>⚙ Configure Email, WhatsApp Cloud API, Call-Ready Alerts &amp; Cron</summary>
  <form method="post">
   <input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
   <input type="hidden" name="action" value="save_automation_settings">
   <div class="settings-grid">
    <label>Email Provider<select name="email_provider"><?php $ep=$config['email_provider']??'cpanel';?><option value="cpanel" <?=$ep==='cpanel'?'selected':''?>>Built-in cPanel Mail (PHP mail)</option><option value="resend" <?=$ep==='resend'?'selected':''?>>Resend API (Recommended)</option><option value="smtp" <?=$ep==='smtp'?'selected':''?>>Custom SMTP (cPanel / Gmail / Zoho)</option></select></label>
    <label>From Name<input name="from_name" value="<?=esc($config['from_name']??'Vipin Wadhwa · MeraDomain')?>"></label>
    <label>From / Reply-To Email<input name="from_email" type="email" value="<?=esc($config['from_email']??'hello@meradomain.in')?>" placeholder="hello@meradomain.in"></label>
    <label>Resend API Key (if using Resend)<input name="resend_api_key" type="password" placeholder="<?=empty($config['resend_api_key'])?'re_...':'Saved (leave blank to keep)'?>"></label>
    <label>SMTP Host (if using SMTP)<input name="smtp_host" value="<?=esc($config['smtp_host']??'')?>" placeholder="mail.meradomain.in"></label>
    <label>SMTP Port<input name="smtp_port" type="number" value="<?=esc((string)($config['smtp_port']??465))?>"></label>
    <label>SMTP Username<input name="smtp_user" value="<?=esc($config['smtp_user']??'')?>" placeholder="hello@meradomain.in"></label>
    <label>SMTP Password<input name="smtp_pass" type="password" placeholder="<?=empty($config['smtp_pass'])?'Enter password':'Saved (leave blank to keep)'?>"></label>
    <label>Call-Ready Alert Email (Your Inbox)<input name="alert_email" type="email" value="<?=esc($config['alert_email']??'')?>" placeholder="vipin@meradomain.in"></label>
    <label>WhatsApp Phone Number ID (Meta)<input name="wa_phone_number_id" value="<?=esc($config['wa_phone_number_id']??'')?>" placeholder="Add once Meta approves"></label>
    <label>WhatsApp Access Token (Meta)<input name="wa_access_token" type="password" placeholder="<?=empty($config['wa_access_token'])?'Add Meta token when approved':'Saved (leave blank to keep)'?>"></label>
    <label>WhatsApp Approved Template Name<input name="wa_template_name" value="<?=esc($config['wa_template_name']??'')?>" placeholder="Optional (e.g. hello_world)"></label>
    <label>Telegram Bot Token (Optional Alerts)<input name="telegram_bot_token" type="password" placeholder="<?=empty($config['telegram_bot_token'])?'123456:ABC...':'Saved (leave blank to keep)'?>"></label>
    <label>Telegram Chat ID (Optional Alerts)<input name="telegram_chat_id" value="<?=esc($config['telegram_chat_id']??'')?>" placeholder="Your Telegram numeric Chat ID"></label>
   </div>
   <div class="auto-bar">
    <button type="submit">Save Automation Settings</button>
    <button type="button" id="test-email-btn" class="quiet">Send Test Email ↗</button>
    <span id="settings-status" class="muted"></span>
   </div>
   <small><strong>Hands-Free cPanel Cron (Optional):</strong> <code>0 * * * * /usr/local/bin/php -q /home4/hatkev6t/social.meradomain.in/leads/cron.php &gt; /dev/null 2&gt;&amp;1</code><br>
   <strong>Meta WhatsApp / Email Webhook URL:</strong> <code>https://social.meradomain.in/leads/webhook.php</code> (Verify token: <code><?=esc($config['cron_secret']??'')?></code>)</small>
  </form>
 </details>
</section>

<section class="pipeline-heading"><div><p class="eyebrow">03 / QUALIFY, CONTACT &amp; VERIFY</p><h2>Prospect workspace</h2></div><a class="quiet" href="?export=csv">Export CSV ↓</a></section>
<div class="filters"><input id="filter" placeholder="Search company, industry, or country…" aria-label="Search prospects"><select id="stage-filter" aria-label="Filter by stage"><option value="">All stages</option><?php foreach($stages as $stage):?><option><?=esc($stage)?></option><?php endforeach?></select></div>
<div id="leads"><?php if(!$rows):?><div class="empty panel"><h2>A focused pipeline starts with one search.</h2><p class="muted">Run your first research search above, or add a business you already know below.</p><p>No sample companies or invented leads are included.</p></div><?php endif?>
<?php foreach($rows as $l):
 $isEnriched = !empty($l['audit_summary']) || $l['status'] !== 'New';
 $isEmailReady = !empty($l['contact_email']) && empty($l['outreach_sent_at']) && in_array($l['status'], ['New', 'Reviewed'], true);
 $isFollowupDue = ($l['status'] === 'Contacted') && !empty($l['contact_email']) && !empty($l['followup']) && $l['followup'] <= $today && (int)$l['followup_count'] < 2;
 $waDigits = normalizePhone((string)($l['contact_phone'] ?? ''));
 $waPreview = trim((string)($l['whatsapp_msg'] ?? '')) ?: "Hi {$l['company']} team, Vipin from MeraDomain (meradomain.in). Quick question regarding your website.";
?>
<article class="lead panel" data-id="<?=(int)$l['id']?>" data-company="<?=esc($l['company'])?>" data-enriched="<?=$isEnriched?'1':'0'?>" data-email-ready="<?=$isEmailReady?'1':'0'?>" data-followup-due="<?=$isFollowupDue?'1':'0'?>" data-search="<?=esc(strtolower($l['company'].' '.$l['industry'].' '.$l['country'].' '.$l['contact_email']))?>" data-stage="<?=esc($l['status'])?>">
 <div class="lead-top">
  <div>
   <span class="tag"><?=esc($l['country'])?></span>
   <span class="tag"><?=esc($l['status'])?></span>
   <?php if($l['status']==='Verified Response (Call Ready)'):?><span class="pill call">📞 CALL THIS PROSPECT NOW</span><?php endif?>
   <h3><?=esc($l['company'])?></h3>
   <p class="muted"><?=esc($l['industry'])?> · Pitch: <?=esc($l['offer'])?></p>
   <a href="<?=esc(urlSafe($l['website']))?>" target="_blank" rel="noopener noreferrer"><?=esc(parse_url($l['website'],PHP_URL_HOST))?> ↗</a>
  </div>
  <div class="score"><strong><?=(int)$l['score']?></strong><small>FIT / 100</small></div>
 </div>

 <div class="contact-strip">
  <span class="pill <?=!empty($l['contact_email'])?'ok':'warn'?>">📧 <?=esc($l['contact_email'] ?: 'Email not extracted yet')?></span>
  <span class="pill <?=!empty($l['contact_phone'])?'ok':''?>">📞 <?=esc($l['contact_phone'] ?: 'No phone yet')?></span>
  <?php if(!empty($l['decision_maker'])):?><span class="pill">👤 <?=esc($l['decision_maker'])?></span><?php endif?>
  <?php if(!empty($l['outreach_sent_at'])):?><span class="pill ok">📤 Sent via <?=esc(strtoupper((string)$l['outreach_channel']))?> (<?=esc(substr((string)$l['outreach_sent_at'],0,10))?>)</span><?php endif?>
 </div>

 <?php if(!empty($l['audit_summary'])):?>
  <div class="audit-box"><strong>Live Website Audit:</strong> <?=esc($l['audit_summary'])?></div>
 <?php endif?>

 <div class="card-actions">
  <button type="button" class="js-action btn-outline" data-action="enrich" data-id="<?=(int)$l['id']?>"><?=$isEnriched?'🔄 Re-Audit &amp; Refresh':'⚡ Enrich &amp; Audit'?></button>
  <button type="button" class="js-action btn-secondary" data-action="send_email" data-id="<?=(int)$l['id']?>" <?=!empty($l['outreach_sent_at'])?'data-followup="1"':''?> <?=empty($l['contact_email'])?'disabled':''?>><?=empty($l['outreach_sent_at'])?'📧 Send Email Now':'🔁 Send Follow-up Email'?></button>
  <?php if($waConnected && $waDigits):?>
   <button type="button" class="js-action btn-wa" data-action="send_whatsapp" data-id="<?=(int)$l['id']?>">💬 Send WhatsApp API</button>
  <?php elseif($waDigits):?>
   <a class="quiet btn-wa" target="_blank" rel="noopener noreferrer" href="https://wa.me/<?=esc($waDigits)?>?text=<?=rawurlencode($waPreview)?>">💬 Open WhatsApp ↗</a>
  <?php endif?>
  <span class="js-card-msg pill ok" hidden></span>
 </div>

 <div class="evidence-grid">
  <div><h4>Observed evidence</h4><p><?=esc($l['evidence']?:'Not researched yet.')?></p></div>
  <div><h4>Opportunity to explore</h4><p><?=esc($l['opportunity']?:'Discuss business needs before proposing a solution.')?></p><small>Hypothesis · budget and buying intent unknown</small></div>
 </div>
 <div class="sources"><strong>Research sources</strong><?php foreach(json_decode($l['sources'],true)?:[] as $source):if(urlSafe($source)):?><a target="_blank" rel="noopener noreferrer" href="<?=esc($source)?>"><?=esc($source)?></a><?php endif;endforeach?></div>

 <details>
  <summary>Manage prospect, edit outreach copy &amp; verify reply</summary>
  <div class="verify-box">
   <h4>Call-Only-When-Verified Gate</h4>
   <p class="muted">Paste any reply received via Email or WhatsApp. AI verifies buying intent and alerts you to call ONLY if positive.</p>
   <textarea class="js-reply-input" rows="2" placeholder="Paste prospect reply here (e.g. 'Yes, share pricing and call me tomorrow')..."><?=esc($l['reply_text']??'')?></textarea>
   <div style="margin-top:8px;"><button type="button" class="js-action" data-action="verify_reply" data-id="<?=(int)$l['id']?>">✅ Verify Reply &amp; Update Gate</button></div>
  </div>

  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-top:14px;">
   <form method="post" class="manage" style="flex:1;margin:0;">
    <input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="id" value="<?=(int)$l['id']?>">
    <label>Stage<select name="status"><?php foreach($stages as $stage):?><option <?=$l['status']===$stage?'selected':''?>><?=esc($stage)?></option><?php endforeach?></select></label>
    <label>Follow-up date<input type="date" name="followup" value="<?=esc($l['followup'])?>"></label>
    <label>Contact Email<input type="email" name="contact_email" value="<?=esc($l['contact_email']??'')?>" placeholder="info@company.com"></label>
    <label>Contact Phone / WhatsApp<input name="contact_phone" value="<?=esc($l['contact_phone']??'')?>" placeholder="9198..."></label>
    <label class="wide">Decision Maker<input name="decision_maker" value="<?=esc($l['decision_maker']??'')?>" placeholder="Founder / Director / Sales Head"></label>
    <label class="wide">Email Subject<input name="email_subject" value="<?=esc($l['email_subject']??'')?>"></label>
    <label class="wide">Personalized Email Body<textarea name="email_body" class="draft" rows="5"><?=esc($l['email_body'] ?: "Hi Team at {$l['company']},\n\nI noticed {$l['website']} and wanted to share a quick suggestion around {$l['offer']} to help capture more B2B enquiries.\n\nOpen to a brief 2-minute overview?\n\nBest,\nVipin Wadhwa\nMeraDomain · https://meradomain.in")?></textarea></label>
    <label class="wide">WhatsApp Draft<textarea name="whatsapp_msg" rows="2"><?=esc($waPreview)?></textarea></label>
    <label class="wide">Notes<textarea name="notes" rows="3"><?=esc($l['notes'])?></textarea></label>
    <button>Save changes</button>
   </form>
   <form method="post" data-confirm="Remove this prospect permanently?">
    <input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" value="<?=(int)$l['id']?>">
    <button type="submit" class="quiet btn-danger">Delete</button>
   </form>
  </div>
  <div style="margin-top:10px;">
   <button type="button" class="copy quiet">Copy email draft</button>
   <a class="quiet" target="_blank" rel="noopener noreferrer" href="https://www.linkedin.com/search/results/people/?keywords=<?=rawurlencode($l['company'].' owner sales operations')?>">Find decision-makers on LinkedIn ↗</a>
  </div>
 </details>
</article>
<?php endforeach?></div>

<section class="panel manual"><p class="eyebrow">ADD YOUR OWN</p><h2>Already know a business?</h2><form method="post" class="manual-grid"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="add"><label>Company<input name="company" required maxlength="240"></label><label>Website<input name="website" type="url" placeholder="https://" required maxlength="1000"></label><label>Country<input name="country" maxlength="120"></label><label>Industry<input name="industry" maxlength="240"></label><label>Service<select name="offer"><option>Website design and development</option><option>Custom software</option><option>AI automation</option></select></label><label>Fit score (0–100)<input name="score" type="number" min="0" max="100" value="0"></label><label>Contact Email (optional)<input name="contact_email" type="email"></label><label>Contact Phone (optional)<input name="contact_phone"></label><label>Observed evidence<textarea name="evidence" rows="3"></textarea></label><label>Opportunity hypothesis<textarea name="opportunity" rows="3"></textarea></label><label class="wide">Source URLs (one per line)<textarea name="sources" rows="2"></textarea></label><button>Add prospect +</button></form></section>
<?php endif?><footer>MeraDomain Lead Studio · Private research workspace · Verify research before outreach.</footer></main></body></html>

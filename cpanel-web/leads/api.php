<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/engine.php';
header('Content-Type: application/json');
function reply(array $data,int $status=200): never {http_response_code($status);echo json_encode($data);exit;}
if(!logged()) reply(['error'=>'Sign in first.'],401);
if($_SERVER['REQUEST_METHOD']!=='POST') reply(['error'=>'POST required.'],405);
csrf();
$action = $_POST['action'] ?? '';

if ($action === 'enrich') {
    if (!extension_loaded('curl')) reply(['error' => 'Ask your host to enable PHP cURL.'], 503);
    $id = (int)($_POST['id'] ?? 0);
    $res = enrichLead($db, $config, $id);
    reply($res, !empty($res['ok']) ? 200 : 400);
}

if ($action === 'send_email') {
    $id = (int)($_POST['id'] ?? 0);
    $isFollowup = !empty($_POST['is_followup']);
    $res = sendOutreachEmail($db, $config, $id, $isFollowup);
    reply($res, !empty($res['ok']) ? 200 : 400);
}

if ($action === 'send_whatsapp') {
    $id = (int)($_POST['id'] ?? 0);
    $res = sendWhatsAppMessage($db, $config, $id);
    reply($res, !empty($res['ok']) ? 200 : 400);
}

if ($action === 'verify_reply') {
    $id = (int)($_POST['id'] ?? 0);
    $text = (string)($_POST['reply_text'] ?? '');
    $res = verifyLeadReply($db, $config, $id, $text);
    reply($res, !empty($res['ok']) ? 200 : 400);
}

if ($action === 'test_email') {
    $to = trim((string)(!empty($config['alert_email']) ? $config['alert_email'] : ($config['from_email'] ?? '')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        reply(['ok' => false, 'error' => 'Set your Alert Email or From Email in Automation Settings first.'], 400);
    }
    $res = dispatchEmail($config, $to, 'MeraDomain Lead Studio · Email Test OK', "Your automated outreach email configuration on social.meradomain.in/leads/ is working!\n\nProvider: " . ($config['email_provider'] ?? 'cpanel'));
    reply($res + ['message' => $res['ok'] ? "Test email sent to {$to}." : ($res['error'] ?? 'Failed')], !empty($res['ok']) ? 200 : 500);
}

if($action!=='discover') reply(['error'=>'Unknown action.'],400);
if(empty($config['openai_key'])) reply(['error'=>'Add an OpenAI API key in your private configuration file to enable live research. Manual leads work without a key.'],400);
if(!extension_loaded('curl')) reply(['error'=>'Ask your host to enable PHP cURL.'],503);
$country=mb_substr(trim($_POST['country']??'India'),0,100);
$industry=mb_substr(trim($_POST['industry']??'Manufacturers and distributors'),0,200);
$offer=mb_substr(trim($_POST['offer']??'Website design and development'),0,100);
$month=gmdate('Y-m'); $limit=max(0,(int)($config['monthly_run_limit']??30));
// Atomic reservation; failed calls also count so repeated errors cannot burn unlimited spend.
$insert=$sqlite?'INSERT OR IGNORE INTO research_usage (month,runs) VALUES (?,0)':'INSERT IGNORE INTO research_usage (month,runs) VALUES (?,0)';
$db->prepare($insert)->execute([$month]);
$q=$db->prepare('UPDATE research_usage SET runs=runs+1 WHERE month=? AND runs<?'); $q->execute([$month,$limit]);
if(!$q->rowCount()) reply(['error'=>'Monthly research-run limit reached. Review API billing before increasing it.'],429);
$prompt="Step 1 (Web Search): Search ONLY for 5 REAL '$industry' businesses located in $country (roughly 10–100 employees) that produce, supply, or distribute physical/commercial products — search for actual companies, industrial suppliers, or member lists in $country. NEVER search for '$offer' agencies, and NEVER include web design agencies, digital marketing agencies, software consultancies, B2B directories (like Thomasnet/IndiaMART), or Fortune-500 giants in the results. Step 2 (Qualification): Each selected '$industry' company is a prospect for MeraDomain's '$offer' service (minimum INR 20,000; budget and employee count are UNKNOWN unless explicitly sourced). Each 'website' MUST be the prospect company's OWN official homepage URL (e.g. https://company.com). Separate factual evidence about the company's actual business/products from a proposed hypothesis for how '$offer' could help them. Score 0–100 means fit only, never hot lead. Set 'offer' to '$offer'. Return fewer or none if evidence is insufficient.";
$leadSchema = [
    'type' => 'object',
    'properties' => [
        'leads' => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'company' => ['type' => 'string'],
                    'website' => ['type' => 'string'],
                    'country' => ['type' => 'string'],
                    'industry' => ['type' => 'string'],
                    'offer' => ['type' => 'string'],
                    'evidence' => ['type' => 'string'],
                    'opportunity' => ['type' => 'string'],
                    'sources' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'score' => ['type' => 'integer'],
                ],
                'required' => ['company', 'website', 'country', 'industry', 'offer', 'evidence', 'opportunity', 'sources', 'score'],
                'additionalProperties' => false,
            ],
        ],
    ],
    'required' => ['leads'],
    'additionalProperties' => false,
];
$body=[
    'model'=>$config['model']??'gpt-4.1-mini',
    'tools'=>[['type'=>'web_search']],
    'tool_choice'=>'required',
    'max_tool_calls'=>3,
    'max_output_tokens'=>4500,
    'store'=>false,
    'text'=>['format'=>['type'=>'json_schema','name'=>'leads_response','strict'=>true,'schema'=>$leadSchema]],
    'input'=>$prompt
];
$ch=curl_init('https://api.openai.com/v1/responses');
curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>110,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$config['openai_key'],'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($body)]);
$raw=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);$error=curl_error($ch);curl_close($ch);
if($raw===false || $code!==200) reply(['error'=>$error?'Research connection failed or timed out. Check your API usage before retrying.':'API research failed (HTTP '.$code.'). Check API billing, model access, and host timeout settings.'],502);
$r=json_decode($raw,true);$text='';$searched=false;
foreach($r['output']??[] as $item) {if(($item['type']??'')==='web_search_call')$searched=true; foreach($item['content']??[] as $c) if(($c['type']??'')==='output_text')$text.=$c['text'];}
if(!$searched) reply(['error'=>'No web search was reported; results were not saved.'],502);
$data = json_decode(trim($text), true);
if (!is_array($data) && preg_match('/\{[\s\S]*\}/', $text, $matches)) {
    $cleanJson = preg_replace('/\]"\s*,/', '],', $matches[0]);
    $data = json_decode($cleanJson, true);
}
if(!is_array($data['leads']??null))reply(['error'=>'Research returned an unreadable result. No leads saved; the run still counts.'],502);
$saved=0;
foreach(array_slice($data['leads'],0,5) as $l) {
    if(is_array($l)&&!empty($l['evidence'])&&!empty($l['sources'])) {
        $l['offer'] = $offer; // Keep MeraDomain's service as the pitched offer
        if(addLead($db,$l)) $saved++;
    }
}
reply(['saved'=>$saved,'message'=>"$saved new prospects saved. Existing company domains were skipped. Click Enrich & Send Email below to automate outreach."]);

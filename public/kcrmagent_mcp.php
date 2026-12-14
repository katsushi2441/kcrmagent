<?php
/**
 * Kurage CRM Agent — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-03）。
 *
 * サーバーに置いた kcrmagent.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI ができるのは、会社・商談・活動・承認待ちの下書きを読む・言葉で探す、と、日報を出す（いつもの流れで「下書き」になるだけ）。
 * 下書きの承認・台帳の書き換えはできない（台帳に書けるのは、人の承認だけ）。呼び出しはサーバーの監査ログに actor=mcp で残る。
 *
 * サーバー側の準備: kcrmagent_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KCA_MCP_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kcrmagent \
 *     -e KCA_URL=https://example.co.jp/crm/kcrmagent.php \
 *     -e KCA_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kcrmagent_mcp.php
 *
 * 手元でも日報を出す道具を出さないとき: KCA_MCP_READONLY=1 ／ AI の名前を記録に残すとき: KCA_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KCA_URL') ?: '';
$TOKEN = getenv('KCA_TOKEN') ?: '';
$READONLY = getenv('KCA_MCP_READONLY') === '1';
$AGENT = getenv('KCA_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KCA_URL と KCA_TOKEN を環境変数で渡してください。\n例: claude mcp add kcrmagent -e KCA_URL=https://example.co.jp/crm/kcrmagent.php -e KCA_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KCA_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kca_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KCA-MCP-TOKEN: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KCA_URL が kcrmagent.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$TOOLS = [
    ['name' => 'kca_companies', 'description' => '会社の一覧（名前・メモ・商談の数・最後の活動の日）。', 'inputSchema' => $S([])],
    ['name' => 'kca_deals', 'description' => '商談の一覧（会社・件名・ステージ・金額・次にやること・期日）。既定は終わっていない商談だけ。overdue が true なら期日を過ぎている。', 'inputSchema' => $S(['stage' => $str('ステージで絞る（任意）'), 'company' => $str('会社名の一部（任意）'), 'include_closed' => ['type' => 'boolean', 'description' => '受注・失注も含める（任意）']])],
    ['name' => 'kca_activities', 'description' => '活動（訪問・電話・メールなど）の記録を新しい順に。', 'inputSchema' => $S(['company' => $str('会社名の一部（任意）'), 'limit' => ['type' => 'integer', 'description' => '件数（既定50・最大500）']])],
    ['name' => 'kca_drafts', 'description' => '承認待ちの下書き（日報から AI が起票した、会社・商談・活動の追加や変更の案）。承認・却下は人が管理画面で行う。', 'inputSchema' => $S([])],
    ['name' => 'kca_contacts', 'description' => 'アドレス帳（担当者・メールアドレス・会社・区分・受信箱のフォルダ・知り合った場所・最後に送った日・送った案内）。campaign_not に案内の名前を入れると「その案内をまだ送っていない人」（送らない印の人は除く）。案内の名前の一覧は結果の campaigns。', 'inputSchema' => $S(['kind' => $str('区分で絞る（仕入先・お客様など・任意）'), 'campaign_not' => $str('この案内をまだ送っていない人（任意）'), 'campaign' => $str('この案内を送った人（任意）'), 'met' => $str('知り合った場所の一部（任意）'), 'q' => $str('名前・会社・メールの一部（任意）')])],
    ['name' => 'kca_mails', 'description' => '送ったメールの記録（日時・宛先・会社・件名・案内の名前）を新しい順に。', 'inputSchema' => $S(['campaign' => $str('案内の名前で絞る（任意）'), 'q' => $str('宛先・会社・件名の一部（任意）'), 'limit' => ['type' => 'integer', 'description' => '件数（既定200）']])],
    ['name' => 'kca_search', 'description' => '会社・商談・活動を言葉で探す。', 'inputSchema' => $S(['q' => $str('探す言葉')], ['q'])],
];
$WRITE = [
    ['name' => 'kca_report', 'description' => '営業の日報を出す。いつもの流れで AI が会社・商談・活動の下書きに起票し、承認待ちになる（台帳には人が承認するまで入らない）。出す前に、日報の文を利用者に確かめること。', 'inputSchema' => $S(['report' => $str('日報の文（例「今日は○○商事を訪問。見積50万円を来週送る」）')], ['report'])],
];
if (!$READONLY) { $TOOLS = array_merge($TOOLS, $WRITE); }
$MAP = ['kca_companies' => 'companies', 'kca_deals' => 'deals', 'kca_activities' => 'activities', 'kca_drafts' => 'drafts', 'kca_search' => 'search', 'kca_report' => 'report', 'kca_contacts' => 'contacts', 'kca_mails' => 'mails'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kcrmagent', 'version' => '1.0.0'],
                'instructions' => 'Kurage CRM Agent（日報から顧客・商談・活動を起票する CRM）の台帳とアドレス帳（担当者・送ったメールの記録）を読み、日報を出す窓口です。日報は下書きになり、台帳に入るのは人が承認したときだけです。下書きの承認や台帳の直接の書き換えはできません。呼び出しはサーバーの監査ログに残ります。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || ($READONLY && $name === 'kca_report')) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kca_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}

<?php
/**
 * Kurage PRTR・WDS 台帳 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kprtr.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：事業所の一覧、製品と成分（照合した政令番号つき）、年度・事業所ごとの年間取扱量と届出の目安、排出量・移動量、WDS と版、対象物質の一覧。
 * 製品・使用量・排出量・WDS の登録や変更はできない（決めるのは人）。
 *
 * サーバー側の準備: kprtr_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KP_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kprtr \
 *     -e KPRTR_URL=https://example.co.jp/prtr/kprtr.php \
 *     -e KPRTR_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kprtr_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KPRTR_URL') ?: '';
$TOKEN = getenv('KPRTR_TOKEN') ?: '';
$AGENT = getenv('KPRTR_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KPRTR_URL と KPRTR_TOKEN を環境変数で渡してください。\n例: claude mcp add kprtr -e KPRTR_URL=https://example.co.jp/prtr/kprtr.php -e KPRTR_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KPRTR_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kp_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KPRTR-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KPRTR_URL が kprtr.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$int = fn(string $d) => ['type' => 'integer', 'description' => $d];
$TOOLS = [
    ['name' => 'kp_sites', 'description' => '事業所の一覧（業種・従業員の数）と、事業者全体の従業員の数、記録のある年度。', 'inputSchema' => $S([])],
    ['name' => 'kp_products', 'description' => '製品（原材料）と成分。成分ごとに CAS・含有率と、照合できた化管法の政令番号・管理番号・区分（第一種・特定第一種・第二種）。q で製品名・メーカーを絞れる。', 'inputSchema' => $S(['q' => $str('製品名・メーカーの一部。省くと全部')])],
    ['name' => 'kp_totals', 'description' => '年度・事業所の物質ごとの年間取扱量（kg）と目安（第一種 1,000kg・特定第一種 500kg）、届出の要件の目安の判定。照合できない成分・含有率が無い成分の数も返す。', 'inputSchema' => $S(['fy' => $int('年度（例 2025＝2025年4月〜2026年3月）。省くと記録のある最新の年度'), 'site_id' => $int('事業所の ID（kp_sites で調べる）。省くと最初の事業所')])],
    ['name' => 'kp_releases', 'description' => '年度・事業所の排出量（大気・公共用水域・土壌・埋立）と移動量（下水道・事業所の外）、届出書に書く有効数字2桁の値、算出の方法と根拠のメモ。', 'inputSchema' => $S(['fy' => $int('年度'), 'site_id' => $int('事業所の ID')])],
    ['name' => 'kp_wds_list', 'description' => 'WDS（廃棄物データシート）の一覧と最新の版。', 'inputSchema' => $S([])],
    ['name' => 'kp_wds', 'description' => 'WDS 1件の中身（環境省の様式第3版の16項目）と版の履歴。version を省くと最新の版。', 'inputSchema' => $S(['id' => $int('WDS の ID（kp_wds_list で調べる）'), 'version' => $int('版の番号')], ['id'])],
    ['name' => 'kp_substance', 'description' => '化管法の対象物質の一覧（施行令 別表第一・第二）を、名称・別名・政令番号（例 1-347）・管理番号（例 300）で引く。CAS 番号は同梱していない。', 'inputSchema' => $S(['q' => $str('名称・政令番号・管理番号')], ['q'])],
];
$MAP = ['kp_sites' => 'sites', 'kp_products' => 'products', 'kp_totals' => 'totals', 'kp_releases' => 'releases', 'kp_wds_list' => 'wds_list', 'kp_wds' => 'wds', 'kp_substance' => 'substance'];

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
                'serverInfo' => ['name' => 'kprtr', 'version' => '1.0.0'],
                'instructions' => 'Kurage PRTR・WDS 台帳（化管法 PRTR の届出の集計と、産業廃棄物の WDS の作成・管理をする台帳）を読むだけの窓口です。届出の目安に近い物質を探す、照合できていない成分を洗い出す、届出書や WDS の下書きの確認を手伝う、といった使い方をします。届出の判定は記録から出した目安なので、断定せず、PRTR届出の手引き・算出マニュアルと届出先の都道府県等での確認を勧めてください。排出量の自動推計や物質の有害性の説明はしません。登録・変更はできません。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || (false)) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kp_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}

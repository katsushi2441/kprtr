<?php
/**
 * Kurage PRTR・WDS 台帳（kprtr）
 *
 * 化管法（PRTR）の届出の集計と、産業廃棄物の WDS（廃棄物データシート）の作成・管理。
 * 製品（原材料）の台帳 → 成分を化管法の指定化学物質の一覧（政令番号・管理番号）と照合 → 年度・事業所ごとの使用量から
 * 物質ごとの年間取扱量（使用量 × 含有率）を出し、届出の要件の目安を示す。排出量・移動量は人が入れ、届出書の様式に沿って印刷・CSV。
 * WDS は環境省のガイドライン（第3版）の様式の16項目に沿って作り、版の履歴を残す。判定は目安で、決めるのは手引きと所轄と人。
 *
 *   ?p=               ホーム（年度・事業所ごとの届出の目安）
 *   ?p=products       製品と成分の台帳        ?p=product&id=   製品（成分・照合）
 *   ?p=usage          年度・事業所ごとの使用量  ?p=totals        物質ごとの年間取扱量と届出の目安
 *   ?p=release        排出量・移動量          ?p=form          届出書（様式第1）の下書きの印刷 / CSV
 *   ?p=wds            WDS の一覧             ?p=wds_view&id=  WDS（版の履歴）  ?p=wds_print&id=&ver=
 *   ?p=search         物質名・CAS・政令番号の横断検索   ?p=subst  指定化学物質の一覧   ?p=cas  CAS の対応表
 *
 * 置くもの: kprtr.php / kprtr_substances.php / kprtr_seido.php / kprtr-mascot.png / kprtr_config.php（任意）
 * データ : kprtr_data/（SQLite と SDS の PDF。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring（AI を使うときは curl）
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kprtr_substances.php';
require __DIR__ . '/kprtr_seido.php';
define('KP_HOME', PHP_SAPI === 'cli' && !getenv('KP_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(KP_HOME . '/kprtr_config.php')) require KP_HOME . '/kprtr_config.php';
function kp_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kp_def('KP_ORG_NAME', 'サンプル工業株式会社');   // 画面と印刷に出す会社の名前
kp_def('KP_PASS', '');                            // 入る合言葉（空のままでは入れない。デモを除く）
kp_def('KP_DATA_DIR', KP_HOME . '/kprtr_data');
kp_def('KP_DEMO', false);                         // デモ（訪問者ごとに別のデータを作り、2日で消す）
kp_def('KP_MAX_MB', 20);                          // SDS の PDF の上限（MB）
kp_def('KP_AI_URL', '');                          // SDS の下書きに使う AI（OpenAI 互換の /v1/chat/completions）。空なら AI のボタンを出さない
kp_def('KP_AI_KEY', '');
kp_def('KP_AI_MODEL', '');
kp_def('KP_API_TOKEN', '');                       // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
kp_def('KP_BRAND_COLOR', '#0f766e');
kp_def('KP_NEAR', 0.8);                           // 目安の量のこの割合を超えたら「近い」に出す

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kp_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kprtr.php'), '?'); }
function kp_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kp_self() . ($q ? '?' . http_build_query($q) : ''); }
function kp_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kp_now(): string { return date('Y-m-d H:i:s'); }
/** 数の表示（小数は3桁まで・末尾の0を消す）。 */
function kp_q($v, int $dec = 3): string { if ($v === null || $v === '') return ''; $s = number_format((float)$v, $dec, '.', ','); return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s; }
function kp_num($s): ?float
{
    $s = trim(mb_convert_kana((string)$s, 'as', 'UTF-8')); $s = str_replace(array(',', '−', '－', '‐'), array('', '-', '-', '-'), $s);
    return $s === '' || !is_numeric($s) ? null : (float)$s;
}
/**
 * 届出書の数値の書き方（様式第1 別紙 備考5）: 有効数字2桁。ダイオキシン類以外で 1kg 未満は、小数点以下第2位以下を四捨五入（小数1桁）。
 * 何も無い・ゼロは「0.0」（PRTR届出の手引き）。
 */
function kp_sig2(?float $x, bool $dioxin = false): string
{
    if ($x === null) return '';
    if ($x <= 0) return '0.0';
    if (!$dioxin && $x < 1) { $r = round($x, 1); return $r <= 0 ? '0.0' : number_format($r, 1, '.', ''); }
    $e = (int)floor(log10($x)); $d = 1 - $e;                  // 2桁目の位
    $r = round($x, $d);
    if ($r >= 10 ** ($e + 1)) { $e++; $d = 1 - $e; $r = round($x, $d); }   // 99.6 → 100 のような繰り上がり
    return number_format($r, max(0, $d), '.', '');
}
/** 年度（4月〜翌3月）。 */
function kp_fy_now(): int { return (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1; }
function kp_fy_name(int $fy): string { return $fy . '年度（' . $fy . '年4月〜' . ($fy + 1) . '年3月）'; }
/** 文字の揺れを揃える（全角英数→半角・ハイフンの種類・空白）。物質名と CAS の照合に使う。 */
function kp_norm(string $s): string
{
    $s = mb_convert_kana($s, 'asKV', 'UTF-8');
    $s = strtr($s, array('－' => '-', '―' => '-', '‐' => '-', '−' => '-', '–' => '-', '—' => '-', '，' => ',', '＝' => '=', '’' => "'", '′' => "'", '（' => '(', '）' => ')', '［' => '[', '］' => ']'));
    return mb_strtolower(preg_replace('/\s+/u', '', $s), 'UTF-8');
}
/** CAS 登録番号の形とチェックディジットを確かめる。正しければ整えた形、違えば ''。 */
function kp_cas(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8')); $s = strtr($s, array('－' => '-', '‐' => '-', '−' => '-', '―' => '-'));
    if (!preg_match('/^(\d{2,7})-(\d{2})-(\d)$/', $s, $m)) return '';
    $d = $m[1] . $m[2]; $sum = 0; $n = strlen($d);
    for ($i = 0; $i < $n; $i++) $sum += (int)$d[$n - 1 - $i] * ($i + 1);
    return $sum % 10 === (int)$m[3] ? ltrim($m[1], '0') . '-' . $m[2] . '-' . $m[3] : '';
}
function kp_subst(?string $no): ?array { return $no ? (kp_substances()[$no] ?? null) : null; }
/** 管理番号から政令番号。 */
function kp_by_kanri(int $k): ?string { static $m = null; if ($m === null) { $m = array(); foreach (kp_substances() as $s) $m[$s['kanri']] = $s['no']; } return $m[$k] ?? null; }
function kp_subst_label(array $s, bool $long = false): string
{
    return ($s['kind'] === 1 ? ($s['tokutei'] ? '特定第一種' : '第一種') : '第二種') . ' 政令番号 ' . $s['no'] . '・管理番号 ' . $s['kanri'] . ($long ? '　' . $s['disp'] . ($s['alias'] !== '' ? '（別名 ' . $s['alias'] . '）' : '') : '');
}
function kp_kind_tag(array $s): string { return '<span class="kt k' . ($s['kind'] === 1 ? ($s['tokutei'] ? 't' : '1') : '2') . '">' . ($s['kind'] === 1 ? ($s['tokutei'] ? '特定第一種' : '第一種') : '第二種') . '</span>'; }

function kp_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!KP_DEMO) return $id;
    $c = (string)($_COOKIE['kp_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(KP_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('kp_d', $id, array('expires' => time() + 86400 * 2, 'path' => rtrim(str_replace('\\', '/', dirname(kp_self())), '/') . '/', 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function kp_dir(): string
{
    $d = KP_DATA_DIR . (KP_DEMO ? '/demo/' . kp_sandbox() : '');
    if (!is_dir($d)) {
        mkdir($d, 0700, true);
        if (!is_file(KP_DATA_DIR . '/.htaccess')) file_put_contents(KP_DATA_DIR . '/.htaccess', "Require all denied\n");
        if (KP_DEMO) kp_demo_sweep();
    }
    return $d;
}
function kp_rmtree(string $d): void
{
    foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? kp_rmtree($f) : @unlink($f);
    @rmdir($d);
}
function kp_demo_sweep(): void
{
    foreach (glob(KP_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) kp_rmtree($d);
}
function kp_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = kp_dir() . '/kprtr.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=' . (KP_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS sites (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, address TEXT, employees INTEGER, industry TEXT, industry_code TEXT, facilities TEXT, note TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, maker TEXT, sds_name TEXT, sds_date TEXT, note TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS components (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, name TEXT NOT NULL, cas TEXT, subst_no TEXT, pct REAL, pct_text TEXT, sort INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE TABLE IF NOT EXISTS cas_map (cas TEXT PRIMARY KEY, subst_no TEXT NOT NULL, note TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS usages (id INTEGER PRIMARY KEY AUTOINCREMENT, fy INTEGER NOT NULL, site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, kind TEXT NOT NULL DEFAULT \'use\', purchase REAL, stock_begin REAL, stock_end REAL, qty REAL, note TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS releases (id INTEGER PRIMARY KEY AUTOINCREMENT, fy INTEGER NOT NULL, site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE, subst_no TEXT NOT NULL, air REAL, water REAL, water_name TEXT, soil REAL, landfill REAL, landfill_type TEXT, sewer REAL, sewer_name TEXT, offsite REAL, waste_methods TEXT, waste_kinds TEXT, method TEXT, basis TEXT, updated_at TEXT NOT NULL, UNIQUE(fy, site_id, subst_no))');
    $db->exec('CREATE TABLE IF NOT EXISTS wds (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER REFERENCES sites(id) ON DELETE SET NULL, name TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS wds_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, wds_id INTEGER NOT NULL REFERENCES wds(id) ON DELETE CASCADE, ver INTEGER NOT NULL, data TEXT NOT NULL, change_kind TEXT, change_note TEXT, author TEXT, confirmer TEXT, created_at TEXT NOT NULL, UNIQUE(wds_id, ver))');
    $db->exec('CREATE INDEX IF NOT EXISTS comp_prod ON components(product_id); CREATE INDEX IF NOT EXISTS comp_no ON components(subst_no); CREATE INDEX IF NOT EXISTS us_fy ON usages(fy, site_id)');
    if ($new && KP_DEMO) kp_demo_seed($db);
    if (KP_DEMO) @touch(kp_dir());
    return $db;
}
function kp_one(string $sql, array $a = array()): ?array { $s = kp_db()->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
function kp_all(string $sql, array $a = array()): array { $s = kp_db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function kp_set(string $k, ?string $v = null): string
{
    if ($v !== null) { kp_db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute(array($k, $v)); return $v; }
    return (string)(kp_one('SELECT v FROM settings WHERE k = ?', array($k))['v'] ?? '');
}
function kp_site(int $id): ?array { return kp_one('SELECT * FROM sites WHERE id = ?', array($id)); }
function kp_product(int $id): ?array { return kp_one('SELECT * FROM products WHERE id = ?', array($id)); }
function kp_comps(int $pid): array { return kp_all('SELECT * FROM components WHERE product_id = ? ORDER BY sort, id', array($pid)); }

/* ================= 照合 ================= */
/** 物質名（政令の名称・表記・別名）→ 政令番号 の索引。 */
function kp_name_index(): array
{
    static $ix = null;
    if ($ix !== null) return $ix;
    $ix = array();
    foreach (kp_substances() as $s) foreach (array($s['name'], $s['disp'], $s['alias']) as $n) if ($n !== '') $ix[kp_norm($n)] = $s['no'];
    return $ix;
}
/**
 * 成分を指定化学物質に照合する。順に：人が入れた政令番号 → CAS の対応表（台帳の中の表）→ 名前が一覧の名称・表記・別名と一字一句同じ。
 * 戻り値: array('no' => 政令番号, 'how' => 'no'|'cas'|'name') か null。
 */
function kp_match(array $c): ?array
{
    if (!isset($GLOBALS['kp_cas_cache'])) { $GLOBALS['kp_cas_cache'] = array(); foreach (kp_all('SELECT cas, subst_no FROM cas_map') as $r) $GLOBALS['kp_cas_cache'][$r['cas']] = $r['subst_no']; }
    $cas = $GLOBALS['kp_cas_cache'];
    if (!empty($c['subst_no']) && kp_subst($c['subst_no'])) return array('no' => $c['subst_no'], 'how' => 'no');
    $k = kp_cas((string)($c['cas'] ?? ''));
    if ($k !== '' && isset($cas[$k]) && kp_subst($cas[$k])) return array('no' => $cas[$k], 'how' => 'cas');
    $n = kp_norm((string)($c['name'] ?? ''));
    if ($n !== '' && isset(kp_name_index()[$n])) return array('no' => kp_name_index()[$n], 'how' => 'name');
    return null;
}
function kp_how_name(string $how): string { return array('no' => '政令番号で', 'cas' => 'CAS の対応表で', 'name' => '名前で')[$how] ?? $how; }

/* ================= 計算 ================= */
/** 使用量の行の量（kg）。量を直接入れていればそれ、無ければ 購入量 ＋ 年度初めの在庫 − 年度末の在庫（PRTR排出量等算出マニュアル 第Ⅰ部 2-1）。 */
function kp_usage_qty(array $u): ?float
{
    if ($u['qty'] !== null && $u['qty'] !== '') return (float)$u['qty'];
    if ($u['purchase'] === null && $u['stock_begin'] === null && $u['stock_end'] === null) return null;
    return (float)$u['purchase'] + (float)$u['stock_begin'] - (float)$u['stock_end'];
}
/** 目安の量（kg）。 */
function kp_limit(array $s): float { return $s['tokutei'] ? KP_TON_TOKUTEI : KP_TON; }
function kp_pct_limit(array $s): float { return $s['tokutei'] ? KP_PCT_TOKUTEI : KP_PCT; }
/**
 * 年度・事業所の物質ごとの年間取扱量（kg）＝ Σ（製品の年間使用量・製造量 × 含有率 ÷ 100）。
 * 含有率が 1%（特定第一種は 0.1%）未満の成分は入れない（施行令第五条・算出マニュアル「含有率が少ないもの」）。
 * 戻り値: subst（政令番号 => 合計・内訳・判定）, below（含有率が少ない成分）, unmatched（照合できない成分）, nopct（含有率が無い成分）, second（第二種）, badqty（量が出ない・負の行）
 */
function kp_totals(int $fy, int $site_id): array
{
    $out = array('subst' => array(), 'below' => array(), 'unmatched' => array(), 'nopct' => array(), 'second' => array(), 'badqty' => array(), 'rows' => 0);
    $us = kp_all('SELECT u.*, p.name pname FROM usages u JOIN products p ON p.id = u.product_id WHERE u.fy = ? AND u.site_id = ? ORDER BY p.name, u.id', array($fy, $site_id));
    foreach ($us as $u) {
        $out['rows']++;
        $q = kp_usage_qty($u);
        if ($q === null || $q < 0) { $out['badqty'][] = $u + array('q' => $q); continue; }
        foreach (kp_comps((int)$u['product_id']) as $c) {
            $m = kp_match($c); $line = array('product' => $u['pname'], 'product_id' => (int)$u['product_id'], 'usage_id' => (int)$u['id'], 'kind' => $u['kind'], 'qty' => $q, 'comp' => $c['name'], 'pct' => $c['pct'] !== null ? (float)$c['pct'] : null, 'pct_text' => (string)$c['pct_text']);
            if (!$m) { $out['unmatched'][] = $line; continue; }
            $s = kp_subst($m['no']); $line['no'] = $m['no']; $line['how'] = $m['how'];
            if ($s['kind'] === 2) { $out['second'][] = $line; continue; }
            if ($line['pct'] === null) { $out['nopct'][] = $line; continue; }
            if ($line['pct'] < kp_pct_limit($s) - 1e-12) { $out['below'][] = $line; continue; }
            $kg = $q * $line['pct'] / 100;
            if (!isset($out['subst'][$m['no']])) $out['subst'][$m['no']] = array('s' => $s, 'kg' => 0.0, 'use' => 0.0, 'make' => 0.0, 'lines' => array());
            $out['subst'][$m['no']]['kg'] += $kg; $out['subst'][$m['no']][$u['kind'] === 'make' ? 'make' : 'use'] += $kg;
            $out['subst'][$m['no']]['lines'][] = $line + array('kg' => $kg);
        }
    }
    foreach ($out['subst'] as $no => &$t) {
        $t['kg'] = round($t['kg'], 6); $lim = kp_limit($t['s']); $t['limit'] = $lim; $t['ratio'] = $t['kg'] / $lim;
        $t['level'] = $no === KP_DIOXIN ? 'dxn' : ($t['kg'] >= $lim - 1e-9 ? 'over' : ($t['kg'] >= $lim * KP_NEAR ? 'near' : 'ok'));
    }
    unset($t);
    $rank = array('over' => 0, 'near' => 1, 'dxn' => 2, 'ok' => 3);
    uasort($out['subst'], fn($a, $b) => array($rank[$a['level']], -$a['ratio']) <=> array($rank[$b['level']], -$b['ratio']));
    return $out;
}
/** 事業者・事業所の届出の目安（施行令第三条・第四条）。断定しない。 */
function kp_judge(array $site, array $tot): array
{
    $emp = kp_set('employees'); $ind = (string)$site['industry']; $fac = array_filter(explode(',', (string)$site['facilities']));
    $n_over = count(array_filter($tot['subst'], fn($t) => $t['level'] === 'over')); $n_near = count(array_filter($tot['subst'], fn($t) => $t['level'] === 'near'));
    $c = array(
        'industry' => array('t' => '対象業種', 'ok' => $ind === '' ? null : in_array($ind, kp_industries(), true), 'v' => $ind === '' ? '未入力' : ($ind === 'none' ? '対象業種ではない' : $ind)),
        'emp' => array('t' => '常時使用する従業員（事業者全体）', 'ok' => $emp === '' ? null : (int)$emp >= KP_EMPLOYEES, 'v' => $emp === '' ? '未入力' : $emp . '人'),
        'qty' => array('t' => '年間取扱量が目安以上の物質・特別要件施設', 'ok' => $n_over > 0 || $fac ? true : ($tot['rows'] ? false : null), 'v' => '目安以上 ' . $n_over . '物質' . ($n_near ? '・近い ' . $n_near . '物質' : '') . ($fac ? '・特別要件施設あり' : '')),
    );
    $oks = array_column($c, 'ok');
    if (in_array(false, $oks, true)) $lv = $n_near && $c['qty']['ok'] === false && !in_array(false, array($c['industry']['ok'], $c['emp']['ok']), true) ? 'near' : 'no';
    elseif (in_array(null, $oks, true)) $lv = 'unk';
    else $lv = 'yes';
    $msg = array('yes' => '届出の対象になりそうです（目安）。年間取扱量が目安以上の物質ごとに、排出量・移動量を把握して届け出ます。', 'near' => '今は目安の量に届いていませんが、近い物質があります（目安）。',
        'no' => '今の記録では、届出の要件（業種・従業員・取扱量）のどれかに当たりません（目安）。', 'unk' => '入っていない項目があり、判定できません。事業所の業種と、従業員の数（設定）を入れてください。')[$lv];
    return array('level' => $lv, 'msg' => $msg, 'checks' => $c);
}

/* ================= SDS から成分の下書き ================= */
/**
 * SDS の本文から、成分（物質名・CAS・含有率）と化管法の番号を決まった書き方で読む（AI なし）。
 * 含有率が範囲（10〜20% など）のときは数を入れず、書いてあるとおりを残す（決めるのは人）。
 */
function kp_sds_rules(string $text): array
{
    $t = mb_convert_kana($text, 'asKV', 'UTF-8');
    $t = strtr($t, array('－' => '-', '―' => '-', '‐' => '-', '−' => '-', '–' => '-', '～' => '~', '〜' => '~', '％' => '%', 'wt%' => '%', '質量%' => '%', '重量%' => '%', 'mass%' => '%'));
    $out = array('comps' => array(), 'notes' => array(), 'name' => '', 'maker' => '');
    if (preg_match('/(?:製品名|製品の名称|商品名)\s*[:：]?\s*([^\n]{1,60})/u', $t, $m)) $out['name'] = trim(preg_split('/\s{2,}|　/u', trim($m[1]))[0]);
    if (preg_match('/(?:会社名|供給者|製造者|販売者)\s*[:：]?\s*([^\n]{1,60})/u', $t, $m)) $out['maker'] = trim(preg_split('/\s{2,}|　/u', trim($m[1]))[0]);
    $seen = array();
    foreach (preg_split('/\R/u', $t) as $line) {
        if (!preg_match('/(?<![\d-])(\d{2,7}-\d{2}-\d)(?![\d-])/u', $line, $cm)) continue;
        $cas = kp_cas($cm[1]); if ($cas === '' || isset($seen[$cas])) continue; $seen[$cas] = 1;
        $pct = null; $ptxt = '';
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:~|-|から|以上)\s*(\d+(?:\.\d+)?)\s*%/u', $line, $pm)) $ptxt = $pm[1] . '〜' . $pm[2] . '%';
        elseif (preg_match('/(?:<|未満|≦|以下)\s*(\d+(?:\.\d+)?)\s*%|(\d+(?:\.\d+)?)\s*%\s*(?:未満|以下)/u', $line, $pm)) $ptxt = trim($pm[0]);
        elseif (preg_match('/(\d+(?:\.\d+)?)\s*%/u', $line, $pm)) { $pct = (float)$pm[1]; $ptxt = $pm[1] . '%'; }
        $name = trim(preg_replace('/\s+/u', ' ', str_replace($cm[1], ' ', $line)));
        $name = trim(preg_replace('/(\d+(?:\.\d+)?\s*(?:~|-)?\s*(?:\d+(?:\.\d+)?)?\s*%.*$)|(政令番号.*$)|(管理番号.*$)|(第[12一二]種.*$)|(特定第.*$)/u', '', $name));
        $name = preg_replace('/^[\s:：・\-]+|[\s:：・\-]+$/u', '', preg_split('/\s{2,}|\t|\|/u', $name)[0] ?? $name);
        $no = '';
        if (preg_match('/政令番号\s*[:：]?\s*([12])\s*-\s*(\d{1,3})/u', $line, $nm)) { $no = $nm[1] . '-' . sprintf('%03d', (int)$nm[2]); if ($nm[1] === '1') $no = kp_fix_no($name, $no, (int)$nm[2], $out['notes']); }
        elseif (preg_match('/管理番号\s*[:：]?\s*(\d{1,3})/u', $line, $km)) $no = (string)kp_by_kanri((int)$km[1]);
        $out['comps'][] = array('name' => mb_substr($name, 0, 120), 'cas' => $cas, 'pct' => $pct, 'pct_text' => $ptxt, 'subst_no' => kp_subst($no) ? $no : '');
    }
    if (!$out['comps']) $out['notes'][] = 'CAS 番号のある成分の行が見つかりませんでした（SDS の「組成及び成分情報」の欄を確かめてください）';
    if (array_filter($out['comps'], fn($c) => $c['pct'] === null)) $out['notes'][] = '含有率が範囲や「未満」で書かれた成分は、含有率の数を空にしました。決め方は算出マニュアル（含有率）で確かめて入れてください';
    return $out;
}
/**
 * SDS に書かれた政令番号と物質名が食い違わないか確かめる。令和5年3月以前の SDS の「政令番号」は旧い番号（今の管理番号）のことがある
 * （例：旧 1-300 はトルエン、今の 1-300 は 1,1,2,2-テトラクロロエタン）。名前で当たる物質の管理番号が書かれた番号と同じなら、その物質にする。
 */
function kp_fix_no(string $name, string $no, int $written, array &$notes): string
{
    $n = kp_norm($name); $x = $n !== '' ? (kp_name_index()[$n] ?? null) : null;
    if ($x === null || $x === $no) return $no;
    $sx = kp_subst($x);
    if ($written > 0 && $sx && (int)$sx['kanri'] === $written) { $notes[] = '「' . $name . '」の政令番号 ' . $no . ' は旧い番号と見て、今の政令番号 ' . $x . '（管理番号 ' . $sx['kanri'] . '）にしました。SDS の版を確かめてください'; return $x; }
    $notes[] = '「' . $name . '」は名前では ' . $x . ' に当たりますが、SDS の番号は ' . $no . ' です。番号を空にしたので、確かめて入れてください';
    return '';
}
/** AI に SDS の本文を読ませて、成分の下書きを作る（JSON で返させ、CAS のチェックディジットと一覧にある番号だけを通す）。 */
function kp_ai_sds(string $text): array
{
    if (KP_AI_URL === '') throw new RuntimeException('AI の設定（KP_AI_URL）がありません。');
    $text = mb_substr($text, 0, 12000);
    $sys = "あなたは化学品の安全データシート（SDS）を読み、成分を台帳に写す手伝いをします。渡された SDS の本文だけを根拠にします。\n"
         . "決まり:\n- SDS に書いてあることだけを使う。書いていない値は null にする。推測で埋めない。\n"
         . "- components には「組成及び成分情報」の成分を全部入れる。name は SDS の物質名、cas は CAS 番号、pct は含有率（質量%）が1つの数で書かれているときだけ数、範囲や「未満」なら null にして pct_text に書いてあるとおり写す。\n"
         . "- 化管法（PRTR）の政令番号（例 1-347）や管理番号（例 300）が SDS に書いてあれば no・kanri に書いてあるとおり写す。無ければ null。\n"
         . "- evidence には根拠にした SDS の文を短く写す（3つまで）。\n"
         . '- 出力は次の形の JSON だけ: {"product":"製品名","maker":"会社名","components":[{"name":"トルエン","cas":"108-88-3","pct":30,"pct_text":"30%","no":"1-347","kanri":300}],"evidence":["…"]}';
    $body = array('model' => KP_AI_MODEL, 'temperature' => 0, 'max_tokens' => 1200, 'messages' => array(array('role' => 'system', 'content' => $sys), array('role' => 'user', 'content' => "SDS の本文:\n" . $text)));
    if (str_starts_with((string)KP_AI_MODEL, 'gemma4')) $body['think'] = false;   // 考える途中の文で答えが切れないように
    $ch = curl_init(KP_AI_URL);
    curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 150, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_values(array_filter(array('Content-Type: application/json', KP_AI_KEY !== '' ? 'Authorization: Bearer ' . KP_AI_KEY : '')))));
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException('AI につながりません：' . $err);
    $txt = trim((string)(json_decode((string)$res, true)['choices'][0]['message']['content'] ?? ''));
    if ($code >= 400 || $txt === '') throw new RuntimeException('AI から下書きが返りませんでした（HTTP ' . $code . '）。');
    if (!preg_match('/\{.*\}/su', $txt, $m) || !is_array($j = json_decode($m[0], true))) throw new RuntimeException('AI の答えを読めませんでした。もう一度押すか、手で入れてください。');
    $out = array('name' => mb_substr((string)($j['product'] ?? ''), 0, 120), 'maker' => mb_substr((string)($j['maker'] ?? ''), 0, 120), 'comps' => array(), 'notes' => array(),
        'evidence' => array_slice(array_map(fn($s) => mb_substr((string)$s, 0, 120), (array)($j['evidence'] ?? array())), 0, 3));
    foreach ((array)($j['components'] ?? array()) as $c) {
        if (!is_array($c)) continue;
        $cas = kp_cas((string)($c['cas'] ?? '')); $pct = is_numeric($c['pct'] ?? null) && (float)$c['pct'] >= 0 && (float)$c['pct'] <= 100 ? (float)$c['pct'] : null;
        $name = mb_substr(trim((string)($c['name'] ?? '')), 0, 120); if ($name === '' && $cas === '') continue;
        $no = ''; $w = 0;
        if (preg_match('/^([12])\s*-\s*(\d{1,3})$/', mb_convert_kana((string)($c['no'] ?? ''), 'as', 'UTF-8'), $nm)) { $no = $nm[1] . '-' . sprintf('%03d', (int)$nm[2]); $w = $nm[1] === '1' ? (int)$nm[2] : 0; }
        if ($no !== '' && kp_subst($no)) $no = kp_fix_no($name, $no, $w, $out['notes']);
        if (!kp_subst($no) && is_numeric($c['kanri'] ?? null)) $no = (string)kp_by_kanri((int)$c['kanri']);
        if (($c['cas'] ?? '') !== '' && $cas === '') $out['notes'][] = '「' . $name . '」の CAS 番号（' . $c['cas'] . '）はチェックディジットが合わないので外しました';
        $out['comps'][] = array('name' => $name, 'cas' => $cas, 'pct' => $pct, 'pct_text' => mb_substr((string)($c['pct_text'] ?? ($pct !== null ? $pct . '%' : '')), 0, 40), 'subst_no' => kp_subst($no) ? $no : '');
    }
    return $out;
}
/** 成分の CSV（物質名, CAS, 含有率, 政令番号または管理番号）を読む。 */
function kp_comp_csv(string $text): array
{
    $rows = array(); $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    foreach (preg_split('/\R/u', trim($text)) as $i => $line) {
        if (trim($line) === '') continue;
        $c = str_getcsv($line); $c = array_map(fn($x) => trim((string)$x), $c + array('', '', '', ''));
        if ($i === 0 && !kp_cas($c[1]) && kp_num($c[2]) === null && preg_match('/物質|名|name/iu', $c[0])) continue;   // 見出し
        $no = ''; $x = mb_convert_kana($c[3], 'as', 'UTF-8');
        if (preg_match('/^([12])-(\d{1,3})$/', $x, $m)) $no = $m[1] . '-' . sprintf('%03d', (int)$m[2]); elseif (ctype_digit($x)) $no = (string)kp_by_kanri((int)$x);
        $pct = kp_num(str_replace('%', '', $c[2]));
        $rows[] = array('name' => mb_substr($c[0], 0, 120), 'cas' => kp_cas($c[1]) ?: mb_substr($c[1], 0, 20), 'pct' => $pct !== null && $pct >= 0 && $pct <= 100 ? $pct : null, 'pct_text' => mb_substr($c[2], 0, 40), 'subst_no' => kp_subst($no) ? $no : '');
    }
    return $rows;
}

/* ================= 画面の共通部品 ================= */
function kp_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');
    $c = h(KP_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="robots" content="noindex"><meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#0b524c;--ink:#16201f;--mut:#5d6866;--line:#dde6e4;--paper:#f5f9f8;--ng:#c62828;--ok:#0a7a4e;--soft:#e3f3f0}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1100px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:17px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #c5d1ce}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px}.btn[disabled]{opacity:.5}'
       . '.kt{display:inline-block;border-radius:99px;padding:0 9px;font-size:11.5px;font-weight:800;white-space:nowrap}.kt.k1{background:#e3f3f0;color:#0b524c;border:1px solid #a8d5cd}.kt.kt{background:#7a1f1f;color:#fff}.kt.k2{background:#eef0f2;color:#4b5563;border:1px solid #d1d5db}'
       . '.lv{display:inline-block;border-radius:7px;padding:1px 9px;font-size:12.5px;font-weight:900;white-space:nowrap}.lv.over,.lv.yes{background:#fdeaea;color:#a11d1d;border:1px solid #eab6b6}.lv.near{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.lv.ok,.lv.no{background:#e7f6ee;color:#0a5c3b;border:1px solid #a9d9bf}.lv.unk,.lv.dxn{background:#eef0f2;color:#4b5563;border:1px solid #d1d5db}'
       . 'input[type=text],input[type=password],input[type=date],input[type=search],input[type=number],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:90px;line-height:1.7}'
       . 'label.f{display:block;font-size:13.5px;font-weight:800;margin:10px 0 4px}label.c{display:inline-flex;gap:5px;align-items:center;margin:2px 12px 2px 0;font-size:14px}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.grid3>*{min-width:0}.grid4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.grid4>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#eef5f3;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}tr.sum td{font-weight:900;background:#f3f8f7}'
       . 'table.inp td{padding:4px}table.inp input,table.inp select{padding:6px 8px;font-size:15px;border-radius:8px}'
       . 'dl.meta{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:3px 14px;margin:0;font-size:13.5px}dl.meta dt{color:var(--mut)}dl.meta dd{margin:0;word-break:break-word}'
       . '.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px}.stat b{display:block;font-size:24px;line-height:1.2}.stat span{font-size:12.5px;color:var(--mut)}a.stat{text-decoration:none;color:var(--ink)}'
       . '.bar{position:relative;height:9px;background:#e6eeec;border-radius:99px;overflow:hidden;margin-top:4px;min-width:90px}.bar i{position:absolute;left:0;top:0;bottom:0;border-radius:99px;background:var(--ok)}.bar.near i{background:#e0a100}.bar.over i{background:var(--ng)}'
       . '.note{background:#fff8e6;border:1px solid #e9c46a;color:#5e4500;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f6ee;border:1px solid #9ed3b6;color:#0a5c3b;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.warn{color:#a11d1d;font-size:12.5px;font-weight:700}.fybar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.fybar select{width:auto}'
       . 'details.box{background:#f6faf9;border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin:8px 0}'
       . '[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:700px){.grid2,.grid3{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}nav.tabs{margin-left:0;width:100%}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff;font-size:10.5pt}.card{border:0;padding:0;margin:0 0 10px}.wrap{max-width:none;padding:0}.blk{break-inside:avoid}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
       . 'table.form{border:1.5px solid #333}table.form th,table.form td{border:1px solid #555;padding:5px 7px;font-size:12.5px}table.form th{background:#f1f1f1;white-space:normal;width:14em}'
       . '</style></head><body>';
}
function kp_top(string $on = ''): void
{
    $tabs = array('' => 'ホーム', 'products' => '製品と成分', 'usage' => '使用量', 'totals' => '取扱量と届出', 'wds' => 'WDS', 'search' => '検索', 'subst' => '物質の一覧');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kp_u()) . '"><img src="kprtr-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage PRTR・WDS 台帳<small>' . h(KP_ORG_NAME) . '</small></span></a><nav class="tabs">';
    foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kp_u($p)) . '">' . h($t) . '</a>';
    echo '</nav></div></header><div class="wrap">';
    if (KP_DEMO) echo '<div class="demo">これはデモです。入っているのは架空の会社の見本のデータで、あなた専用です（ほかの人には見えません）。2日たつと消えます。製品や使用量を足したり、WDS を作ったりして試せます。</div>';
}
function kp_foot(): void
{
    echo '<p class="mut noprint" style="margin-top:16px">届出の判定は、入れた記録から出した<b>目安</b>です。届出の要否・対象物質・排出量の算出は、<a href="' . h(KP_TEBIKI_URL) . '" target="_blank" rel="noopener">PRTR届出の手引き</a>・<a href="' . h(KP_MANUAL_URL) . '" target="_blank" rel="noopener">PRTR排出量等算出マニュアル</a>と、届出先の都道府県等で確認してください。物質の一覧は施行令 別表第一・第二（<a href="' . h(kp_u('subst')) . '">一覧と出どころ</a>）。</p>';
    echo '</div><footer>Kurage PRTR・WDS 台帳';
    if (KP_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kprtr-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kp_csrf(): string { if (empty($_SESSION['kp_csrf'])) $_SESSION['kp_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kp_csrf']) . '">'; }
function kp_csrf_ok(): bool { return isset($_SESSION['kp_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kp_csrf'], (string)$_POST['csrf']); }
// ログインの印は、置いたフォルダと合言葉から作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function kp_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)KP_PASS); }
function kp_in(): bool { return KP_DEMO || (isset($_SESSION['kp_in']) && hash_equals(kp_fp(), (string)$_SESSION['kp_in'])); }
function kp_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function kp_404(): void { http_response_code(404); kp_head('見つかりません｜Kurage PRTR・WDS 台帳'); kp_top(''); echo '<div class="card"><h1>見つかりません</h1><a class="btn" href="' . h(kp_u()) . '">ホームへ</a></div>'; kp_foot(); }
function kp_lv(string $lv): string { return '<span class="lv ' . h($lv) . '">' . h(array('over' => '目安以上', 'near' => '目安に近い', 'ok' => '目安未満', 'dxn' => '施設で判定', 'yes' => '届出の対象になりそう', 'no' => '要件に当たらない', 'unk' => '判定できない')[$lv] ?? $lv) . '</span>'; }
function kp_bar(float $ratio, string $lv): string { return '<div class="bar ' . h($lv) . '"><i style="width:' . round(min(100, $ratio * 100), 1) . '%"></i></div>'; }
/** 年度・事業所の選択（GET のまま切り替える）。 */
function kp_ctx(): array
{
    $sites = kp_all('SELECT * FROM sites ORDER BY id');
    $fy = (int)($_GET['fy'] ?? ($_SESSION['kp_fy'] ?? 0));
    if ($fy < 2000 || $fy > 2100) { $fy = (int)(kp_one('SELECT MAX(fy) m FROM usages')['m'] ?? 0) ?: kp_fy_now() - 1; }
    $_SESSION['kp_fy'] = $fy;
    $sid = (int)($_GET['site'] ?? ($_SESSION['kp_site'] ?? 0));
    if (!array_filter($sites, fn($s) => (int)$s['id'] === $sid)) $sid = $sites ? (int)$sites[0]['id'] : 0;
    $_SESSION['kp_site'] = $sid;
    return array($fy, $sid, $sites, $sid ? kp_site($sid) : null);
}
function kp_ctx_bar(string $p, int $fy, int $sid, array $sites, array $extra = array()): string
{
    $fys = array_map('intval', array_column(kp_all('SELECT DISTINCT fy FROM usages UNION SELECT DISTINCT fy FROM releases ORDER BY fy DESC'), 'fy'));
    foreach (array(kp_fy_now(), kp_fy_now() - 1, $fy) as $y) if (!in_array($y, $fys, true)) $fys[] = $y;
    rsort($fys);
    $o = '<form class="fybar noprint" method="get"><input type="hidden" name="p" value="' . h($p) . '">';
    foreach ($extra as $k => $v) $o .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    $o .= '<select name="fy" onchange="this.form.submit()">'; foreach ($fys as $y) $o .= '<option value="' . $y . '"' . ($y === $fy ? ' selected' : '') . '>' . h(kp_fy_name($y)) . '</option>'; $o .= '</select>';
    $o .= '<select name="site" onchange="this.form.submit()">'; foreach ($sites as $s) $o .= '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $sid ? ' selected' : '') . '>' . h($s['name']) . '</option>'; $o .= '</select><noscript><button class="btn sm">切り替える</button></noscript></form>';
    return $o;
}

/* ================= 入口 ================= */
if (PHP_SAPI !== 'cli' || getenv('KP_WEB_TEST')) {
    session_name('kprtr_' . substr(hash('sha256', __DIR__), 0, 12)); session_start();
    $p = (string)($_GET['p'] ?? '');
    if (($_GET['api'] ?? '') === 'mcp') { kp_api_mcp(); exit; }
    if ($p === 'login' || !kp_in()) { kp_page_login(); exit; }
    switch ($p) {
        case 'settings': kp_page_settings(); break;
        case 'site': kp_page_site((int)($_GET['id'] ?? 0)); break;
        case 'products': kp_page_products(); break;
        case 'product': kp_page_product((int)($_GET['id'] ?? 0)); break;
        case 'product_edit': kp_page_product_edit((int)($_GET['id'] ?? 0)); break;
        case 'sds': kp_page_sds(); break;
        case 'usage': kp_page_usage(); break;
        case 'totals': kp_page_totals(); break;
        case 'release': kp_page_release(); break;
        case 'form': kp_page_form(); break;
        case 'wds': kp_page_wds_list(); break;
        case 'wds_edit': kp_page_wds_edit((int)($_GET['id'] ?? 0)); break;
        case 'wds_view': kp_page_wds_view((int)($_GET['id'] ?? 0)); break;
        case 'wds_print': kp_page_wds_print((int)($_GET['id'] ?? 0)); break;
        case 'search': kp_page_search(); break;
        case 'subst': kp_page_subst(); break;
        case 'cas': kp_page_cas(); break;
        case 'csv': kp_page_csv(); break;
        case 'logout': $_SESSION = array(); header('Location: ' . kp_u()); break;
        default: kp_page_home();
    }
}

/* ================= 画面 ================= */
function kp_page_login(): void
{
    $err = '';
    if (kp_post()) {
        if (KP_PASS !== '' && hash_equals((string)KP_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kp_in'] = kp_fp(); header('Location: ' . kp_u()); return; }
        $err = KP_PASS === '' ? '合言葉（KP_PASS）が設定されていません。kprtr_config.php に書いてください。' : '合言葉が違います。';
        usleep(600000);
    }
    kp_head('ログイン｜Kurage PRTR・WDS 台帳'); kp_top('login');
    echo '<div class="card" style="max-width:420px;margin:30px auto"><h1>ログイン</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<form method="post"><label class="f">合言葉</label><input type="password" name="pass" autocomplete="current-password" autofocus><p style="margin-top:12px"><button class="btn">入る</button></p></form></div>';
    kp_foot();
}

function kp_page_home(): void
{
    [$fy, $sid, $sites] = kp_ctx();
    $n_prod = (int)kp_db()->query('SELECT COUNT(*) FROM products')->fetchColumn();
    $n_un = 0; foreach (kp_all('SELECT * FROM components') as $c) if (!kp_match($c)) $n_un++;
    $n_wds = (int)kp_db()->query('SELECT COUNT(*) FROM wds')->fetchColumn();
    kp_head('ホーム｜Kurage PRTR・WDS 台帳'); kp_top('');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">' . h(kp_fy_name($fy)) . 'の届出の目安</h1><span style="flex:1"></span>' . kp_ctx_bar('', $fy, $sid, $sites) . '</div>';
    echo '<p class="mut" style="margin-top:6px">PRTR の届出は、前の年度（4月〜3月）の排出量・移動量を、毎年4月1日〜6月30日に事業所ごとに届け出ます（PRTR届出の手引き）。</p>';
    if (!$sites) echo '<p>まず「設定」で会社の従業員の数を入れ、「＋ 事業所」で事業所（業種）を登録してください。次に「製品と成分」で原材料を登録し、「使用量」に年度の使用量を入れます。</p>';
    echo '<div class="grid4" style="margin-top:8px"><a class="stat" href="' . h(kp_u('products')) . '"><b>' . $n_prod . '</b><span>製品（原材料）</span></a><a class="stat" href="' . h(kp_u('products', array('unmatched' => 1))) . '"><b' . ($n_un ? ' style="color:#a11d1d"' : '') . '>' . $n_un . '</b><span>一覧に当たらない成分（対象外の物質を含む）</span></a>'
       . '<a class="stat" href="' . h(kp_u('wds')) . '"><b>' . $n_wds . '</b><span>WDS（廃棄物データシート）</span></a><a class="stat" href="' . h(kp_u('settings')) . '"><b>' . h(kp_set('employees') !== '' ? kp_set('employees') . '人' : '—') . '</b><span>従業員の数（事業者全体・設定）</span></a></div></div>';
    foreach ($sites as $s) {
        $tot = kp_totals($fy, (int)$s['id']); $j = kp_judge($s, $tot);
        echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h2 style="margin:0">' . h($s['name']) . '</h2>' . kp_lv($j['level']) . '<span style="flex:1"></span><a class="btn sm" href="' . h(kp_u('totals', array('fy' => $fy, 'site' => $s['id']))) . '">取扱量と届出</a><a class="btn gray sm" href="' . h(kp_u('usage', array('fy' => $fy, 'site' => $s['id']))) . '">使用量</a><a class="btn gray sm" href="' . h(kp_u('site', array('id' => $s['id']))) . '">事業所を直す</a></div>';
        echo '<p style="margin-top:6px"><b>' . h($j['msg']) . '</b></p><div class="scroll-x"><table><tr><th>要件</th><th>記録</th><th>目安</th></tr>';
        foreach ($j['checks'] as $c) echo '<tr><td>' . h($c['t']) . '</td><td>' . h($c['v']) . '</td><td>' . ($c['ok'] === null ? '<span class="mut">未入力</span>' : ($c['ok'] ? '当たる' : '当たらない')) . '</td></tr>';
        echo '</table></div>';
        $top = array_filter($tot['subst'], fn($t) => $t['level'] === 'over' || $t['level'] === 'near');
        if ($top) {
            echo '<h3>目安以上・目安に近い物質</h3><div class="scroll-x"><table><tr><th>物質</th><th>区分</th><th class="n">年間取扱量</th><th class="n">目安</th><th></th></tr>';
            foreach ($top as $no => $t) echo '<tr><td><b>' . h($t['s']['disp']) . '</b><br><span class="mut">政令番号 ' . h($no) . '・管理番号 ' . (int)$t['s']['kanri'] . '</span></td><td>' . kp_kind_tag($t['s']) . '</td><td class="n">' . h(kp_q($t['kg'], 1)) . ' kg</td><td class="n">' . h(kp_q($t['limit'])) . ' kg</td><td>' . kp_lv($t['level']) . kp_bar($t['ratio'], $t['level']) . '</td></tr>';
            echo '</table></div>';
        } elseif (!$tot['rows']) echo '<p class="mut">' . h(kp_fy_name($fy)) . 'の使用量はまだ入っていません。</p>';
        if ($tot['unmatched'] || $tot['nopct'] || $tot['badqty']) echo '<p class="warn">確かめが要る行：照合できない成分 ' . count($tot['unmatched']) . '・含有率が無い成分 ' . count($tot['nopct']) . '・量が出ない使用量 ' . count($tot['badqty']) . '</p>';
        echo '</div>';
    }
    echo '<p class="noprint"><a class="btn ghost sm" href="' . h(kp_u('site')) . '">＋ 事業所</a> <a class="btn gray sm" href="' . h(kp_u('settings')) . '">設定（届出者・従業員の数）</a> <a class="btn gray sm" href="' . h(kp_u('cas')) . '">CAS の対応表</a></p>';
    kp_foot();
}

function kp_page_settings(): void
{
    $keys = array('employees' => '常時使用する従業員の数（事業者全体・人）', 'corp_no' => '法人番号', 'applicant_addr' => '届出者の住所', 'applicant_name' => '届出者の氏名（法人は名称及び代表者の氏名）',
        'contact_dept' => '担当の部署', 'contact_name' => '担当者の氏名', 'contact_tel' => '電話番号', 'contact_mail' => '電子メールアドレス');
    $msg = ''; $err = '';
    if (kp_post()) {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        else {
            $e = trim((string)($_POST['employees'] ?? '')); if ($e !== '' && kp_num($e) === null) $err = '従業員の数は数で入れてください。';
            else { foreach ($keys as $k => $t) kp_set($k, mb_substr(trim((string)($_POST[$k] ?? '')), 0, 200)); if ($e !== '') kp_set('employees', (string)(int)kp_num($e)); $msg = '保存しました。'; }
        }
    }
    kp_head('設定｜Kurage PRTR・WDS 台帳'); kp_top('');
    echo '<div class="card" style="max-width:760px"><h1>設定（届出者・従業員の数）</h1>' . ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kp_csrf();
    foreach ($keys as $k => $t) echo '<label class="f">' . h($t) . '</label><input type="text" name="' . h($k) . '" value="' . h(kp_set($k)) . '"' . ($k === 'employees' ? ' inputmode="numeric"' : '') . '>';
    echo '<p class="mut" style="margin-top:6px">従業員の数は、事業者全体で常時使用される従業員の数（21人以上が要件・施行令第四条第二号）。事業所ごとの従業員の数（届出書に書く数・前年4月1日現在）は、事業所の画面に入れます。届出者と担当者は届出書の下書きに出ます。</p>';
    echo '<p style="margin-top:14px"><button class="btn">保存</button> <a class="btn gray" href="' . h(kp_u()) . '">戻る</a></p></form></div>';
    kp_foot();
}

function kp_page_site(int $id): void
{
    $s = $id ? kp_site($id) : null; if ($id && !$s) { kp_404(); return; }
    $err = '';
    if (kp_post()) {
        $v = array('name' => trim((string)($_POST['name'] ?? '')), 'address' => trim((string)($_POST['address'] ?? '')), 'employees' => kp_num((string)($_POST['employees'] ?? '')), 'industry' => (string)($_POST['industry'] ?? ''),
            'industry_code' => trim((string)($_POST['industry_code'] ?? '')), 'facilities' => implode(',', array_intersect(array_keys(kp_special_facilities()), (array)($_POST['facilities'] ?? array()))), 'note' => trim((string)($_POST['note'] ?? '')));
        if ($v['industry'] !== 'none' && !in_array($v['industry'], kp_industries(), true)) $v['industry'] = '';
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $s) { kp_db()->prepare('DELETE FROM sites WHERE id = ?')->execute(array($id)); header('Location: ' . kp_u()); return; }
        elseif ($v['name'] === '') $err = '事業所の名前を入れてください。';
        else {
            $a = array($v['name'], $v['address'], $v['employees'] !== null ? (int)$v['employees'] : null, $v['industry'], $v['industry_code'], $v['facilities'], $v['note']);
            if ($s) kp_db()->prepare('UPDATE sites SET name=?, address=?, employees=?, industry=?, industry_code=?, facilities=?, note=? WHERE id=?')->execute(array_merge($a, array($id)));
            else kp_db()->prepare('INSERT INTO sites (name, address, employees, industry, industry_code, facilities, note, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute(array_merge($a, array(kp_now())));
            header('Location: ' . kp_u()); return;
        }
        $s = array_merge($s ?: array(), $v);
    }
    $s = $s ?: array('name' => '', 'address' => '', 'employees' => null, 'industry' => '', 'industry_code' => '', 'facilities' => '', 'note' => '');
    kp_head(($id ? '事業所を直す' : '事業所を登録') . '｜Kurage PRTR・WDS 台帳'); kp_top('');
    echo '<div class="card" style="max-width:780px"><h1>' . ($id ? '事業所を直す' : '事業所を登録') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kp_csrf()
       . '<label class="f">事業所の名前</label><input type="text" name="name" value="' . h($s['name']) . '" required placeholder="例：本社工場">'
       . '<label class="f">所在地</label><input type="text" name="address" value="' . h($s['address']) . '" placeholder="例：○○県○○市○○町1-2-3">'
       . '<div class="grid2"><div><label class="f">事業所の従業員の数（人・届出書に書く数）</label><input type="text" inputmode="numeric" name="employees" value="' . h($s['employees']) . '"></div><div><label class="f">業種コード（手引きの業種コード・届出先一覧）</label><input type="text" name="industry_code" value="' . h($s['industry_code']) . '" placeholder="例：2400"></div></div>'
       . '<label class="f">主たる事業の業種（施行令第三条の対象業種）</label><select name="industry"><option value="">（選ぶ）</option>';
    foreach (kp_industries() as $i) echo '<option' . ($i === $s['industry'] ? ' selected' : '') . '>' . h($i) . '</option>';
    echo '<option value="none"' . ($s['industry'] === 'none' ? ' selected' : '') . '>対象業種ではない</option></select>';
    echo '<label class="f">特別要件施設（取扱量にかかわらず届出の対象になりうる・施行令第四条第一号ハ〜ヘ）</label>';
    $fac = explode(',', (string)$s['facilities']); foreach (kp_special_facilities() as $k => $t) echo '<label class="c"><input type="checkbox" name="facilities[]" value="' . h($k) . '"' . (in_array($k, $fac, true) ? ' checked' : '') . '> ' . h($t) . '</label><br>';
    echo '<label class="f">メモ（届出先の窓口・担当など）</label><textarea name="note">' . h($s['note']) . '</textarea>'
       . '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h(kp_u()) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この事業所と、その使用量・排出量の記録を消します。よろしいですか？\')">事業所を消す</button>';
    echo '</p></form></div>';
    kp_foot();
}

/* ----- 製品と成分 ----- */
function kp_page_products(): void
{
    $q = trim((string)($_GET['q'] ?? '')); $un = !empty($_GET['unmatched']);
    $ps = kp_all('SELECT p.*, (SELECT COUNT(*) FROM components c WHERE c.product_id = p.id) n FROM products p' . ($q !== '' ? ' WHERE p.name LIKE ? OR p.maker LIKE ?' : '') . ' ORDER BY p.name', $q !== '' ? array("%$q%", "%$q%") : array());
    kp_head('製品と成分｜Kurage PRTR・WDS 台帳'); kp_top('products');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">製品（原材料）と成分</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kp_u('product_edit')) . '">＋ 製品を足す</a><a class="btn gray sm" href="' . h(kp_u('csv', array('t' => 'components'))) . '">成分の CSV</a></div>';
    echo '<form method="get" class="fybar" style="margin-top:8px"><input type="hidden" name="p" value="products"><input type="search" name="q" value="' . h($q) . '" placeholder="製品名・メーカーで探す" style="max-width:320px"><label class="c"><input type="checkbox" name="unmatched" value="1"' . ($un ? ' checked' : '') . '> 照合できていない成分がある製品だけ</label><button class="btn gray sm">探す</button></form>';
    echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>製品名</th><th>メーカー</th><th>成分</th><th>化管法の対象</th><th>SDS</th></tr>';
    $shown = 0;
    foreach ($ps as $p) {
        $cs = kp_comps((int)$p['id']); $tags = array(); $nu = 0;
        foreach ($cs as $c) { $m = kp_match($c); if (!$m) { $nu++; continue; } $s = kp_subst($m['no']); $tags[] = kp_kind_tag($s) . ' ' . h($s['disp']) . ($c['pct'] !== null ? ' ' . h(kp_q($c['pct'])) . '%' : ''); }
        if ($un && !$nu) continue; $shown++;
        echo '<tr><td><a href="' . h(kp_u('product', array('id' => $p['id']))) . '"><b>' . h($p['name']) . '</b></a></td><td>' . h($p['maker']) . '</td><td class="n">' . (int)$p['n'] . ($nu ? '<br><span class="warn">未照合 ' . $nu . '</span>' : '') . '</td><td>' . ($tags ? implode('<br>', $tags) : '<span class="mut">なし</span>') . '</td><td>' . ($p['sds_name'] ? 'あり' . ($p['sds_date'] ? '<br><span class="mut">' . h($p['sds_date']) . '</span>' : '') : '<span class="mut">なし</span>') . '</td></tr>';
    }
    echo '</table></div>' . (!$shown ? '<p class="mut">ありません。「＋ 製品を足す」から、SDS を見ながら成分を登録してください。</p>' : '') . '</div>';
    kp_foot();
}
function kp_comp_table(array $cs, bool $links = true): string
{
    $o = '<div class="scroll-x"><table><tr><th>成分（SDS の物質名）</th><th>CAS</th><th class="n">含有率</th><th>化管法の照合</th></tr>';
    foreach ($cs as $c) {
        $m = kp_match($c); $s = $m ? kp_subst($m['no']) : null; $lim = $s && $s['kind'] === 1 ? kp_pct_limit($s) : null;
        $o .= '<tr><td><b>' . h($c['name']) . '</b></td><td>' . h($c['cas']) . ($c['cas'] !== '' && $c['cas'] !== null && kp_cas((string)$c['cas']) === '' ? '<br><span class="warn">CAS の形が違う</span>' : '') . '</td>'
            . '<td class="n">' . ($c['pct'] !== null ? h(kp_q($c['pct'], 4)) . '%' : '<span class="mut">—</span>') . ($c['pct_text'] !== '' && $c['pct_text'] !== null && ($c['pct'] === null || $c['pct_text'] !== kp_q($c['pct'], 4) . '%') ? '<br><span class="mut">SDS：' . h($c['pct_text']) . '</span>' : '') . '</td><td>';
        if ($s) {
            $o .= kp_kind_tag($s) . ' <b>' . h($s['disp']) . '</b><br><span class="mut">政令番号 ' . h($s['no']) . '・管理番号 ' . (int)$s['kanri'] . '・' . h(kp_how_name($m['how'])) . '</span>';
            if ($s['conv'] !== '') $o .= '<br><span class="mut">含有率は「' . h($s['conv']) . '」に換算した値で入れる（施行令第四条）</span>';
            if ($lim !== null && $c['pct'] !== null && (float)$c['pct'] < $lim) $o .= '<br><span class="warn">含有率が ' . h(kp_q($lim)) . '% 未満なので、取扱量に入れません</span>';
            if ($lim !== null && $c['pct'] === null) $o .= '<br><span class="warn">含有率が無いので、取扱量に入りません</span>';
            if ($s['kind'] === 2) $o .= '<br><span class="mut">第二種は PRTR の届出の対象ではありません（SDS の制度の対象）</span>';
        } else $o .= '<span class="mut">一覧に当たらない（対象外か、名前・CAS が違う）</span>';
        $o .= '</td></tr>';
    }
    return $o . '</table></div>';
}
function kp_page_product(int $id): void
{
    $p = kp_product($id); if (!$p) { kp_404(); return; }
    $cs = kp_comps($id);
    $used = kp_all('SELECT u.fy, s.name sname, u.site_id, COUNT(*) n FROM usages u JOIN sites s ON s.id = u.site_id WHERE u.product_id = ? GROUP BY u.fy, u.site_id ORDER BY u.fy DESC', array($id));
    kp_head($p['name'] . '｜Kurage PRTR・WDS 台帳'); kp_top('products');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kp_u('products')) . '">← 製品の一覧</a></p>';
    if (!empty($_GET['e'])) echo '<div class="err">' . h((string)$_GET['e']) . '</div>';   // SDS を付けられなかったとき（大きすぎる・PDF でない）
    echo '<div class="card"><h1>' . h($p['name']) . '</h1><dl class="meta"><dt>メーカー</dt><dd>' . h($p['maker']) . '</dd><dt>SDS</dt><dd>' . ($p['sds_name'] && is_file(kp_dir() . '/sds/' . $id . '.pdf') ? '<a href="' . h(kp_u('sds', array('id' => $id))) . '" target="_blank">' . h($p['sds_name']) . '</a>' : '（未登録）') . ($p['sds_date'] ? '　作成・改訂 ' . h($p['sds_date']) : '') . '</dd>'
       . ($p['note'] ? '<dt>メモ</dt><dd style="white-space:pre-wrap">' . h($p['note']) . '</dd>' : '') . '</dl>';
    echo '<p class="noprint" style="margin-top:10px"><a class="btn gray sm" href="' . h(kp_u('product_edit', array('id' => $id))) . '">製品と成分を直す</a></p></div>';
    echo '<div class="card"><h2>成分と化管法の照合（' . count($cs) . '件）</h2>' . ($cs ? kp_comp_table($cs) : '<p class="mut">成分がありません。</p>')
       . '<p class="mut" style="margin-top:6px">照合は、人が入れた政令番号 → CAS の対応表（<a href="' . h(kp_u('cas')) . '">台帳の中の表</a>）→ 名前が一覧と同じ、の順です。CAS 番号の一覧は同梱していません（再配布に CAS の許可が要るため）。</p></div>';
    if ($used) { echo '<div class="card"><h2>使用量の記録</h2><ul>'; foreach ($used as $u) echo '<li><a href="' . h(kp_u('usage', array('fy' => $u['fy'], 'site' => $u['site_id']))) . '">' . h(kp_fy_name((int)$u['fy']) . '・' . $u['sname']) . '</a>（' . (int)$u['n'] . '行）</li>'; echo '</ul></div>'; }
    kp_foot();
}
function kp_sds_save(int $pid, ?array $f): string
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > KP_MAX_MB * 1048576) return 'SDS の PDF が大きすぎるか、送れませんでした（' . KP_MAX_MB . 'MB まで）。';
    if ((string)file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') return 'SDS は PDF のファイルを選んでください。';
    $d = kp_dir() . '/sds'; if (!is_dir($d)) mkdir($d, 0700, true);
    if (!move_uploaded_file($f['tmp_name'], $d . '/' . $pid . '.pdf') && !copy($f['tmp_name'], $d . '/' . $pid . '.pdf')) return 'SDS を保存できませんでした。';
    kp_db()->prepare('UPDATE products SET sds_name = ? WHERE id = ?')->execute(array(mb_substr(basename((string)$f['name']), 0, 200), $pid));
    return '';
}
function kp_comps_from_post(): array
{
    $out = array(); $n = (array)($_POST['c_name'] ?? array());
    foreach ($n as $i => $name) {
        $name = trim((string)$name); $cas = trim((string)($_POST['c_cas'][$i] ?? '')); $ptxt = trim((string)($_POST['c_pct'][$i] ?? '')); $no = trim((string)($_POST['c_no'][$i] ?? ''));
        if ($name === '' && $cas === '' && $ptxt === '') continue;
        $x = mb_convert_kana($no, 'as', 'UTF-8'); if (preg_match('/^([12])-(\d{1,3})$/', $x, $m)) $no = $m[1] . '-' . sprintf('%03d', (int)$m[2]); elseif (ctype_digit($x)) $no = (string)kp_by_kanri((int)$x); else $no = '';
        $pct = kp_num(str_replace('%', '', $ptxt));
        $out[] = array('name' => mb_substr($name, 0, 120), 'cas' => kp_cas($cas) ?: mb_substr($cas, 0, 20), 'pct' => $pct, 'pct_text' => mb_substr(trim((string)($_POST['c_ptxt'][$i] ?? '')), 0, 40), 'subst_no' => kp_subst($no) ? $no : '', 'raw_no' => trim((string)($_POST['c_no'][$i] ?? '')));
    }
    return $out;
}
function kp_page_product_edit(int $id): void
{
    $p = $id ? kp_product($id) : null; if ($id && !$p) { kp_404(); return; }
    $err = ''; $msg = ''; $draft = null; $sds_text = '';
    $v = $p ?: array('name' => '', 'maker' => '', 'sds_date' => '', 'note' => '', 'sds_name' => null);
    $comps = $id ? kp_comps($id) : array();
    if (kp_post()) {
        $act = (string)($_POST['act'] ?? 'save'); $sds_text = (string)($_POST['sds_text'] ?? '');
        $v = array_merge($v, array('name' => trim((string)($_POST['name'] ?? '')), 'maker' => trim((string)($_POST['maker'] ?? '')), 'sds_date' => trim((string)($_POST['sds_date'] ?? '')), 'note' => trim((string)($_POST['note'] ?? ''))));
        $comps = kp_comps_from_post();
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif (in_array($act, array('rules', 'ai', 'csv'), true)) {
            try {
                if ($act === 'csv') { $draft = array('comps' => kp_comp_csv((string)($_POST['csv_text'] ?? '')), 'notes' => array(), 'name' => '', 'maker' => ''); if (!$draft['comps']) throw new RuntimeException('CSV から成分を読めませんでした。'); }
                else {
                    if (trim($sds_text) === '') throw new RuntimeException('SDS の本文を貼ってください。');
                    if ($act === 'ai') {
                        $hits = array_values(array_filter($_SESSION['kp_ai'] ?? array(), fn($t) => $t > time() - 3600));
                        if (KP_DEMO && count($hits) >= 5) throw new RuntimeException('デモでは、AI の下書きは1時間に5回までです。');
                        $hits[] = time(); $_SESSION['kp_ai'] = $hits;
                        $draft = kp_ai_sds($sds_text);
                    } else $draft = kp_sds_rules($sds_text);
                }
                if ($v['name'] === '' && $draft['name'] !== '') $v['name'] = $draft['name'];
                if ($v['maker'] === '' && $draft['maker'] !== '') $v['maker'] = $draft['maker'];
                $comps = $draft['comps'];
                $msg = array('rules' => 'SDS の文', 'ai' => 'AI', 'csv' => 'CSV')[$act] . 'から成分の下書きを入れました。SDS と照らして確かめてから「保存」を押してください（押すまで保存されません）。';
            } catch (Throwable $e) { $err = $e->getMessage(); }
        } else {
            if (!empty($_POST['delete']) && $p) { kp_db()->prepare('DELETE FROM products WHERE id = ?')->execute(array($id)); @unlink(kp_dir() . '/sds/' . $id . '.pdf'); header('Location: ' . kp_u('products')); return; }
            if ($v['name'] === '') $err = '製品名を入れてください。';
            foreach ($comps as $c) {
                if ($err) break;
                if ($c['name'] === '') $err = '成分の物質名を入れてください（CAS か含有率だけの行があります）。';
                elseif ($c['pct'] !== null && ($c['pct'] < 0 || $c['pct'] > 100)) $err = '「' . $c['name'] . '」の含有率は 0〜100 の数で入れてください。';
                elseif ($c['raw_no'] !== '' && $c['subst_no'] === '') $err = '「' . $c['name'] . '」の政令番号・管理番号（' . $c['raw_no'] . '）は一覧にありません。';
            }
            if (!$err && array_sum(array_map(fn($c) => (float)$c['pct'], $comps)) > 100.0001) $err = '成分の含有率の合計が 100% を超えています。';
            if (!$err) {
                $db = kp_db(); $db->beginTransaction();
                $a = array($v['name'], $v['maker'], $v['sds_date'], $v['note'], kp_now());
                if ($p) $db->prepare('UPDATE products SET name=?, maker=?, sds_date=?, note=?, updated_at=? WHERE id=?')->execute(array_merge($a, array($id)));
                else { $db->prepare('INSERT INTO products (name, maker, sds_date, note, updated_at, created_at) VALUES (?,?,?,?,?,?)')->execute(array_merge($a, array(kp_now()))); $id = (int)$db->lastInsertId(); }
                $db->prepare('DELETE FROM components WHERE product_id = ?')->execute(array($id));
                $ins = $db->prepare('INSERT INTO components (product_id, name, cas, subst_no, pct, pct_text, sort) VALUES (?,?,?,?,?,?,?)');
                foreach (array_values($comps) as $i => $c) $ins->execute(array($id, $c['name'], $c['cas'], $c['subst_no'], $c['pct'], $c['pct_text'], $i));
                $db->commit();
                $e2 = kp_sds_save($id, $_FILES['sds'] ?? null);
                if (!empty($_POST['sds_del']) && $p) { @unlink(kp_dir() . '/sds/' . $id . '.pdf'); $db->prepare('UPDATE products SET sds_name = NULL WHERE id = ?')->execute(array($id)); }
                header('Location: ' . kp_u('product', array('id' => $id) + ($e2 !== '' ? array('e' => $e2) : array()))); return;
            }
        }
    }
    kp_head(($id ? '製品を直す' : '製品を足す') . '｜Kurage PRTR・WDS 台帳'); kp_top('products');
    echo '<div class="card" style="max-width:980px"><h1>' . ($id ? '製品と成分を直す' : '製品を足す') . '</h1>';
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . h($err) . '</div>';
    if ($draft && ($draft['notes'] || !empty($draft['evidence']))) echo '<div class="note">' . (!empty($draft['evidence']) ? '根拠にした文：' . h(implode('　／　', $draft['evidence'])) . '<br>' : '') . h(implode('。', $draft['notes'])) . ($draft['notes'] ? '。' : '') . '</div>';
    echo '<form method="post" enctype="multipart/form-data">' . kp_csrf();
    echo '<details class="box noprint"' . ($draft || $sds_text !== '' || !$id ? ' open' : '') . '><summary><b>SDS の本文を貼って成分の下書きを作る</b></summary>'
       . '<p class="mut" style="margin-top:6px">SDS（安全データシート）の文字を全部コピーして貼り、ボタンを押すと、「組成及び成分情報」の物質名・CAS 番号・含有率と、化管法の政令番号・管理番号を読み取って下の表に入れます。入れた値は下書きです。SDS と照らして確かめてから保存してください。</p>'
       . '<textarea name="sds_text" style="min-height:120px" placeholder="例：3. 組成及び成分情報　トルエン　108-88-3　30%　化管法 第1種 政令番号 1-347（管理番号 300）…">' . h($sds_text) . '</textarea>'
       . '<p style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn ghost sm" name="act" value="rules" formnovalidate>SDS の文から読み取る</button>' . (KP_AI_URL !== '' ? '<button class="btn ghost sm" name="act" value="ai" formnovalidate onclick="this.textContent=\'AI が読んでいます…（30秒ほど）\'">AI に下書きさせる</button>' : '') . '</p>'
       . '<p class="mut" style="margin-top:6px">CSV で入れるとき（1行に1成分：物質名, CAS, 含有率, 政令番号か管理番号）</p><textarea name="csv_text" style="min-height:60px" placeholder="トルエン,108-88-3,30,1-347"></textarea><p style="margin-top:6px"><button class="btn ghost sm" name="act" value="csv" formnovalidate>CSV から入れる</button></p></details>';
    echo '<div class="grid2"><div><label class="f">製品名</label><input type="text" name="name" value="' . h($v['name']) . '" required placeholder="例：ウレタン塗料 A"></div><div><label class="f">メーカー</label><input type="text" name="maker" value="' . h($v['maker']) . '"></div></div>';
    echo '<h3>成分</h3><p class="mut">含有率は質量%。金属化合物など（亜鉛・鉛・クロムなど）は、その元素に換算した含有率を入れます（施行令第四条）。政令番号（トルエンなら 1-347）か管理番号（300）を入れると、名前や CAS より先にそれで照合します。</p>';
    echo '<div class="scroll-x"><table class="inp" id="ct"><tr><th>物質名</th><th>CAS</th><th>含有率（%）</th><th>政令番号・管理番号</th><th>SDS の書き方（範囲など）</th></tr>';
    $rows = array_values($comps); for ($i = 0; $i < max(count($rows) + 3, 5); $i++) { $c = $rows[$i] ?? array('name' => '', 'cas' => '', 'pct' => null, 'subst_no' => '', 'pct_text' => '');
        echo '<tr><td><input type="text" name="c_name[]" value="' . h($c['name']) . '" style="min-width:12em"></td><td><input type="text" name="c_cas[]" value="' . h($c['cas']) . '" style="width:8.5em"></td><td><input type="text" inputmode="decimal" name="c_pct[]" value="' . h($c['pct'] !== null ? kp_q($c['pct'], 4) : '') . '" style="width:5.5em"></td><td><input type="text" name="c_no[]" value="' . h($c['subst_no'] ?? '') . '" style="width:6em" placeholder="1-347"></td><td><input type="text" name="c_ptxt[]" value="' . h($c['pct_text'] ?? '') . '" style="width:8em"></td></tr>'; }
    echo '</table></div><p class="noprint" style="margin-top:6px"><button type="button" class="btn gray sm" onclick="var t=document.getElementById(\'ct\'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll(\'input\').forEach(function(x){x.value=\'\'});t.appendChild(r)">＋ 行を足す</button></p>';
    if ($comps) echo '<h3>照合の結果（保存前の下書き）</h3>' . kp_comp_table($comps);
    echo '<div class="grid2"><div><label class="f">SDS（PDF・' . KP_MAX_MB . 'MB まで）</label><input type="file" name="sds" accept="application/pdf,.pdf">' . ($id && $v['sds_name'] ? '<p class="mut">いまの SDS：' . h($v['sds_name']) . '　<label><input type="checkbox" name="sds_del" value="1"> 外す</label></p>' : '') . '</div><div><label class="f">SDS の作成・改訂の日</label><input type="text" name="sds_date" value="' . h($v['sds_date']) . '" placeholder="例：2026-04-01"></div></div>';
    echo '<label class="f">メモ</label><textarea name="note" style="min-height:60px">' . h($v['note']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" name="act" value="save">保存</button><a class="btn gray" href="' . h($id ? kp_u('product', array('id' => $id)) : kp_u('products')) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この製品と成分・使用量の記録を消します。よろしいですか？\')">製品を消す</button>';
    echo '</p></form></div>';
    kp_foot();
}
function kp_page_sds(): void
{
    $p = kp_product((int)($_GET['id'] ?? 0)); $f = $p ? kp_dir() . '/sds/' . (int)$p['id'] . '.pdf' : '';
    if (!$p || !is_file($f)) { http_response_code(404); return; }
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string)$p['sds_name'])); header('Cache-Control: private, no-store');
    readfile($f);
}

/* ----- 使用量 ----- */
function kp_page_usage(): void
{
    [$fy, $sid, $sites, $site] = kp_ctx();
    if (!$site) { header('Location: ' . kp_u('site')); return; }
    $err = ''; $msg = '';
    if (kp_post()) {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif (!empty($_POST['del'])) { kp_db()->prepare('DELETE FROM usages WHERE id = ? AND fy = ? AND site_id = ?')->execute(array((int)$_POST['del'], $fy, $sid)); $msg = '消しました。'; }
        elseif (!empty($_POST['copy_from'])) {
            $from = (int)$_POST['copy_from']; $n = 0;
            foreach (kp_all('SELECT * FROM usages WHERE fy = ? AND site_id = ?', array($from, $sid)) as $u) { kp_db()->prepare('INSERT INTO usages (fy, site_id, product_id, kind, note, created_at) VALUES (?,?,?,?,?,?)')->execute(array($fy, $sid, $u['product_id'], $u['kind'], '', kp_now())); $n++; }
            $msg = $from . '年度の製品の行を ' . $n . '件写しました（量は空）。';
        } else {
            $pid = (int)($_POST['product_id'] ?? 0); $kind = ($_POST['kind'] ?? 'use') === 'make' ? 'make' : 'use';
            $f = array('purchase' => kp_num((string)($_POST['purchase'] ?? '')), 'stock_begin' => kp_num((string)($_POST['stock_begin'] ?? '')), 'stock_end' => kp_num((string)($_POST['stock_end'] ?? '')), 'qty' => kp_num((string)($_POST['qty'] ?? '')));
            $uid = (int)($_POST['uid'] ?? 0);
            if (!kp_product($pid)) $err = '製品を選んでください。';
            elseif (array_filter($f, fn($x) => $x !== null && $x < 0)) $err = '量は 0 以上の数で入れてください。';
            elseif ($f['qty'] === null && $f['purchase'] === null && $f['stock_begin'] === null && $f['stock_end'] === null) $err = '量を入れてください（年間の量か、購入量と在庫）。';
            elseif ($f['qty'] === null && (float)$f['purchase'] + (float)$f['stock_begin'] - (float)$f['stock_end'] < 0) $err = '購入量 ＋ 年度初めの在庫 − 年度末の在庫 がマイナスになります。';
            else {
                $a = array($pid, $kind, $f['purchase'], $f['stock_begin'], $f['stock_end'], $f['qty'], trim((string)($_POST['note'] ?? '')));
                if ($uid) kp_db()->prepare('UPDATE usages SET product_id=?, kind=?, purchase=?, stock_begin=?, stock_end=?, qty=?, note=? WHERE id=? AND fy=? AND site_id=?')->execute(array_merge($a, array($uid, $fy, $sid)));
                else kp_db()->prepare('INSERT INTO usages (product_id, kind, purchase, stock_begin, stock_end, qty, note, fy, site_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute(array_merge($a, array($fy, $sid, kp_now())));
                header('Location: ' . kp_u('usage', array('fy' => $fy, 'site' => $sid, 'ok' => 1))); return;
            }
        }
    }
    if (!empty($_GET['ok'])) $msg = '保存しました。';
    $us = kp_all('SELECT u.*, p.name pname, p.maker FROM usages u JOIN products p ON p.id = u.product_id WHERE u.fy = ? AND u.site_id = ? ORDER BY p.name, u.id', array($fy, $sid));
    $ps = kp_all('SELECT id, name, maker FROM products ORDER BY name');
    $edit = (int)($_GET['edit'] ?? 0); $eu = $edit ? (kp_one('SELECT * FROM usages WHERE id = ? AND fy = ? AND site_id = ?', array($edit, $fy, $sid)) ?: null) : null;
    kp_head('使用量｜Kurage PRTR・WDS 台帳'); kp_top('usage');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">製品の年間使用量・製造量</h1><span style="flex:1"></span>' . kp_ctx_bar('usage', $fy, $sid, $sites) . '</div>';
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . h($err) . '</div>';
    echo '<p class="mut" style="margin-top:6px">年間使用量 ＝ 年間購入量 ＋ 年度初めの在庫 − 年度末の在庫（PRTR排出量等算出マニュアル 第Ⅰ部 2-1）。量が分かっていれば「年間の量」に直接入れます。単位は kg。物質ごとの取扱量は「製品の量 × 含有率」で出ます（<a href="' . h(kp_u('totals', array('fy' => $fy, 'site' => $sid))) . '">取扱量と届出</a>）。</p>';
    echo '<div class="scroll-x"><table><tr><th>製品</th><th>区分</th><th class="n">購入量</th><th class="n">年度初めの在庫</th><th class="n">年度末の在庫</th><th class="n">年間の量</th><th>メモ</th><th></th></tr>';
    $sum = 0.0;
    foreach ($us as $u) {
        $q = kp_usage_qty($u); $sum += max(0, (float)$q);
        echo '<tr><td><a href="' . h(kp_u('product', array('id' => $u['product_id']))) . '"><b>' . h($u['pname']) . '</b></a><br><span class="mut">' . h($u['maker']) . '</span></td><td>' . ($u['kind'] === 'make' ? '製造' : '使用') . '</td><td class="n">' . h(kp_q($u['purchase'])) . '</td><td class="n">' . h(kp_q($u['stock_begin'])) . '</td><td class="n">' . h(kp_q($u['stock_end'])) . '</td>'
           . '<td class="n"><b>' . ($q === null ? '<span class="warn">未入力</span>' : h(kp_q($q)) . ' kg') . '</b>' . ($u['qty'] !== null ? '<br><span class="mut">直接</span>' : '') . '</td><td>' . h($u['note']) . '</td>'
           . '<td class="noprint" style="white-space:nowrap"><a class="btn gray sm" href="' . h(kp_u('usage', array('fy' => $fy, 'site' => $sid, 'edit' => $u['id']))) . '#f">直す</a> <form method="post" style="display:inline">' . kp_csrf() . '<button class="btn gray sm" name="del" value="' . (int)$u['id'] . '" onclick="return confirm(\'この行を消します\')">消す</button></form></td></tr>';
    }
    echo '<tr class="sum"><td colspan="5">合計（製品の量）</td><td class="n">' . h(kp_q($sum)) . ' kg</td><td colspan="2"></td></tr></table></div>' . (!$us ? '<p class="mut">' . h(kp_fy_name($fy)) . 'の行はまだありません。</p>' : '') . '</div>';
    $v = $eu ?: array('id' => 0, 'product_id' => (int)($_GET['product'] ?? 0), 'kind' => 'use', 'purchase' => null, 'stock_begin' => null, 'stock_end' => null, 'qty' => null, 'note' => '');
    echo '<div class="card noprint" id="f"><h2>' . ($eu ? '行を直す' : '行を足す') . '</h2>';
    if (!$ps) echo '<p>先に「製品と成分」で製品を登録してください。</p>';
    else {
        echo '<form method="post">' . kp_csrf() . '<input type="hidden" name="uid" value="' . (int)$v['id'] . '"><div class="grid2"><div><label class="f">製品</label><select name="product_id">';
        foreach ($ps as $p) echo '<option value="' . (int)$p['id'] . '"' . ((int)$p['id'] === (int)$v['product_id'] ? ' selected' : '') . '>' . h($p['name'] . ($p['maker'] ? '（' . $p['maker'] . '）' : '')) . '</option>';
        echo '</select></div><div><label class="f">区分</label><select name="kind"><option value="use">使用（原材料・資材として使った）</option><option value="make"' . ($v['kind'] === 'make' ? ' selected' : '') . '>製造（対象物質を含む製品を作った）</option></select></div></div>';
        echo '<div class="grid4"><div><label class="f">年間購入量（kg）</label><input type="text" inputmode="decimal" name="purchase" value="' . h(kp_q($v['purchase'], 6)) . '"></div><div><label class="f">年度初めの在庫（kg）</label><input type="text" inputmode="decimal" name="stock_begin" value="' . h(kp_q($v['stock_begin'], 6)) . '"></div>'
           . '<div><label class="f">年度末の在庫（kg）</label><input type="text" inputmode="decimal" name="stock_end" value="' . h(kp_q($v['stock_end'], 6)) . '"></div><div><label class="f">または 年間の量（kg）</label><input type="text" inputmode="decimal" name="qty" value="' . h(kp_q($v['qty'], 6)) . '"></div></div>';
        echo '<label class="f">メモ（根拠：購入の記録・在庫表など）</label><input type="text" name="note" value="' . h($v['note']) . '"><p style="margin-top:10px"><button class="btn">' . ($eu ? '直す' : '足す') . '</button>' . ($eu ? ' <a class="btn gray" href="' . h(kp_u('usage', array('fy' => $fy, 'site' => $sid))) . '">やめる</a>' : '') . '</p></form>';
        $prev = array_map('intval', array_column(kp_all('SELECT DISTINCT fy FROM usages WHERE site_id = ? AND fy <> ? ORDER BY fy DESC', array($sid, $fy)), 'fy'));
        if ($prev && !$us) { echo '<form method="post" style="margin-top:10px">' . kp_csrf() . '<label class="f">前の年度の製品の行を写す（量は空で写す）</label><select name="copy_from" style="width:auto">'; foreach ($prev as $y) echo '<option value="' . $y . '">' . $y . '年度</option>'; echo '</select> <button class="btn gray sm">写す</button></form>'; }
    }
    echo '</div>';
    kp_foot();
}

/* ----- 取扱量と届出の目安 ----- */
function kp_lines_table(array $lines, bool $withkg = false): string
{
    $o = '<div class="scroll-x"><table><tr><th>製品</th><th>成分</th><th class="n">製品の量</th><th class="n">含有率</th>' . ($withkg ? '<th class="n">物質の量</th>' : '') . '</tr>';
    foreach ($lines as $l) $o .= '<tr><td><a href="' . h(kp_u('product', array('id' => $l['product_id']))) . '">' . h($l['product']) . '</a>' . ($l['kind'] === 'make' ? '（製造）' : '') . '</td><td>' . h($l['comp']) . (isset($l['no']) ? '<br><span class="mut">政令番号 ' . h($l['no']) . '</span>' : '') . '</td><td class="n">' . h(kp_q($l['qty'])) . ' kg</td><td class="n">' . ($l['pct'] !== null ? h(kp_q($l['pct'], 4)) . '%' : '<span class="warn">—</span>' . ($l['pct_text'] !== '' ? '<br><span class="mut">' . h($l['pct_text']) . '</span>' : '')) . '</td>' . ($withkg ? '<td class="n">' . h(kp_q($l['kg'], 3)) . ' kg</td>' : '') . '</tr>';
    return $o . '</table></div>';
}
function kp_page_totals(): void
{
    [$fy, $sid, $sites, $site] = kp_ctx();
    if (!$site) { header('Location: ' . kp_u('site')); return; }
    $tot = kp_totals($fy, $sid); $j = kp_judge($site, $tot);
    $rel = array(); foreach (kp_all('SELECT * FROM releases WHERE fy = ? AND site_id = ?', array($fy, $sid)) as $r) $rel[$r['subst_no']] = $r;
    kp_head('取扱量と届出の目安｜Kurage PRTR・WDS 台帳'); kp_top('totals');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">物質ごとの年間取扱量と届出の目安</h1><span style="flex:1"></span>' . kp_ctx_bar('totals', $fy, $sid, $sites) . '</div>';
    echo '<p style="margin-top:8px">' . kp_lv($j['level']) . ' <b>' . h($j['msg']) . '</b></p><div class="scroll-x"><table><tr><th>要件（施行令第三条・第四条）</th><th>記録</th><th>目安</th></tr>';
    foreach ($j['checks'] as $c) echo '<tr><td>' . h($c['t']) . '</td><td>' . h($c['v']) . '</td><td>' . ($c['ok'] === null ? '<span class="mut">未入力</span>' : ($c['ok'] ? '当たる' : '当たらない')) . '</td></tr>';
    echo '</table></div><p class="mut" style="margin-top:6px">年間取扱量 ＝ Σ（製品の年間使用量・製造量 × 含有率 ÷ 100）。含有率が 1%（特定第一種は 0.1%）未満の成分は入れません。目安は、第一種 1t（1,000kg）以上・特定第一種 0.5t（500kg）以上（施行令第四条）。<b>目安。手引きと所轄で確認してください。</b></p>';
    echo '<p class="noprint" style="display:flex;gap:6px;flex-wrap:wrap"><a class="btn sm" href="' . h(kp_u('form', array('fy' => $fy, 'site' => $sid))) . '" target="_blank">届出書の下書きを印刷</a><a class="btn gray sm" href="' . h(kp_u('csv', array('t' => 'totals', 'fy' => $fy, 'site' => $sid))) . '">取扱量の CSV</a><a class="btn gray sm" href="' . h(kp_u('csv', array('t' => 'form', 'fy' => $fy, 'site' => $sid))) . '">排出量・移動量の CSV</a><a class="btn gray sm" href="' . h(kp_u('usage', array('fy' => $fy, 'site' => $sid))) . '">使用量を入れる</a></p></div>';
    echo '<div class="card"><h2>第一種指定化学物質の年間取扱量（' . count($tot['subst']) . '物質）</h2>';
    if (!$tot['subst']) echo '<p class="mut">取扱量に入る物質がありません。使用量と、製品の成分（照合と含有率）を確かめてください。</p>';
    else {
        echo '<div class="scroll-x"><table><tr><th>物質</th><th>区分</th><th class="n">年間取扱量</th><th class="n">目安</th><th>判定</th><th>排出量・移動量</th></tr>';
        foreach ($tot['subst'] as $no => $t) {
            $r = $rel[$no] ?? null; $sumr = $r ? array_sum(array_map(fn($k) => (float)$r[$k], array_keys(kp_release_cols()))) : null;
            echo '<tr><td><b>' . h($t['s']['disp']) . '</b><br><span class="mut">政令番号 ' . h($no) . '・管理番号 ' . (int)$t['s']['kanri'] . ($t['s']['conv'] !== '' ? '・' . h($t['s']['conv']) . '換算' : '') . '</span>'
               . '<details><summary class="mut">内訳（' . count($t['lines']) . '）</summary>' . kp_lines_table($t['lines'], true) . '</details></td><td>' . kp_kind_tag($t['s']) . '</td>'
               . '<td class="n"><b>' . h(kp_q($t['kg'], 1)) . ' kg</b>' . ($t['make'] > 0 ? '<br><span class="mut">製造 ' . h(kp_q($t['make'], 1)) . '・使用 ' . h(kp_q($t['use'], 1)) . '</span>' : '') . '</td><td class="n">' . h(kp_q($t['limit'])) . ' kg</td>'
               . '<td>' . kp_lv($t['level']) . ($t['level'] !== 'dxn' ? kp_bar($t['ratio'], $t['level']) : '<br><span class="mut">ダイオキシン類は特定施設の設置で判定</span>') . '</td>'
               . '<td class="noprint"><a class="btn ' . ($t['level'] === 'over' && !$r ? '' : 'gray ') . 'sm" href="' . h(kp_u('release', array('fy' => $fy, 'site' => $sid, 'no' => $no))) . '">' . ($r ? '直す' : '入れる') . '</a>' . ($r ? '<br><span class="mut">合計 ' . h(kp_q($sumr, 1)) . ' kg</span>' : ($t['level'] === 'over' ? '<br><span class="warn">未入力</span>' : '')) . '</td></tr>';
        }
        echo '</table></div>';
    }
    echo '</div>';
    $extra = array_diff_key($rel, $tot['subst']);
    if ($extra) { echo '<div class="card"><h2>取扱量の目安とは別に、排出量・移動量を入れた物質</h2><p class="mut">特別要件施設で測定が義務づけられている物質などです。</p><ul>'; foreach ($extra as $no => $r) { $s = kp_subst($no); echo '<li><a href="' . h(kp_u('release', array('fy' => $fy, 'site' => $sid, 'no' => $no))) . '">' . h(($s['disp'] ?? $no) . '（政令番号 ' . $no . '）') . '</a></li>'; } echo '</ul></div>'; }
    echo '<div class="card noprint"><h2>ほかの物質の排出量・移動量を入れる</h2><form method="get" class="fybar"><input type="hidden" name="p" value="release"><input type="hidden" name="fy" value="' . $fy . '"><input type="hidden" name="site" value="' . $sid . '"><input type="text" name="no" placeholder="政令番号（例 1-347）" style="max-width:220px"><button class="btn gray sm">開く</button></form></div>';
    $chk = array('unmatched' => array('照合できない成分（' . count($tot['unmatched']) . '）', '化管法の一覧に当たらない成分です。対象外の物質なら問題ありません。名前の書き方が違う・CAS の対応表に無いときは、製品の画面で政令番号を入れてください。'),
        'nopct' => array('含有率が無い成分（' . count($tot['nopct']) . '）', '対象物質ですが、含有率が入っていないので取扱量に入っていません。'),
        'below' => array('含有率が少ないので入れていない成分（' . count($tot['below']) . '）', '含有率が 1%（特定第一種は 0.1%）未満の製品の成分は、使用量を把握しなくてよいとされています（算出マニュアル）。'),
        'second' => array('第二種指定化学物質（' . count($tot['second']) . '）', '第二種は PRTR の届出の対象ではありません。'));
    foreach ($chk as $k => $c) if ($tot[$k]) echo '<div class="card"><details' . ($k === 'unmatched' || $k === 'nopct' ? ' open' : '') . '><summary><b>' . h($c[0]) . '</b></summary><p class="mut" style="margin-top:6px">' . h($c[1]) . '</p>' . kp_lines_table($tot[$k]) . '</details></div>';
    if ($tot['badqty']) { echo '<div class="card"><h2 class="warn">量が出ない使用量の行（' . count($tot['badqty']) . '）</h2><ul>'; foreach ($tot['badqty'] as $u) echo '<li>' . h($u['pname']) . '：' . ($u['q'] === null ? '量が未入力' : '量がマイナス') . '</li>'; echo '</ul></div>'; }
    kp_foot();
}

/* ----- 排出量・移動量 ----- */
function kp_page_release(): void
{
    [$fy, $sid, $sites, $site] = kp_ctx();
    $no = (string)($_GET['no'] ?? ''); $x = mb_convert_kana($no, 'as', 'UTF-8'); if (preg_match('/^([12])-(\d{1,3})$/', $x, $m)) $no = $m[1] . '-' . sprintf('%03d', (int)$m[2]);
    $s = kp_subst($no);
    if (!$site || !$s || $s['kind'] !== 1) { kp_404(); return; }
    $r = kp_one('SELECT * FROM releases WHERE fy = ? AND site_id = ? AND subst_no = ?', array($fy, $sid, $no));
    $cols = kp_release_cols(); $err = '';
    if (kp_post()) {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $r) { kp_db()->prepare('DELETE FROM releases WHERE id = ?')->execute(array($r['id'])); header('Location: ' . kp_u('totals', array('fy' => $fy, 'site' => $sid))); return; }
        else {
            $v = array();
            foreach ($cols as $k => $t) { $v[$k] = kp_num((string)($_POST[$k] ?? '')); if ($v[$k] !== null && $v[$k] < 0) $err = $t . 'は 0 以上の数で入れてください。'; }
            $v['water_name'] = trim((string)($_POST['water_name'] ?? '')); $v['sewer_name'] = trim((string)($_POST['sewer_name'] ?? ''));
            $v['landfill_type'] = array_key_exists((string)($_POST['landfill_type'] ?? ''), kp_landfill_types()) ? (string)$_POST['landfill_type'] : '';
            $v['waste_methods'] = implode(',', array_intersect(array_keys(kp_waste_methods()), (array)($_POST['waste_methods'] ?? array())));
            $v['waste_kinds'] = implode(',', array_intersect(array_keys(kp_waste_kinds()), (array)($_POST['waste_kinds'] ?? array())));
            $v['method'] = implode(',', array_intersect(array_keys(kp_calc_methods()), (array)($_POST['method'] ?? array())));
            $v['basis'] = trim((string)($_POST['basis'] ?? ''));
            if (!$err && (float)$v['offsite'] > 0 && $v['waste_methods'] === '' && $v['waste_kinds'] === '') $err = '事業所の外への移動があるときは、廃棄物の処理方法か種類の少なくともどちらかを選んでください（PRTR届出の手引き）。';
            if (!$err) {
                $keys = array_keys($v);
                kp_db()->prepare('INSERT INTO releases (fy, site_id, subst_no, ' . implode(', ', $keys) . ', updated_at) VALUES (?,?,?,' . implode(',', array_fill(0, count($keys), '?')) . ',?) ON CONFLICT(fy, site_id, subst_no) DO UPDATE SET ' . implode(', ', array_map(fn($k) => "$k = excluded.$k", $keys)) . ', updated_at = excluded.updated_at')
                    ->execute(array_merge(array($fy, $sid, $no), array_values($v), array(kp_now())));
                header('Location: ' . kp_u('totals', array('fy' => $fy, 'site' => $sid))); return;
            }
            $r = array_merge($r ?: array(), $v);
        }
    }
    $r = $r ?: array_fill_keys(array_merge(array_keys($cols), array('water_name', 'sewer_name', 'landfill_type', 'waste_methods', 'waste_kinds', 'method', 'basis')), null);
    $tot = kp_totals($fy, $sid)['subst'][$no] ?? null;
    kp_head('排出量・移動量｜Kurage PRTR・WDS 台帳'); kp_top('totals');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kp_u('totals', array('fy' => $fy, 'site' => $sid))) . '">← 取扱量と届出（' . h(kp_fy_name($fy) . '・' . $site['name']) . '）</a></p>';
    echo '<div class="card" style="max-width:900px"><p class="mut" style="margin:0">' . kp_kind_tag($s) . ' 政令番号 ' . h($no) . '・管理番号 ' . (int)$s['kanri'] . '</p><h1>' . h($s['disp']) . ' の排出量・移動量</h1>';
    echo '<p class="mut">年間取扱量 ' . ($tot ? '<b>' . h(kp_q($tot['kg'], 1)) . ' kg</b>（' . kp_lv($tot['level']) . '）' : '（取扱量の記録なし）') . '。単位は kg' . ($no === KP_DIOXIN ? '（ダイオキシン類は mg-TEQ）' : '') . '/年。届出書には有効数字2桁で書きます（1kg 未満は小数1桁）。このシステムは自動で推計しません。算出の方法と根拠を下に残してください（施行規則第二条・第三条、算出マニュアル）。</p>';
    if ($err) echo '<div class="err">' . h($err) . '</div>';
    echo '<form method="post">' . kp_csrf() . '<div class="scroll-x"><table class="inp"><tr><th>区分</th><th>量（kg/年）</th><th>届出書の書き方</th><th>添える項目</th></tr>';
    foreach ($cols as $k => $t) {
        echo '<tr><td>' . h(in_array($k, array('sewer', 'offsite'), true) ? '移動量：' : '排出量：') . h($t) . '</td><td><input type="text" inputmode="decimal" name="' . h($k) . '" value="' . h(kp_q($r[$k], 6)) . '" style="width:8em"></td><td class="n">' . h(kp_sig2($r[$k] !== null ? (float)$r[$k] : null, $no === KP_DIOXIN)) . '</td><td>';
        if ($k === 'water') echo '<input type="text" name="water_name" value="' . h($r['water_name']) . '" placeholder="排出先の河川・湖沼・海域などの名称">';
        if ($k === 'landfill') { echo '<select name="landfill_type"><option value="">（埋立処分を行う場所）</option>'; foreach (kp_landfill_types() as $lk => $lt) echo '<option value="' . $lk . '"' . ((string)$r['landfill_type'] === (string)$lk ? ' selected' : '') . '>' . h($lt) . '</option>'; echo '</select>'; }
        if ($k === 'sewer') echo '<input type="text" name="sewer_name" value="' . h($r['sewer_name']) . '" placeholder="移動先の下水道終末処理施設の名称">';
        echo '</td></tr>';
    }
    echo '</table></div><p class="mut">排出・移動が無い区分は 0 を入れます（届出書では「0.0」）。空のままの区分は「未入力」として印刷に出ます。</p>';
    $wm = explode(',', (string)$r['waste_methods']); $wk = explode(',', (string)$r['waste_kinds']); $mt = explode(',', (string)$r['method']);
    echo '<label class="f">事業所の外へ移動した廃棄物の処理方法（複数可）</label>'; foreach (kp_waste_methods() as $k => $t) echo '<label class="c"><input type="checkbox" name="waste_methods[]" value="' . $k . '"' . (in_array((string)$k, $wm, true) ? ' checked' : '') . '>' . h($k . ' ' . $t) . '</label>';
    echo '<label class="f">廃棄物の種類（複数可）</label>'; foreach (kp_waste_kinds() as $k => $t) echo '<label class="c"><input type="checkbox" name="waste_kinds[]" value="' . $k . '"' . (in_array((string)$k, $wk, true) ? ' checked' : '') . '>' . h($k . ' ' . $t) . '</label>';
    echo '<label class="f">算出の方法（施行規則第二条・第三条）</label>'; foreach (kp_calc_methods() as $k => $t) echo '<label class="c"><input type="checkbox" name="method[]" value="' . $k . '"' . (in_array((string)$k, $mt, true) ? ' checked' : '') . '>' . h($t) . '</label>';
    echo '<label class="f">根拠のメモ（使った数値・測定の記録・業種別マニュアルなど）</label><textarea name="basis" placeholder="例：大気＝取扱量 × 排出係数（塗装工程・算出マニュアル）。廃塗料は処理業者の受入記録から。">' . h($r['basis']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h(kp_u('totals', array('fy' => $fy, 'site' => $sid))) . '">戻る</a>' . (!empty($r['id']) ? '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この物質の排出量・移動量を消します\')">消す</button>' : '') . '</p></form></div>';
    kp_foot();
}
/** 届出書の別紙に出す物質（目安以上の物質と、排出量・移動量を入れた物質）を管理番号の順に。 */
function kp_form_substs(int $fy, int $sid): array
{
    $tot = kp_totals($fy, $sid); $rel = array(); foreach (kp_all('SELECT * FROM releases WHERE fy = ? AND site_id = ?', array($fy, $sid)) as $r) $rel[$r['subst_no']] = $r;
    $nos = array_unique(array_merge(array_keys(array_filter($tot['subst'], fn($t) => $t['level'] === 'over')), array_keys($rel)));
    $out = array(); foreach ($nos as $no) if ($s = kp_subst($no)) $out[] = array('s' => $s, 'r' => $rel[$no] ?? null, 't' => $tot['subst'][$no] ?? null);
    usort($out, fn($a, $b) => $a['s']['kanri'] <=> $b['s']['kanri']);
    return $out;
}
function kp_page_form(): void
{
    [$fy, $sid, $sites, $site] = kp_ctx(); if (!$site) { kp_404(); return; }
    $list = kp_form_substs($fy, $sid); $cols = kp_release_cols();
    kp_head('届出書の下書き｜Kurage PRTR・WDS 台帳');
    echo '<div class="wrap" style="max-width:900px"><p class="noprint" style="margin:10px 0"><button class="btn" onclick="print()">印刷する</button> <a class="btn gray" href="' . h(kp_u('totals', array('fy' => $fy, 'site' => $sid))) . '">戻る</a></p>';
    echo '<div class="note noprint">これは届出書（様式第1・施行規則第五条）の項目に沿った<b>下書き</b>です。提出は PRTR届出システム（電子）などで行います。数値は有効数字2桁（1kg 未満は小数1桁）にしてあります。目安。手引きと所轄で確認してください。</div>';
    echo '<div class="card blk"><p style="text-align:right;margin:0" class="mut">' . h(kp_fy_name($fy)) . ' 把握分　作成 ' . date('Y年n月j日') . '</p><h1 style="text-align:center;font-size:19px;margin:6px 0 12px">第一種指定化学物質の排出量及び移動量の届出書（下書き）</h1>';
    echo '<table class="form"><tr><th>届出者 住所</th><td>' . h(kp_set('applicant_addr')) . '</td></tr><tr><th>届出者 氏名（名称及び代表者の氏名）</th><td>' . h(kp_set('applicant_name') ?: KP_ORG_NAME) . '</td></tr><tr><th>事業者の名称</th><td>' . h(KP_ORG_NAME) . '</td></tr><tr><th>法人番号</th><td>' . h(kp_set('corp_no')) . '</td></tr>'
       . '<tr><th>事業所の名称</th><td>' . h($site['name']) . '</td></tr><tr><th>事業所の所在地</th><td>' . h($site['address']) . '</td></tr><tr><th>事業所において常時使用される従業員の数</th><td>' . h($site['employees'] !== null ? $site['employees'] . ' 人' : '（未入力）') . '</td></tr>'
       . '<tr><th>主たる事業の業種・業種コード</th><td>' . h(($site['industry'] && $site['industry'] !== 'none' ? $site['industry'] : '（未入力）') . ($site['industry_code'] ? '　' . $site['industry_code'] : '')) . '</td></tr>'
       . '<tr><th>第一種指定化学物質の排出量及び移動量</th><td>別紙番号 1〜' . count($list) . ' のとおり</td></tr><tr><th>担当者</th><td>' . h(trim(kp_set('contact_dept') . '　' . kp_set('contact_name') . '　' . kp_set('contact_tel') . '　' . kp_set('contact_mail'))) . '</td></tr></table></div>';
    foreach ($list as $i => $x) {
        $s = $x['s']; $r = $x['r']; $dx = $s['no'] === KP_DIOXIN;
        echo '<div class="card blk" style="break-before:page"><p style="margin:0"><b>別紙番号 ' . ($i + 1) . '</b></p><h2 style="text-align:center">第一種指定化学物質の名称並びに排出量及び移動量</h2><table class="form">'
           . '<tr><th>第一種指定化学物質の名称</th><td colspan="2">' . h($s['name']) . '</td></tr><tr><th>第一種指定化学物質の管理番号</th><td>' . (int)$s['kanri'] . '</td><td>単位 ' . ($dx ? 'mg-TEQ' : 'kg') . '</td></tr>';
        foreach ($cols as $k => $t) {
            $v = $r && $r[$k] !== null ? kp_sig2((float)$r[$k], $dx) : '';
            $add = '';
            if ($k === 'water' && $r && $r['water_name']) $add = '排出先：' . $r['water_name'];
            if ($k === 'landfill' && $r && $r['landfill_type']) $add = '埋立処分を行う場所：' . kp_landfill_types()[$r['landfill_type']];
            if ($k === 'sewer' && $r && $r['sewer_name']) $add = '移動先の下水道終末処理施設：' . $r['sewer_name'];
            echo '<tr><th>' . (in_array($k, array('sewer', 'offsite'), true) ? '移動量' : '排出量') . '　' . h($t) . '</th><td class="n"><b>' . ($v !== '' ? h($v) : '<span class="warn">未入力</span>') . '</b></td><td>' . h($add) . '</td></tr>';
        }
        $wm = $r ? array_filter(explode(',', (string)$r['waste_methods'])) : array(); $wk = $r ? array_filter(explode(',', (string)$r['waste_kinds'])) : array();
        echo '<tr><th>当該物質を含む廃棄物の処理方法</th><td colspan="2">' . h(implode('、', array_map(fn($k) => $k . ' ' . kp_waste_methods()[$k], $wm))) . '</td></tr><tr><th>廃棄物の種類</th><td colspan="2">' . h(implode('、', array_map(fn($k) => $k . ' ' . kp_waste_kinds()[$k], $wk))) . '</td></tr></table>';
        echo '<p class="mut" style="margin-top:6px">（控え）年間取扱量 ' . ($x['t'] ? h(kp_q($x['t']['kg'], 1)) . ' kg' : '—') . '・算出の方法 ' . h($r ? implode('、', array_map(fn($k) => kp_calc_methods()[$k], array_filter(explode(',', (string)$r['method'])))) : '') . '・根拠 ' . h($r['basis'] ?? '') . '</p></div>';
    }
    if (!$list) echo '<div class="card"><p>届出の目安以上の物質も、排出量・移動量を入れた物質もありません。</p></div>';
    echo '</div><script>document.title=' . json_encode('PRTR届出書下書き_' . $fy . '_' . $site['name'], JSON_UNESCAPED_UNICODE) . '</script></body></html>';
}

/* ----- WDS ----- */
function kp_wds_blank(?array $site = null): array
{
    return array('doc_no' => '', 'date' => date('Y-m-d'), 'writer' => '', 'em_name' => KP_ORG_NAME . ($site ? '　' . $site['name'] : ''), 'em_dept' => '', 'em_addr' => $site['address'] ?? '', 'em_person' => '', 'em_tel' => '', 'em_fax' => '',
        'waste_name' => '', 'process' => '', 'process_attach' => '', 'kinds' => array(), 'kind_other' => '', 'special' => array(), 'tokuyu' => array(), 'comp_req' => array(), 'comp_other' => array(),
        'other' => array(), 'other_text' => '', 'precursor' => '', 'precursor_list' => array(), 'hazard' => '', 'hazards' => array(), 'flash_c' => '', 'ignite_c' => '', 'hazard_other' => '',
        'shape' => '', 'viscosity' => '', 'odor' => '', 'odor_kind' => '', 'color' => '', 'sg' => '', 'ph' => '', 'bp' => '', 'mp' => '', 'heat' => '', 'water_pct' => '',
        'stability' => '', 'stability_text' => '', 'pack_container' => '', 'pack_vehicle' => '', 'pack_other' => '', 'freq' => '', 'freq_text' => '', 'qty' => '', 'qty_unit' => 'kg', 'qty_per' => '月',
        'gasmask' => '', 'gasmask_type' => '', 'canister' => '', 'gloves' => '', 'goggles' => '', 'ppe_other' => '', 'fa_inhale' => '新鮮な空気の場所に移動し安静にする', 'fa_skin' => '多量の水で洗い流す', 'fa_eye' => '多量の水で洗い流す', 'fa_swallow' => '',
        'leak_remove' => '吸着マット・ほうき・スコップで回収する', 'leak_note' => '廃棄物に触れないようにする', 'fire_water' => '', 'fire_method' => '', 'caution_other' => '',
        'info_sds' => '', 'info_analysis' => '', 'info_sample' => '', 'sample_kind' => '', 'info_photo' => '', 'info_other' => '', 'info_other_text' => '', 'products' => array());
}
function kp_wds_from_post(): array
{
    $d = kp_wds_blank(); $str = fn($k, $n = 400) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $n);
    foreach ($d as $k => $v) if (is_string($v)) $d[$k] = $str($k, in_array($k, array('process', 'caution_other', 'stability_text'), true) ? 2000 : 400);
    $d['kinds'] = array_values(array_intersect(kp_wds_kinds(), (array)($_POST['kinds'] ?? array())));
    $d['special'] = array_values(array_intersect(kp_wds_special(), (array)($_POST['special'] ?? array())));
    $d['hazards'] = array_values(array_intersect(kp_wds_hazards(), (array)($_POST['hazards'] ?? array())));
    $d['precursor_list'] = array_values(array_intersect(kp_wds_precursors(), (array)($_POST['precursor_list'] ?? array())));
    foreach (array('tokuyu' => kp_wds_tokuyu(), 'other' => kp_wds_other()) as $k => $list) { $d[$k] = array(); foreach ($list as $i => $n) { $m = (string)($_POST[$k . '_m'][$i] ?? ''); if (isset(kp_wds_marks()[$m]) && $m !== '') $d[$k][$n] = $m; } }
    foreach (array('comp_req', 'comp_other') as $k) {
        $d[$k] = array();
        foreach ((array)($_POST[$k . '_name'] ?? array()) as $i => $n) {
            $row = array('name' => mb_substr(trim((string)$n), 0, 200), 'amount' => mb_substr(trim((string)($_POST[$k . '_amount'][$i] ?? '')), 0, 120), 'cas' => mb_substr(trim((string)($_POST[$k . '_cas'][$i] ?? '')), 0, 20), 'no' => mb_substr(trim((string)($_POST[$k . '_no'][$i] ?? '')), 0, 20));
            if ($row['name'] !== '' || $row['amount'] !== '' || $row['cas'] !== '') $d[$k][] = $row;
        }
    }
    $d['products'] = array_values(array_map('intval', (array)($_POST['products'] ?? array())));
    return $d;
}
function kp_wds_latest(int $id): ?array { return kp_one('SELECT * FROM wds_versions WHERE wds_id = ? ORDER BY ver DESC LIMIT 1', array($id)); }
/** 台帳の成分から「⑦ 情報伝達が義務付けられている危険・有害物質」の下書きを作る（第一種指定化学物質だけ。量・割合は原材料の含有率で、人が直す）。 */
function kp_wds_quote(array $pids): array
{
    $rows = array(); $seen = array();
    foreach ($pids as $pid) {
        $p = kp_product((int)$pid); if (!$p) continue;
        foreach (kp_comps((int)$pid) as $c) {
            $m = kp_match($c); $s = $m ? kp_subst($m['no']) : null; if (!$s || $s['kind'] !== 1) continue;
            $key = $s['no'] . '|' . $pid; if (isset($seen[$key])) continue; $seen[$key] = 1;
            $rows[] = array('name' => $s['disp'], 'no' => $s['no'] . '／' . $s['kanri'], 'cas' => kp_cas((string)$c['cas']), 'amount' => '原材料「' . $p['name'] . '」中 ' . ($c['pct'] !== null ? kp_q($c['pct'], 4) . '%' : ($c['pct_text'] ?: '含有率不明')) . '（廃棄物中の量・割合に直す）');
        }
    }
    return $rows;
}
function kp_page_wds_list(): void
{
    $ws = kp_all('SELECT w.*, s.name sname, (SELECT MAX(ver) FROM wds_versions v WHERE v.wds_id = w.id) ver FROM wds w LEFT JOIN sites s ON s.id = w.site_id ORDER BY w.updated_at DESC');
    kp_head('WDS（廃棄物データシート）｜Kurage PRTR・WDS 台帳'); kp_top('wds');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">WDS（廃棄物データシート）</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kp_u('wds_edit')) . '">＋ WDS を作る</a></div>';
    echo '<p class="mut" style="margin-top:6px">環境省「廃棄物情報の提供に関するガイドライン（第3版・令和7年12月）」の WDS 様式の16項目に沿って、廃棄物ごとに作ります。直すたびに新しい版として残り、変更履歴に出ます。化管法の第一種指定化学物質等取扱事業者は、産業廃棄物の処理を委託するとき、廃棄物に含まれる第一種指定化学物質の名称と量または割合を委託契約に含めることになりました（廃棄物処理法施行規則第8条の4の2第6号ヘ・令和8年1月施行）。</p>';
    echo '<div class="scroll-x"><table><tr><th>廃棄物の名称</th><th>事業所</th><th class="n">版</th><th>更新</th><th></th></tr>';
    foreach ($ws as $w) echo '<tr><td><a href="' . h(kp_u('wds_view', array('id' => $w['id']))) . '"><b>' . h($w['name']) . '</b></a></td><td>' . h($w['sname']) . '</td><td class="n">' . (int)$w['ver'] . '</td><td>' . h(substr($w['updated_at'], 0, 10)) . '</td><td><a class="btn gray sm" href="' . h(kp_u('wds_print', array('id' => $w['id']))) . '" target="_blank">印刷</a></td></tr>';
    echo '</table></div>' . (!$ws ? '<p class="mut">まだありません。</p>' : '') . '</div>';
    kp_foot();
}
function kp_marks_sel(string $name, int $i, string $cur): string { $o = '<select name="' . h($name) . '[' . $i . ']" style="width:auto;padding:3px 6px;font-size:14px">'; foreach (kp_wds_marks() as $k => $t) $o .= '<option value="' . h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . h($k === '' ? '—' : $k) . '</option>'; return $o . '</select>'; }
function kp_radio(string $name, array $opts, string $cur): string { $o = ''; foreach ($opts as $k => $t) $o .= '<label class="c"><input type="radio" name="' . h($name) . '" value="' . h($k) . '"' . ((string)$k === $cur ? ' checked' : '') . '> ' . h($t) . '</label>'; return $o; }
function kp_checks(string $name, array $opts, array $cur): string { $o = ''; foreach ($opts as $t) $o .= '<label class="c"><input type="checkbox" name="' . h($name) . '[]" value="' . h($t) . '"' . (in_array($t, $cur, true) ? ' checked' : '') . '> ' . h($t) . '</label>'; return $o; }
function kp_page_wds_edit(int $id): void
{
    $w = $id ? kp_one('SELECT * FROM wds WHERE id = ?', array($id)) : null; if ($id && !$w) { kp_404(); return; }
    $sites = kp_all('SELECT * FROM sites ORDER BY id'); $err = ''; $msg = '';
    $last = $id ? kp_wds_latest($id) : null;
    $sid = (int)($w['site_id'] ?? ($_GET['site'] ?? ($sites[0]['id'] ?? 0)));
    $d = $last ? array_merge(kp_wds_blank(), json_decode($last['data'], true) ?: array()) : kp_wds_blank($sid ? kp_site($sid) : null);
    $meta = array('change_kind' => $last ? '修正' : '新規', 'change_note' => '', 'author' => $last['author'] ?? '', 'confirmer' => $last['confirmer'] ?? '');
    if (kp_post()) {
        $d = kp_wds_from_post(); $sid = (int)($_POST['site_id'] ?? 0);
        $meta = array('change_kind' => in_array($_POST['change_kind'] ?? '', array('新規', '修正', '改訂'), true) ? (string)$_POST['change_kind'] : '修正', 'change_note' => mb_substr(trim((string)($_POST['change_note'] ?? '')), 0, 400), 'author' => mb_substr(trim((string)($_POST['author'] ?? '')), 0, 60), 'confirmer' => mb_substr(trim((string)($_POST['confirmer'] ?? '')), 0, 60));
        $act = (string)($_POST['act'] ?? 'save');
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif ($act === 'quote') {
            $q = kp_wds_quote($d['products']);
            $have = array_column($d['comp_req'], 'name'); $n = 0;
            foreach ($q as $r) if (!in_array($r['name'], $have, true)) { $d['comp_req'][] = $r; $have[] = $r['name']; $n++; }
            $msg = $q ? '台帳の成分から、第一種指定化学物質を ' . $n . '件引用しました。量・割合は廃棄物の中の値に直してください（原材料の含有率を使うこともできます・WDSガイドライン）。保存するまで保存されません。' : '選んだ製品に、照合できた第一種指定化学物質がありません。';
        } elseif (!empty($_POST['delete']) && $w) { kp_db()->prepare('DELETE FROM wds WHERE id = ?')->execute(array($id)); header('Location: ' . kp_u('wds')); return; }
        elseif ($d['waste_name'] === '') $err = '③ 廃棄物の名称を入れてください。';
        else {
            $db = kp_db(); $db->beginTransaction();
            if ($w) $db->prepare('UPDATE wds SET site_id = ?, name = ?, updated_at = ? WHERE id = ?')->execute(array($sid ?: null, $d['waste_name'], kp_now(), $id));
            else { $db->prepare('INSERT INTO wds (site_id, name, created_at, updated_at) VALUES (?,?,?,?)')->execute(array($sid ?: null, $d['waste_name'], kp_now(), kp_now())); $id = (int)$db->lastInsertId(); }
            $ver = (int)(kp_one('SELECT MAX(ver) m FROM wds_versions WHERE wds_id = ?', array($id))['m'] ?? 0) + 1;
            $db->prepare('INSERT INTO wds_versions (wds_id, ver, data, change_kind, change_note, author, confirmer, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute(array($id, $ver, json_encode($d, JSON_UNESCAPED_UNICODE), $ver === 1 ? '新規' : $meta['change_kind'], $meta['change_note'], $meta['author'], $meta['confirmer'], kp_now()));
            $db->commit();
            header('Location: ' . kp_u('wds_view', array('id' => $id, 'ok' => $ver))); return;
        }
    }
    $prods = kp_all('SELECT id, name FROM products ORDER BY name');
    kp_head(($id ? 'WDS を直す' : 'WDS を作る') . '｜Kurage PRTR・WDS 台帳'); kp_top('wds');
    echo '<div class="card" style="max-width:1000px"><h1>' . ($id ? 'WDS を直す（新しい版として保存）' : 'WDS を作る') . '</h1>';
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . h($err) . '</div>';
    echo '<p class="mut">環境省 WDS 様式（第3版）の項目です。一品目に一枚作ります。分からない欄は空のままでかまいません（処理業者と話し合って埋めます）。</p><form method="post">' . kp_csrf();
    $t = fn($k, $ph = '', $attr = '') => '<input type="text" name="' . h($k) . '" value="' . h($d[$k]) . '" placeholder="' . h($ph) . '"' . $attr . '>';
    echo '<div class="grid3"><div><label class="f">管理番号（WDS の番号）</label>' . $t('doc_no') . '</div><div><label class="f">① 作成年月日</label>' . $t('date', '2026-04-01') . '</div><div><label class="f">記入者</label>' . $t('writer') . '</div></div>';
    echo '<label class="f">事業所</label><select name="site_id"><option value="0">（選ばない）</option>'; foreach ($sites as $s) echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $sid ? ' selected' : '') . '>' . h($s['name']) . '</option>'; echo '</select>';
    echo '<h3>② 排出事業者の名称等</h3><div class="grid2"><div><label class="f">名称</label>' . $t('em_name') . '</div><div><label class="f">所属</label>' . $t('em_dept') . '</div></div><label class="f">所在地</label>' . $t('em_addr') . '<div class="grid3"><div><label class="f">担当者</label>' . $t('em_person') . '</div><div><label class="f">TEL</label>' . $t('em_tel') . '</div><div><label class="f">FAX</label>' . $t('em_fax') . '</div></div>';
    echo '<h3>③ 廃棄物の名称</h3>' . $t('waste_name', '例：塗装ブースの廃塗料スラッジ', ' required');
    echo '<h3>④ 廃棄物の発生工程</h3><textarea name="process" placeholder="使用原材料・有害物質や不純物の混入・排出場所など">' . h($d['process']) . '</textarea><label class="c"><input type="checkbox" name="process_attach" value="1"' . ($d['process_attach'] ? ' checked' : '') . '> 工程図等を添付</label>';
    echo '<h3>⑤ 廃棄物の種類</h3>' . kp_checks('kinds', kp_wds_kinds(), $d['kinds']) . $t('kind_other', 'その他の種類') . '<p class="mut" style="margin:6px 0 2px">次のいずれかに該当する場合（石綿含有・水銀使用製品・水銀含有ばいじん等／特別管理産業廃棄物）</p>' . kp_checks('special', kp_wds_special(), $d['special']);
    echo '<h3>⑥ 特定有害廃棄物（○ 含有・× 非含有・△ 含有の可能性あり）</h3><div class="grid3">'; foreach (kp_wds_tokuyu() as $i => $n) echo '<div>' . kp_marks_sel('tokuyu_m', $i, (string)($d['tokuyu'][$n] ?? '')) . ' ' . h($n) . '</div>'; echo '</div>';
    echo '<h3>⑦ 廃棄物の組成・成分情報</h3><p class="mut">「情報伝達が義務付けられている危険・有害物質」には、化管法の第一種指定化学物質等取扱事業者が、廃棄物に含まれる・付着している第一種指定化学物質の名称と量または割合を書きます。値に幅があるときは平均値などとその根拠を（例：12％（平均値）《10％〜15％》・WDSガイドライン）。</p>';
    echo '<details class="box"' . ($d['products'] ? ' open' : '') . '><summary><b>台帳の製品（この廃棄物の発生工程で使う原材料）から引用する</b></summary><p class="mut" style="margin-top:4px">製品を選んで「引用」を押すと、照合できた第一種指定化学物質を下の表に足します。</p>';
    foreach ($prods as $pr) echo '<label class="c"><input type="checkbox" name="products[]" value="' . (int)$pr['id'] . '"' . (in_array((int)$pr['id'], $d['products'], true) ? ' checked' : '') . '> ' . h($pr['name']) . '</label>';
    echo '<p style="margin-top:6px"><button class="btn ghost sm" name="act" value="quote" formnovalidate>台帳の成分から引用</button></p></details>';
    foreach (array('comp_req' => '情報伝達が義務付けられている危険・有害物質', 'comp_other' => 'その他主要成分') as $k => $title) {
        echo '<p style="margin:8px 0 2px"><b>' . h($title) . '</b></p><div class="scroll-x"><table class="inp"><tr><th>物質名又は品名</th><th>量・濃度</th><th>CAS登録番号</th>' . ($k === 'comp_req' ? '<th>政令番号／管理番号</th>' : '') . '</tr>';
        $rows = $d[$k]; for ($i = 0; $i < max(count($rows) + 2, 3); $i++) { $r = $rows[$i] ?? array('name' => '', 'amount' => '', 'cas' => '', 'no' => '');
            echo '<tr><td><input type="text" name="' . $k . '_name[]" value="' . h($r['name']) . '" style="min-width:12em"></td><td><input type="text" name="' . $k . '_amount[]" value="' . h($r['amount']) . '" style="min-width:10em"></td><td><input type="text" name="' . $k . '_cas[]" value="' . h($r['cas']) . '" style="width:8.5em"></td>' . ($k === 'comp_req' ? '<td><input type="text" name="' . $k . '_no[]" value="' . h($r['no'] ?? '') . '" style="width:8em"></td>' : '<input type="hidden" name="' . $k . '_no[]" value="">') . '</tr>'; }
        echo '</table></div>';
    }
    echo '<h3>⑧ その他含有物質</h3><div class="grid4">'; foreach (kp_wds_other() as $i => $n) echo '<div>' . kp_marks_sel('other_m', $i, (string)($d['other'][$n] ?? '')) . ' ' . h($n) . '</div>'; echo '</div>' . $t('other_text', 'その他（物質名）');
    echo '<h3>⑨ 水道水源における消毒副生成物前駆物質</h3>' . kp_radio('precursor', array('有' => '有', '無' => '無'), $d['precursor']) . '<br>' . kp_checks('precursor_list', kp_wds_precursors(), $d['precursor_list']);
    echo '<h3>⑩ 有害特性</h3>' . kp_radio('hazard', array('有' => '有', '無' => '無', '不明' => '不明'), $d['hazard']) . '<br>' . kp_checks('hazards', kp_wds_hazards(), $d['hazards']) . '<div class="grid3"><div><label class="f">引火性（℃）</label>' . $t('flash_c') . '</div><div><label class="f">自然発火性（℃）</label>' . $t('ignite_c') . '</div><div><label class="f">その他</label>' . $t('hazard_other') . '</div></div>';
    echo '<h3>⑪ 廃棄物の物理的・化学的性状</h3><p style="margin:0">形状：' . kp_radio('shape', array('固形' => '固形', '泥状' => '泥状', '液状' => '液状'), $d['shape']) . '　粘性（液状）：' . kp_radio('viscosity', array('無' => '無', '弱' => '弱', '中' => '中', '強' => '強'), $d['viscosity']) . '</p><p style="margin:0">臭気：' . kp_radio('odor', array('無' => '無', '弱' => '弱', '中' => '中', '強' => '強'), $d['odor']) . '</p>';
    echo '<div class="grid4"><div><label class="f">臭気の種類</label>' . $t('odor_kind') . '</div><div><label class="f">色</label>' . $t('color') . '</div><div><label class="f">比重</label>' . $t('sg') . '</div><div><label class="f">pH</label>' . $t('ph') . '</div><div><label class="f">沸点</label>' . $t('bp') . '</div><div><label class="f">融点</label>' . $t('mp') . '</div><div><label class="f">発熱量</label>' . $t('heat') . '</div><div><label class="f">水分（%）</label>' . $t('water_pct') . '</div></div>';
    echo '<h3>⑫ 品質安定性</h3>経時変化：' . kp_radio('stability', array('有' => '有', '無' => '無'), $d['stability']) . $t('stability_text', '有る場合は具体的に');
    echo '<h3>⑬ 荷姿</h3><div class="grid3"><div><label class="f">容器</label>' . $t('pack_container', 'ドラム缶など') . '</div><div><label class="f">車両</label>' . $t('pack_vehicle') . '</div><div><label class="f">その他</label>' . $t('pack_other') . '</div></div>';
    echo '<h3>⑭ 排出頻度・数量</h3>頻度：' . kp_radio('freq', array('スポット' => 'スポット', '継続予定' => '継続予定'), $d['freq']) . $t('freq_text', '例：月1回');
    echo '<div class="grid3"><div><label class="f">数量</label>' . $t('qty') . '</div><div><label class="f">単位</label><select name="qty_unit">'; foreach (array('kg', 't', 'L', 'm3', '本', '缶', '袋', '個') as $u) echo '<option' . ($u === $d['qty_unit'] ? ' selected' : '') . '>' . $u . '</option>'; echo '</select></div><div><label class="f">／</label><select name="qty_per">'; foreach (array('年', '月', '週', '日') as $u) echo '<option' . ($u === $d['qty_per'] ? ' selected' : '') . '>' . $u . '</option>'; echo '</select></div></div>';
    echo '<h3>⑮ 特別注意事項（取り扱う際に必要と考えられる注意事項）</h3><p style="margin:0">保護具：<label class="c"><input type="checkbox" name="gasmask" value="1"' . ($d['gasmask'] ? ' checked' : '') . '> ガスマスク着用</label><label class="c"><input type="checkbox" name="gloves" value="1"' . ($d['gloves'] ? ' checked' : '') . '> 保護手袋</label><label class="c"><input type="checkbox" name="goggles" value="1"' . ($d['goggles'] ? ' checked' : '') . '> 保護メガネ</label></p>';
    echo '<div class="grid3"><div><label class="f">ガスマスクの種類</label>' . $t('gasmask_type') . '</div><div><label class="f">吸収缶の種類</label>' . $t('canister') . '</div><div><label class="f">その他の保護具</label>' . $t('ppe_other') . '</div></div>';
    echo '<div class="grid2"><div><label class="f">応急処置：吸入時</label>' . $t('fa_inhale') . '</div><div><label class="f">皮膚付着時</label>' . $t('fa_skin') . '</div><div><label class="f">目に入った場合</label>' . $t('fa_eye') . '</div><div><label class="f">飲み込んだ場合</label>' . $t('fa_swallow', 'SDS に従う') . '</div>'
       . '<div><label class="f">漏洩時措置：除去方法</label>' . $t('leak_remove') . '</div><div><label class="f">除去作業時の注意</label>' . $t('leak_note') . '</div></div>';
    echo '<p style="margin:8px 0 0">火災時措置・水による消火：' . kp_radio('fire_water', array('可' => '可', '不可' => '不可'), $d['fire_water']) . '</p>' . $t('fire_method', '消火方法') . '<label class="f">その他の注意事項</label><textarea name="caution_other" style="min-height:60px">' . h($d['caution_other']) . '</textarea>';
    echo '<h3>⑯ その他の情報</h3>';
    foreach (array('info_sds' => 'SDS', 'info_analysis' => '分析表', 'info_sample' => 'サンプル', 'info_photo' => '写真', 'info_other' => 'その他') as $k => $tt) echo '<p style="margin:0">' . h($tt) . '：' . kp_radio($k, array('有' => '有', '無' => '無'), $d[$k]) . ($k === 'info_sample' ? '（' . kp_radio('sample_kind', array('均一' => '均一', '不均一' => '不均一', '疑似サンプル' => '疑似サンプル'), $d['sample_kind']) . '）' : '') . ($k === 'info_other' ? $t('info_other_text', '具体的には') : '') . '</p>';
    echo '<h3>変更履歴／内容確認</h3><div class="grid4"><div><label class="f">区分</label><select name="change_kind">'; foreach (array('新規', '修正', '改訂') as $k) echo '<option' . ($k === $meta['change_kind'] ? ' selected' : '') . '>' . $k . '</option>'; echo '</select></div><div><label class="f">排出事業者担当者</label><input type="text" name="author" value="' . h($meta['author']) . '"></div><div><label class="f">処理業者担当者</label><input type="text" name="confirmer" value="' . h($meta['confirmer']) . '"></div><div><label class="f">変更内容／備考</label><input type="text" name="change_note" value="' . h($meta['change_note']) . '"></div></div>';
    echo '<p class="mut">組成・成分が変わる改訂は「改訂」（WDS を新たに発行）、記載の軽微な修正は「修正」（WDSガイドライン）。</p>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" name="act" value="save">保存（' . ($last ? '版 ' . ((int)$last['ver'] + 1) : '版 1') . '）</button><a class="btn gray" href="' . h($id ? kp_u('wds_view', array('id' => $id)) : kp_u('wds')) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" formnovalidate onclick="return confirm(\'この WDS と全部の版を消します。よろしいですか？\')">WDS を消す</button>';
    echo '</p></form></div>';
    kp_foot();
}
function kp_page_wds_view(int $id): void
{
    $w = kp_one('SELECT w.*, s.name sname FROM wds w LEFT JOIN sites s ON s.id = w.site_id WHERE w.id = ?', array($id)); if (!$w) { kp_404(); return; }
    $vs = kp_all('SELECT * FROM wds_versions WHERE wds_id = ? ORDER BY ver DESC', array($id)); $d = json_decode($vs[0]['data'], true);
    kp_head($w['name'] . '｜WDS｜Kurage PRTR・WDS 台帳'); kp_top('wds');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kp_u('wds')) . '">← WDS の一覧</a></p>';
    if (!empty($_GET['ok'])) echo '<div class="ok-msg">版 ' . (int)$_GET['ok'] . ' として保存しました。</div>';
    echo '<div class="card"><p class="mut" style="margin:0">' . h($w['sname']) . '・WDS 管理番号 ' . h($d['doc_no'] ?: '—') . '</p><h1>' . h($w['name']) . '</h1><p class="noprint" style="display:flex;gap:6px;flex-wrap:wrap"><a class="btn sm" href="' . h(kp_u('wds_edit', array('id' => $id))) . '">直す（新しい版）</a><a class="btn gray sm" href="' . h(kp_u('wds_print', array('id' => $id))) . '" target="_blank">いまの版を印刷</a></p>';
    echo '<h3>⑦ 情報伝達が義務付けられている危険・有害物質</h3>' . ($d['comp_req'] ? '<div class="scroll-x"><table><tr><th>物質名</th><th>量・濃度</th><th>CAS</th><th>政令番号／管理番号</th></tr>' . implode('', array_map(fn($r) => '<tr><td>' . h($r['name']) . '</td><td>' . h($r['amount']) . '</td><td>' . h($r['cas']) . '</td><td>' . h($r['no'] ?? '') . '</td></tr>', $d['comp_req'])) . '</table></div>' : '<p class="mut">なし</p>') . '</div>';
    echo '<div class="card"><h2>版の履歴（変更履歴／内容確認欄）</h2><div class="scroll-x"><table><tr><th class="n">No.</th><th>日付</th><th>区分</th><th>排出事業者担当者</th><th>処理業者担当者</th><th>変更内容／備考</th><th></th></tr>';
    foreach ($vs as $v) echo '<tr><td class="n">' . (int)$v['ver'] . '</td><td>' . h(substr($v['created_at'], 0, 16)) . '</td><td>' . h($v['change_kind']) . '</td><td>' . h($v['author']) . '</td><td>' . h($v['confirmer']) . '</td><td>' . h($v['change_note']) . '</td><td><a class="btn gray sm" href="' . h(kp_u('wds_print', array('id' => $id, 'ver' => $v['ver']))) . '" target="_blank">この版を印刷</a></td></tr>';
    echo '</table></div></div>';
    kp_foot();
}
function kp_page_wds_print(int $id): void
{
    $w = kp_one('SELECT * FROM wds WHERE id = ?', array($id)); if (!$w) { kp_404(); return; }
    $ver = (int)($_GET['ver'] ?? 0);
    $v = $ver ? kp_one('SELECT * FROM wds_versions WHERE wds_id = ? AND ver = ?', array($id, $ver)) : kp_wds_latest($id); if (!$v) { kp_404(); return; }
    $d = array_merge(kp_wds_blank(), json_decode($v['data'], true) ?: array());
    $hist = kp_all('SELECT * FROM wds_versions WHERE wds_id = ? AND ver <= ? ORDER BY ver', array($id, (int)$v['ver']));
    $mk = fn(array $m, array $list) => implode('　', array_map(fn($n) => '（' . ($m[$n] ?? '　') . '）' . $n, $list));
    $yn = fn($x) => $x === '' ? '（ 有 ・ 無 ）' : '（' . $x . '）';
    $comp = function (array $rows, bool $no) { $o = '<table class="form" style="margin:0"><tr><th style="width:auto">物質名又は品名</th><th style="width:auto">量・濃度</th><th style="width:auto">CAS登録番号</th>' . ($no ? '<th style="width:auto">政令番号／管理番号</th>' : '') . '</tr>'; foreach ($rows ?: array(array('name' => '', 'amount' => '', 'cas' => '', 'no' => '')) as $r) $o .= '<tr><td>' . h($r['name']) . '&nbsp;</td><td>' . h($r['amount']) . '</td><td>' . h($r['cas']) . '</td>' . ($no ? '<td>' . h($r['no'] ?? '') . '</td>' : '') . '</tr>'; return $o . '</table>'; };
    kp_head('WDS ' . $w['name'] . '｜Kurage PRTR・WDS 台帳');
    echo '<div class="wrap" style="max-width:900px"><p class="noprint" style="margin:10px 0"><button class="btn" onclick="print()">印刷する</button> <a class="btn gray" href="' . h(kp_u('wds_view', array('id' => $id))) . '">戻る</a></p>';
    echo '<div class="card"><p style="text-align:right;margin:0">管理番号 ' . h($d['doc_no']) . '　版 ' . (int)$v['ver'] . '</p><h1 style="text-align:center;font-size:20px">廃棄物データシート（WDS）</h1><p class="mut" style="font-size:11px">※1 本データシートは廃棄物の成分等を明示するものであり、排出事業者の責任において作成して下さい。※3 一品目に対して、一枚作成ください。</p><table class="form">';
    $row = fn($n, $t, $body) => '<tr><th>' . $n . ' ' . h($t) . '</th><td>' . $body . '</td></tr>';
    echo $row('1', '作成年月日', h($d['date']) . '　記入者 ' . h($d['writer']));
    echo $row('2', '排出事業者の名称等', '名称 ' . h($d['em_name']) . '　所属 ' . h($d['em_dept']) . '<br>所在地 ' . h($d['em_addr']) . '<br>担当者 ' . h($d['em_person']) . '　TEL ' . h($d['em_tel']) . '　FAX ' . h($d['em_fax']));
    echo $row('3', '廃棄物の名称', '<b>' . h($d['waste_name']) . '</b>');
    echo $row('4', '廃棄物の発生工程', nl2br(h($d['process'])) . ($d['process_attach'] ? '<br>（工程図等添付）' : ''));
    echo $row('5', '廃棄物の種類', h(implode('・', $d['kinds'])) . ($d['kind_other'] ? '（' . h($d['kind_other']) . '）' : '') . ($d['special'] ? '<br>該当：' . h(implode('・', $d['special'])) : ''));
    echo $row('6', '特定有害廃棄物', '<span style="font-size:11px">' . h($mk($d['tokuyu'], kp_wds_tokuyu())) . '</span><br><span class="mut" style="font-size:10.5px">○：含有 ×：非含有 △：含有の可能性あり</span>');
    echo $row('7', '廃棄物の組成・成分情報', '<b>情報伝達が義務付けられている危険・有害物質</b>' . $comp($d['comp_req'], true) . '<b>その他主要成分</b>' . $comp($d['comp_other'], false));
    echo $row('8', 'その他含有物質', '<span style="font-size:11px">' . h($mk($d['other'], kp_wds_other())) . ($d['other_text'] ? '　その他（' . h($d['other_text']) . '）' : '') . '</span>');
    echo $row('9', '水道水源における消毒副生成物前駆物質', $yn($d['precursor']) . ($d['precursor_list'] ? '　' . h(implode('・', $d['precursor_list'])) : ''));
    echo $row('10', '有害特性', $yn($d['hazard']) . '　' . h(implode('・', $d['hazards'])) . ($d['flash_c'] !== '' ? '　引火性（' . h($d['flash_c']) . '℃）' : '') . ($d['ignite_c'] !== '' ? '　自然発火性（' . h($d['ignite_c']) . '℃）' : '') . ($d['hazard_other'] ? '　その他（' . h($d['hazard_other']) . '）' : ''));
    echo $row('11', '廃棄物の物理的・化学的性状', '形状 ' . h($d['shape']) . ($d['viscosity'] ? '　粘性 ' . h($d['viscosity']) : '') . '　臭気 ' . h($d['odor']) . ($d['odor_kind'] ? '（' . h($d['odor_kind']) . '）' : '') . '<br>色（' . h($d['color']) . '）比重（' . h($d['sg']) . '）pH（' . h($d['ph']) . '）沸点（' . h($d['bp']) . '）融点（' . h($d['mp']) . '）発熱量（' . h($d['heat']) . '）水分（' . h($d['water_pct']) . '％）');
    echo $row('12', '品質安定性', '経時変化' . $yn($d['stability']) . ' ' . h($d['stability_text']));
    echo $row('13', '荷姿', '容器（' . h($d['pack_container']) . '）車両（' . h($d['pack_vehicle']) . '）その他（' . h($d['pack_other']) . '）');
    echo $row('14', '排出頻度・数量', '頻度：' . h($d['freq']) . ' ' . h($d['freq_text']) . '　数量：' . h($d['qty']) . ' ' . h($d['qty_unit']) . '／' . h($d['qty_per']));
    echo $row('15', '特別注意事項', '保護具：' . h(implode('・', array_filter(array($d['gasmask'] ? 'ガスマスク着用（' . $d['gasmask_type'] . '・吸収缶 ' . $d['canister'] . '）' : '', $d['gloves'] ? '保護手袋' : '', $d['goggles'] ? '保護メガネ' : '', $d['ppe_other'])))) . '<br>応急処置：吸入時 ' . h($d['fa_inhale']) . '／皮膚付着時 ' . h($d['fa_skin']) . '／目に入った場合 ' . h($d['fa_eye']) . '／飲み込んだ場合 ' . h($d['fa_swallow'])
        . '<br>漏洩時措置：' . h($d['leak_remove']) . '／' . h($d['leak_note']) . '<br>火災時措置：水による消火 ' . h($d['fire_water']) . ' ' . h($d['fire_method']) . ($d['caution_other'] ? '<br>その他：' . nl2br(h($d['caution_other'])) : ''));
    echo $row('16', 'その他の情報', 'SDS' . $yn($d['info_sds']) . '　分析表' . $yn($d['info_analysis']) . '　サンプル' . $yn($d['info_sample']) . ($d['sample_kind'] ? h($d['sample_kind']) : '') . '　写真' . $yn($d['info_photo']) . '　その他' . $yn($d['info_other']) . ' ' . h($d['info_other_text']));
    echo '</table><h3>＜変更履歴／内容確認欄＞</h3><table class="form"><tr><th style="width:3em">No.</th><th style="width:auto">日付</th><th style="width:auto">区分</th><th style="width:auto">排出事業者担当者</th><th style="width:auto">処理業者担当者</th><th style="width:auto">変更内容／備考</th></tr>';
    foreach ($hist as $x) echo '<tr><td>' . (int)$x['ver'] . '</td><td>' . h(substr($x['created_at'], 0, 10)) . '</td><td>' . h($x['change_kind']) . '</td><td>' . h($x['author']) . '</td><td>' . h($x['confirmer']) . '</td><td>' . h($x['change_note']) . '</td></tr>';
    echo '</table><p class="mut" style="font-size:10.5px;margin-top:6px">様式：' . h(KP_WDS_SOURCE) . 'の項目に沿って作成。</p></div></div><script>document.title=' . json_encode('WDS_' . $w['name'] . '_版' . $v['ver'], JSON_UNESCAPED_UNICODE) . '</script></body></html>';
}

/* ----- 検索・一覧 ----- */
function kp_page_search(): void
{
    $q = trim((string)($_GET['q'] ?? '')); $hits = array(); $subs = array();
    if ($q !== '') {
        $nq = kp_norm($q); $cas = kp_cas($q); $no = '';
        $x = mb_convert_kana($q, 'as', 'UTF-8'); if (preg_match('/^([12])-(\d{1,3})$/', $x, $m)) $no = $m[1] . '-' . sprintf('%03d', (int)$m[2]);
        foreach (kp_substances() as $s) if ($s['no'] === $no || (ctype_digit($x) && (int)$x === $s['kanri']) || ($nq !== '' && (str_contains(kp_norm($s['name']), $nq) || str_contains(kp_norm($s['disp']), $nq) || ($s['alias'] !== '' && str_contains(kp_norm($s['alias']), $nq))))) $subs[$s['no']] = $s;
        if ($cas !== '') foreach (kp_all('SELECT subst_no FROM cas_map WHERE cas = ?', array($cas)) as $r) if ($s = kp_subst($r['subst_no'])) $subs[$s['no']] = $s;
        foreach (kp_all('SELECT c.*, p.name pname FROM components c JOIN products p ON p.id = c.product_id ORDER BY p.name') as $c) {
            $m = kp_match($c);
            if (($cas !== '' && kp_cas((string)$c['cas']) === $cas) || ($nq !== '' && str_contains(kp_norm($c['name']), $nq)) || ($m && isset($subs[$m['no']]))) $hits[] = $c + array('m' => $m);
        }
        $subs = array_slice($subs, 0, 100, true);
    }
    kp_head('検索｜Kurage PRTR・WDS 台帳'); kp_top('search');
    echo '<div class="card"><h1>物質名・CAS・政令番号で探す</h1><form method="get" class="fybar"><input type="hidden" name="p" value="search"><input type="search" name="q" value="' . h($q) . '" placeholder="例：トルエン／108-88-3／1-347／300（管理番号）" style="max-width:420px" autofocus><button class="btn sm">探す</button></form>';
    echo '<p class="mut" style="margin-top:6px">台帳の製品の成分と、化管法の指定化学物質の一覧（政令番号・管理番号・名称・別名）を横断して探します。CAS で一覧を探せるのは、CAS の対応表に入れた物質だけです。</p></div>';
    if ($q !== '') {
        echo '<div class="card"><h2>台帳の成分（' . count($hits) . '件）</h2>';
        if ($hits) { echo '<div class="scroll-x"><table><tr><th>製品</th><th>成分</th><th>CAS</th><th class="n">含有率</th><th>照合</th></tr>'; foreach ($hits as $c) { $s = $c['m'] ? kp_subst($c['m']['no']) : null; echo '<tr><td><a href="' . h(kp_u('product', array('id' => $c['product_id']))) . '">' . h($c['pname']) . '</a></td><td>' . h($c['name']) . '</td><td>' . h($c['cas']) . '</td><td class="n">' . h($c['pct'] !== null ? kp_q($c['pct'], 4) . '%' : $c['pct_text']) . '</td><td>' . ($s ? kp_kind_tag($s) . ' ' . h($s['disp'] . '（' . $s['no'] . '）') : '<span class="mut">一覧に当たらない</span>') . '</td></tr>'; } echo '</table></div>'; }
        else echo '<p class="mut">ありません。</p>';
        echo '</div><div class="card"><h2>指定化学物質の一覧（' . count($subs) . '件）</h2>' . kp_subst_table($subs) . '</div>';
    }
    kp_foot();
}
function kp_subst_table(array $subs): string
{
    if (!$subs) return '<p class="mut">ありません。</p>';
    $o = '<div class="scroll-x"><table><tr><th>政令番号</th><th class="n">管理番号</th><th>名称</th><th>区分</th><th>元素等への換算</th></tr>';
    foreach ($subs as $s) $o .= '<tr><td>' . h($s['no']) . '</td><td class="n">' . (int)$s['kanri'] . '</td><td><b>' . h($s['disp']) . '</b>' . ($s['alias'] !== '' ? '<br><span class="mut">別名 ' . h($s['alias']) . '</span>' : '') . ($s['disp'] !== $s['name'] ? '<br><span class="mut">政令の名称：' . h($s['name']) . '</span>' : '') . '</td><td>' . kp_kind_tag($s) . '</td><td>' . h($s['conv']) . '</td></tr>';
    return $o . '</table></div>';
}
function kp_page_subst(): void
{
    $k = (string)($_GET['k'] ?? ''); $q = trim((string)($_GET['q'] ?? ''));
    $subs = array_filter(kp_substances(), fn($s) => ($k === '' || ($k === 't' ? $s['tokutei'] : (string)$s['kind'] === $k)) && ($q === '' || str_contains(kp_norm($s['disp'] . $s['name'] . $s['alias']), kp_norm($q))));
    kp_head('指定化学物質の一覧｜Kurage PRTR・WDS 台帳'); kp_top('subst');
    $n1 = count(array_filter(kp_substances(), fn($s) => $s['kind'] === 1)); $nt = count(array_filter(kp_substances(), fn($s) => $s['tokutei'])); $n2 = count(kp_substances()) - $n1;
    echo '<div class="card"><h1>化管法の指定化学物質の一覧</h1><p>第一種指定化学物質 ' . $n1 . '（うち特定第一種 ' . $nt . '）・第二種指定化学物質 ' . $n2 . '。2021年改正・2023年4月1日施行の政令による。</p>'
       . '<p class="mut">出どころ：<a href="' . h(KP_LAW_URL) . '" target="_blank" rel="noopener">' . h(KP_LAW_SOURCE) . '</a>（e-Gov 法令検索・版 ' . h(KP_SUBST_VERSION) . '）。管理番号・表記・別名は<a href="' . h(KP_LIST_URL) . '" target="_blank" rel="noopener">環境省「第一種／第二種指定化学物質リスト」</a>を加工して作成（経済産業省の化管法管理番号リストと突き合わせ済み）。CAS 登録番号は含めていません（再配布に CAS の許可が要るため。<a href="' . h(kp_u('cas')) . '">CAS の対応表</a>は台帳の中で持ちます）。物質の性質・有害性の説明はしません。</p>';
    echo '<form method="get" class="fybar"><input type="hidden" name="p" value="subst"><select name="k"><option value="">すべて</option><option value="1"' . ($k === '1' ? ' selected' : '') . '>第一種</option><option value="t"' . ($k === 't' ? ' selected' : '') . '>特定第一種</option><option value="2"' . ($k === '2' ? ' selected' : '') . '>第二種</option></select><input type="search" name="q" value="' . h($q) . '" placeholder="名称・別名" style="max-width:260px"><button class="btn gray sm">絞る</button></form></div>';
    echo '<div class="card"><h2>' . count($subs) . '物質</h2>' . kp_subst_table($subs) . '</div>';
    kp_foot();
}
function kp_page_cas(): void
{
    $err = ''; $msg = '';
    if (kp_post()) {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif (!empty($_POST['del'])) { kp_db()->prepare('DELETE FROM cas_map WHERE cas = ?')->execute(array((string)$_POST['del'])); unset($GLOBALS['kp_cas_cache']); $msg = '消しました。'; }
        else {
            $lines = preg_split('/\R/u', trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)($_POST['csv'] ?? '')))); $ok = 0; $bad = array();
            $ins = kp_db()->prepare('INSERT INTO cas_map (cas, subst_no, note, created_at) VALUES (?,?,?,?) ON CONFLICT(cas) DO UPDATE SET subst_no = excluded.subst_no, note = excluded.note');
            foreach ($lines as $i => $line) {
                if (trim($line) === '') continue; $c = array_map('trim', str_getcsv($line) + array('', '', ''));
                $cas = kp_cas($c[0]); $x = mb_convert_kana($c[1], 'as', 'UTF-8'); $no = '';
                if (preg_match('/^([12])-(\d{1,3})$/', $x, $m)) $no = $m[1] . '-' . sprintf('%03d', (int)$m[2]); elseif (ctype_digit($x)) $no = (string)kp_by_kanri((int)$x);
                if ($cas === '' || !kp_subst($no)) { if ($i > 0 || kp_cas($c[0]) !== '') $bad[] = ($i + 1) . '行目'; continue; }
                $ins->execute(array($cas, $no, mb_substr($c[2], 0, 200), kp_now())); $ok++;
            }
            unset($GLOBALS['kp_cas_cache']);
            $msg = $ok . '件を入れました。' . ($bad ? '読めなかった行：' . implode('、', array_slice($bad, 0, 20)) . (count($bad) > 20 ? ' ほか' : '') : '');
        }
    }
    $rows = kp_all('SELECT * FROM cas_map ORDER BY subst_no, cas');
    kp_head('CAS の対応表｜Kurage PRTR・WDS 台帳'); kp_top('');
    echo '<div class="card"><h1>CAS の対応表（台帳の中の表）</h1>' . ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo '<p>成分の CAS 番号から、化管法の政令番号を引くための表です。<b>CAS 登録番号の一覧は同梱していません</b>（環境省・経済産業省の一覧に、CAS の事前許可なく CAS 登録番号を再配布することは禁じられている旨の記載があるため）。自社で使う SDS に書かれた CAS と政令番号を、ここに足していきます。環境省の一覧から自社用に取り込む方法は docs/03_seido.md にあります。</p>';
    echo '<form method="post">' . kp_csrf() . '<label class="f">CSV で足す（1行に1件：CAS, 政令番号か管理番号, メモ）</label><textarea name="csv" placeholder="108-88-3,1-347,トルエンの SDS から&#10;1330-20-7,80"></textarea><p style="margin-top:8px"><button class="btn sm">足す</button></p></form></div>';
    echo '<div class="card"><h2>' . count($rows) . '件</h2><div class="scroll-x"><table><tr><th>CAS</th><th>物質</th><th>メモ</th><th></th></tr>';
    foreach ($rows as $r) { $s = kp_subst($r['subst_no']); echo '<tr><td>' . h($r['cas']) . '</td><td>' . ($s ? kp_kind_tag($s) . ' ' . h($s['disp'] . '（' . $s['no'] . '・管理番号 ' . $s['kanri'] . '）') : h($r['subst_no'])) . '</td><td>' . h($r['note']) . '</td><td><form method="post">' . kp_csrf() . '<button class="btn gray sm" name="del" value="' . h($r['cas']) . '">消す</button></form></td></tr>'; }
    echo '</table></div></div>';
    kp_foot();
}

/* ----- CSV ----- */
function kp_page_csv(): void
{
    $t = (string)($_GET['t'] ?? ''); [$fy, $sid, , $site] = kp_ctx();
    $name = array('components' => '製品と成分', 'totals' => '年間取扱量_' . $fy . '_' . ($site['name'] ?? ''), 'form' => '排出量移動量_' . $fy . '_' . ($site['name'] ?? ''))[$t] ?? '';
    if ($name === '' || ($t !== 'components' && !$site)) { kp_404(); return; }
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '_' . date('Ymd') . '.csv'));
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    if ($t === 'components') {
        fputcsv($o, array('製品名', 'メーカー', '成分', 'CAS', '含有率（%）', 'SDS の書き方', '政令番号', '管理番号', '区分', '照合の方法'));
        foreach (kp_all('SELECT c.*, p.name pname, p.maker FROM components c JOIN products p ON p.id = c.product_id ORDER BY p.name, c.sort') as $c) { $m = kp_match($c); $s = $m ? kp_subst($m['no']) : null;
            fputcsv($o, array($c['pname'], $c['maker'], $c['name'], $c['cas'], $c['pct'], $c['pct_text'], $s['no'] ?? '', $s['kanri'] ?? '', $s ? ($s['kind'] === 1 ? ($s['tokutei'] ? '特定第一種' : '第一種') : '第二種') : '', $m ? kp_how_name($m['how']) : '照合できない')); }
    } elseif ($t === 'totals') {
        $tot = kp_totals($fy, $sid);
        fputcsv($o, array('年度', '事業所', '政令番号', '管理番号', '物質名', '区分', '年間取扱量（kg）', 'うち製造（kg）', 'うち使用（kg）', '目安（kg）', '判定（目安）'));
        foreach ($tot['subst'] as $no => $x) fputcsv($o, array($fy, $site['name'], $no, $x['s']['kanri'], $x['s']['disp'], $x['s']['tokutei'] ? '特定第一種' : '第一種', round($x['kg'], 3), round($x['make'], 3), round($x['use'], 3), $x['limit'], array('over' => '目安以上', 'near' => '目安に近い', 'ok' => '目安未満', 'dxn' => '施設で判定')[$x['level']]));
    } else {
        fputcsv($o, array('年度', '事業所', '別紙番号', '管理番号', '政令番号', '第一種指定化学物質の名称', '大気', '公共用水域', '排出先の名称', '土壌', '埋立処分', '埋立処分を行う場所', '下水道', '下水道終末処理施設の名称', '事業所の外', '廃棄物の処理方法', '廃棄物の種類', '単位', '算出の方法', '根拠'));
        foreach (kp_form_substs($fy, $sid) as $i => $x) { $r = $x['r'] ?: array(); $dx = $x['s']['no'] === KP_DIOXIN; $v = fn($k) => isset($r[$k]) && $r[$k] !== null ? kp_sig2((float)$r[$k], $dx) : '';
            fputcsv($o, array($fy, $site['name'], $i + 1, $x['s']['kanri'], $x['s']['no'], $x['s']['name'], $v('air'), $v('water'), $r['water_name'] ?? '', $v('soil'), $v('landfill'), isset($r['landfill_type']) && $r['landfill_type'] !== '' && $r['landfill_type'] !== null ? kp_landfill_types()[$r['landfill_type']] : '', $v('sewer'), $r['sewer_name'] ?? '', $v('offsite'),
                str_replace(',', ' ', (string)($r['waste_methods'] ?? '')), str_replace(',', ' ', (string)($r['waste_kinds'] ?? '')), $dx ? 'mg-TEQ' : 'kg', implode(' ', array_map(fn($k) => kp_calc_methods()[$k], array_filter(explode(',', (string)($r['method'] ?? ''))))), $r['basis'] ?? '')); }
    }
    fclose($o);
}

/* ================= AI（MCP）の窓口：読むだけ ================= */
function kp_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    $tok = (string)KP_API_TOKEN;
    if ($tok === '' || KP_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（KP_API_TOKEN が空）')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    $ff = kp_dir() . '/mcp_fail.json'; $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fails = is_file($ff) ? (json_decode((string)file_get_contents($ff), true) ?: array()) : array();
    $mine = array_values(array_filter($fails[$ip] ?? array(), fn($t) => $t > $now - 600));
    if (count($mine) >= 10) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    $sent = (string)($_SERVER['HTTP_X_KPRTR_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals($tok, $sent)) { $mine[] = $now; $fails[$ip] = $mine; @file_put_contents($ff, json_encode($fails), LOCK_EX); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $cmd = (string)($in['cmd'] ?? ''); $a = is_array($in['args'] ?? null) ? $in['args'] : array();
    $note = '届出の判定は記録から出した目安。届出の要否・対象物質・排出量の算出は、PRTR届出の手引き・算出マニュアルと届出先の都道府県等で確認する。';
    $sd = fn(array $s) => array('cabinet_order_no' => $s['no'], 'kanri_no' => $s['kanri'], 'name' => $s['disp'], 'alias' => $s['alias'] ?: null, 'class' => $s['kind'] === 1 ? ($s['tokutei'] ? '特定第一種' : '第一種') : '第二種', 'converted_to' => $s['conv'] ?: null);
    $fy = (int)($a['fy'] ?? 0) ?: ((int)(kp_one('SELECT MAX(fy) m FROM usages')['m'] ?? 0) ?: kp_fy_now() - 1);
    if ($cmd === 'sites') {
        $res = array_map(fn($s) => array('id' => (int)$s['id'], 'name' => $s['name'], 'industry' => $s['industry'], 'employees' => $s['employees'] !== null ? (int)$s['employees'] : null), kp_all('SELECT * FROM sites ORDER BY id'));
        $res = array('sites' => $res, 'company_employees' => kp_set('employees') !== '' ? (int)kp_set('employees') : null, 'fiscal_years' => array_map('intval', array_column(kp_all('SELECT DISTINCT fy FROM usages ORDER BY fy DESC'), 'fy')));
    } elseif ($cmd === 'products') {
        $q = '%' . trim((string)($a['q'] ?? '')) . '%'; $res = array();
        foreach (kp_all('SELECT * FROM products WHERE name LIKE ? OR maker LIKE ? ORDER BY name LIMIT 200', array($q, $q)) as $p) {
            $cs = array(); foreach (kp_comps((int)$p['id']) as $c) { $m = kp_match($c); $cs[] = array_filter(array('name' => $c['name'], 'cas' => $c['cas'] ?: null, 'pct' => $c['pct'] !== null ? (float)$c['pct'] : null, 'pct_text' => $c['pct_text'] ?: null, 'substance' => $m ? $sd(kp_subst($m['no'])) : null, 'matched_by' => $m ? $m['how'] : 'unmatched'), fn($v) => $v !== null); }
            $res[] = array('id' => (int)$p['id'], 'name' => $p['name'], 'maker' => $p['maker'], 'sds' => (bool)$p['sds_name'], 'sds_date' => $p['sds_date'], 'components' => $cs);
        }
    } elseif ($cmd === 'totals') {
        $site = kp_site((int)($a['site_id'] ?? 0)) ?: (kp_all('SELECT * FROM sites ORDER BY id LIMIT 1')[0] ?? null);
        if (!$site) { $out(404, array('ok' => false, 'error' => '事業所がありません')); return; }
        $tot = kp_totals($fy, (int)$site['id']); $j = kp_judge($site, $tot);
        $res = array('fiscal_year' => $fy, 'site' => $site['name'], 'site_id' => (int)$site['id'], 'judgement_guide' => array('level' => $j['level'], 'message' => $j['msg'], 'checks' => array_values(array_map(fn($c) => array('requirement' => $c['t'], 'record' => $c['v'], 'meets' => $c['ok']), $j['checks']))),
            'substances' => array_values(array_map(fn($no, $t) => $sd($t['s']) + array('annual_handling_kg' => round($t['kg'], 3), 'threshold_kg' => $t['limit'], 'level' => $t['level']), array_keys($tot['subst']), $tot['subst'])),
            'unmatched_components' => count($tot['unmatched']), 'components_without_pct' => count($tot['nopct']), 'note' => $note);
    } elseif ($cmd === 'releases') {
        $site = kp_site((int)($a['site_id'] ?? 0)) ?: (kp_all('SELECT * FROM sites ORDER BY id LIMIT 1')[0] ?? null);
        if (!$site) { $out(404, array('ok' => false, 'error' => '事業所がありません')); return; }
        $res = array('fiscal_year' => $fy, 'site' => $site['name'], 'sheets' => array_map(function ($x) use ($sd) { $r = $x['r'] ?: array(); $o = $sd($x['s']); foreach (kp_release_cols() as $k => $t) $o[$k . '_kg'] = isset($r[$k]) && $r[$k] !== null ? (float)$r[$k] : null; $o['water_name'] = $r['water_name'] ?? null; $o['sewer_name'] = $r['sewer_name'] ?? null; $o['basis'] = $r['basis'] ?? null; return $o; }, kp_form_substs($fy, (int)$site['id'])), 'note' => $note . ' 排出量・移動量は人が入れた値（自動推計ではない）。');
    } elseif ($cmd === 'wds_list') {
        $res = array_map(fn($w) => array('id' => (int)$w['id'], 'name' => $w['name'], 'site' => $w['sname'], 'version' => (int)$w['ver'], 'updated_at' => $w['updated_at']), kp_all('SELECT w.*, s.name sname, (SELECT MAX(ver) FROM wds_versions v WHERE v.wds_id = w.id) ver FROM wds w LEFT JOIN sites s ON s.id = w.site_id ORDER BY w.updated_at DESC'));
    } elseif ($cmd === 'wds') {
        $v = !empty($a['version']) ? kp_one('SELECT * FROM wds_versions WHERE wds_id = ? AND ver = ?', array((int)($a['id'] ?? 0), (int)$a['version'])) : kp_wds_latest((int)($a['id'] ?? 0));
        if (!$v) { $out(404, array('ok' => false, 'error' => 'WDS が見つかりません')); return; }
        $res = array('id' => (int)$v['wds_id'], 'version' => (int)$v['ver'], 'data' => json_decode($v['data'], true), 'history' => array_map(fn($x) => array('version' => (int)$x['ver'], 'date' => $x['created_at'], 'kind' => $x['change_kind'], 'note' => $x['change_note']), kp_all('SELECT * FROM wds_versions WHERE wds_id = ? ORDER BY ver', array((int)$v['wds_id']))));
    } elseif ($cmd === 'substance') {
        $q = kp_norm((string)($a['q'] ?? '')); $x = mb_convert_kana((string)($a['q'] ?? ''), 'as', 'UTF-8');
        if (preg_match('/^([12])-(\d{1,3})$/', $x, $m)) $x = $m[1] . '-' . sprintf('%03d', (int)$m[2]);   // 「1-80」も「1-080」と同じに
        $res = array_values(array_map($sd, array_slice(array_filter(kp_substances(), fn($s) => $s['no'] === $x || (ctype_digit($x) && (int)$x === $s['kanri']) || ($q !== '' && str_contains(kp_norm($s['disp'] . '|' . $s['name'] . '|' . $s['alias']), $q))), 0, 50)));
        $res = array('substances' => $res, 'source' => KP_LAW_SOURCE . '（' . KP_SUBST_VERSION . '）', 'note' => 'CAS 登録番号は同梱していない。');
    } else { $out(400, array('ok' => false, 'error' => '知らない cmd です: ' . $cmd)); return; }
    $out(200, array('ok' => true, 'result' => $res));
}

/* ================= デモの見本 ================= */
function kp_demo_seed(PDO $db): void
{
    $f = KP_HOME . '/demo_seed/seed.php';
    if (is_file($f)) { require $f; kp_demo_seed_run($db); }
}

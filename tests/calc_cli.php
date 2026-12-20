<?php
/**
 * 計算の試験（手計算と突き合わせる）。  php tests/calc_cli.php
 * 1. PRTR排出量等算出マニュアル 第5.3版 第Ⅰ部 2-1 の例（あいうえ工業 ロ事業所）の数値をそのまま入れて、
 *    マニュアルの答え（トルエン 3.14t・キシレン 8.14t・六価クロム化合物 0.663t・鉛及びその化合物 0.442t）と一致するか。
 * 2. 含有率の下限（1%・特定第一種 0.1%）、届出書の数値の書き方（有効数字2桁・1kg 未満は小数1桁）、CAS のチェックディジット、照合、SDS の読み取り。
 */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/kprtr_calc_' . getmypid();
define('KP_DATA_DIR', $tmp);
require __DIR__ . '/../public/kprtr.php';
$n = 0; $bad = array();
function ck(string $what, $got, $want): void { global $n, $bad; $n++; $ok = is_float($want) ? abs((float)$got - $want) < 1e-6 : $got === $want; echo ($ok ? '  OK  ' : '  NG  ') . $what . ': ' . var_export($got, true) . ($ok ? '' : '（答え ' . var_export($want, true) . '）') . "\n"; if (!$ok) $bad[] = $what; }

// 物質の一覧
$S = kp_substances();
ck('第一種の数', count(array_filter($S, fn($s) => $s['kind'] === 1)), 515);
ck('特定第一種の数', count(array_filter($S, fn($s) => $s['tokutei'])), 23);
ck('第二種の数', count(array_filter($S, fn($s) => $s['kind'] === 2)), 134);
ck('トルエンの政令番号・管理番号', array($S['1-347']['disp'], $S['1-347']['kanri']), array('トルエン', 300));
ck('管理番号 80 → キシレン', kp_by_kanri(80), '1-103');
ck('管理番号 88 → 六価クロム化合物（特定）', array(kp_by_kanri(88), $S['1-112']['tokutei']), array('1-112', true));
ck('管理番号 697 → 鉛及びその化合物（特定・鉛換算）', array(kp_by_kanri(697), $S['1-353']['tokutei'], $S['1-353']['conv']), array('1-353', true, '鉛'));

// 書き方
foreach (array(array(1234.0, '1200'), array(56.78, '57'), array(3.14, '3.1'), array(0.46, '0.5'), array(0.04, '0.0'), array(99.6, '100'), array(0.0, '0.0'), array(12.5, '13'), array(9.96, '10'), array(3140.0, '3100'), array(663.0, '660')) as $c) ck('有効数字2桁 ' . $c[0], kp_sig2($c[0]), $c[1]);
ck('ダイオキシン類は 1 未満でも有効数字2桁', kp_sig2(0.0346, true), '0.035');
ck('CAS 108-88-3 は正しい', kp_cas('108-88-3'), '108-88-3');
ck('CAS 108-88-4 はチェックディジットが違う', kp_cas('108-88-4'), '');
ck('CAS 全角でも読む', kp_cas('１３３０－２０－７'), '1330-20-7');

// マニュアルの例
kp_db()->exec("INSERT INTO sites (name, address, employees, industry, created_at) VALUES ('ロ事業所', '', 30, '製造業', '2026-01-01')");
kp_set('employees', '55');
$add = function (string $name, array $comps) { kp_db()->prepare('INSERT INTO products (name, created_at, updated_at) VALUES (?,?,?)')->execute(array($name, kp_now(), kp_now())); $id = (int)kp_db()->lastInsertId();
    foreach ($comps as $i => $c) kp_db()->prepare('INSERT INTO components (product_id, name, cas, subst_no, pct, pct_text, sort) VALUES (?,?,?,?,?,?,?)')->execute(array($id, $c[0], $c[1] ?? '', $c[2] ?? '', $c[3], '', $i)); return $id; };
$A = $add('塗料A', array(array('キシレン', '', '', 20.0), array('六価クロム化合物', '', '1-112', 3.0), array('トルエン', '', '', 10.0), array('鉛及びその化合物', '', '', 2.0)));
$B = $add('シンナーB', array(array('キシレン', '', '', 40.0), array('トルエン', '', '', 10.0)));
kp_db()->prepare('INSERT INTO usages (fy, site_id, product_id, kind, purchase, stock_begin, stock_end, created_at) VALUES (2025,1,?,?,?,?,?,?)')->execute(array($A, 'use', 20000, 4500, 2400, kp_now()));
kp_db()->prepare('INSERT INTO usages (fy, site_id, product_id, kind, purchase, stock_begin, stock_end, created_at) VALUES (2025,1,?,?,?,?,?,?)')->execute(array($B, 'use', 10000, 1100, 1800, kp_now()));
ck('塗料A の年間使用量 20t − 2.4t ＋ 4.5t ＝ 22.1t', kp_usage_qty(kp_one('SELECT * FROM usages WHERE product_id = ?', array($A))), 22100.0);
ck('シンナーB の年間使用量 10t − 1.8t ＋ 1.1t ＝ 9.3t', kp_usage_qty(kp_one('SELECT * FROM usages WHERE product_id = ?', array($B))), 9300.0);
$t = kp_totals(2025, 1);
ck('トルエン 22.1t×10% ＋ 9.3t×10% ＝ 3.14t', $t['subst']['1-347']['kg'], 3140.0);
ck('キシレン 22.1t×20% ＋ 9.3t×40% ＝ 8.14t', $t['subst']['1-103']['kg'], 8140.0);
ck('六価クロム化合物 22.1t×3.0% ＝ 0.663t', $t['subst']['1-112']['kg'], 663.0);
ck('鉛及びその化合物 22.1t×2.0% ＝ 0.442t', $t['subst']['1-353']['kg'], 442.0);
ck('判定 トルエン（1t 以上）', $t['subst']['1-347']['level'], 'over');
ck('判定 六価クロム（特定 0.5t 以上）', $t['subst']['1-112']['level'], 'over');
ck('判定 鉛（特定 0.442t は 0.5t 未満・8割以上）', $t['subst']['1-353']['level'], 'near');
ck('照合の方法（名前・政令番号）', array(kp_match(array('name' => 'トルエン', 'cas' => '', 'subst_no' => ''))['how'], kp_match(array('name' => 'x', 'cas' => '', 'subst_no' => '1-112'))['how']), array('name', 'no'));
$j = kp_judge(kp_site(1), $t);
ck('届出の目安（製造業・55人・目安以上あり）', $j['level'], 'yes');

// 含有率の下限
$C = $add('洗浄剤C', array(array('トルエン', '', '', 0.9), array('ベンゼン', '', '', 0.1), array('ホルムアルデヒド', '', '', 0.09), array('水', '7732-18-5', '', 98.91)));
kp_db()->prepare('INSERT INTO usages (fy, site_id, product_id, kind, qty, created_at) VALUES (2025,1,?,?,?,?)')->execute(array($C, 'use', 10000, kp_now()));
$t = kp_totals(2025, 1);
ck('0.9% のトルエンは入れない（3.14t のまま）', $t['subst']['1-347']['kg'], 3140.0);
ck('特定第一種のベンゼン 0.1% は入れる 10t×0.1% ＝ 10kg', $t['subst']['1-452']['kg'] ?? null, 10.0);
ck('特定第一種のホルムアルデヒド 0.09% は入れない', isset($t['subst']['1-464']), false);
ck('含有率が少ない成分 2件', count($t['below']), 2);
ck('照合できない成分（水）1件', count($t['unmatched']), 1);
// CAS の対応表
kp_db()->exec("INSERT INTO cas_map (cas, subst_no, note, created_at) VALUES ('108-88-3', '1-347', '', '2026-01-01')");
unset($GLOBALS['kp_cas_cache']);
ck('CAS の対応表で照合', kp_match(array('name' => 'メチルベンゼン', 'cas' => '108-88-3', 'subst_no' => ''))['no'] ?? null, '1-347');

// SDS の読み取り
$sds = "安全データシート\n製品名：見本シンナー\n会社名：見本化学株式会社\n3. 組成及び成分情報\nトルエン　108-88-3　30%　化管法 第1種 政令番号 1-347\nキシレン　1330-20-7　10～20%　管理番号 80\n酢酸エチル　141-78-6　50%\n誤り　108-88-4　5%";
$r = kp_sds_rules($sds);
ck('SDS：製品名', $r['name'], '見本シンナー');
ck('SDS：成分の数（チェックディジットが違う行は捨てる）', count($r['comps']), 3);
ck('SDS：トルエン 30%・政令番号', array($r['comps'][0]['name'], $r['comps'][0]['pct'], $r['comps'][0]['subst_no']), array('トルエン', 30.0, '1-347'));
ck('SDS：範囲の含有率は数にしない・管理番号から政令番号', array($r['comps'][1]['pct'], $r['comps'][1]['pct_text'], $r['comps'][1]['subst_no']), array(null, '10〜20%', '1-103'));
$r = kp_sds_rules("3. 組成\nトルエン　108-88-3　30%　政令番号 1-300\nキシレン　1330-20-7　20%　政令番号 1-300");
ck('旧い政令番号 1-300（トルエン）は今の 1-347 に直す', $r['comps'][0]['subst_no'], '1-347');
ck('名前と番号が食い違うときは番号を空に', $r['comps'][1]['subst_no'], '');
ck('　どちらも注に出す', count($r['notes']), 2);
$csv = kp_comp_csv("物質名,CAS,含有率,番号\nトルエン,108-88-3,30,300\nキシレン,1330-20-7,10%,1-103");
ck('CSV：管理番号 300 → 1-347', array(count($csv), $csv[0]['subst_no'], $csv[1]['pct']), array(2, '1-347', 10.0));

kp_rmtree($tmp);
echo "\n確かめた数: $n  エラー: " . ($bad ? implode('、', $bad) : 'なし') . "\n";
exit($bad ? 1 : 0);

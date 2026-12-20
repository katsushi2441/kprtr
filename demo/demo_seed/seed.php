<?php
/**
 * デモの見本（訪問者ごとの置き場を作るときに1回だけ入れる）。
 * 架空の会社「くらげ精密塗装（架空）」。製品名は一般名と「見本」で、実在の会社・商品のデータではない。含有率・使用量・排出量も見本の値。
 * CAS の対応表には、見本の製品に出てくる物質の分だけを入れてある（CAS 登録番号の一覧は同梱しない）。
 */
function kp_demo_seed_run(PDO $db): void
{
    $now = kp_now(); $fy = kp_fy_now() - 1;
    foreach (array('employees' => '60', 'applicant_addr' => '○○県○○市くらげ町1-2-3（見本）', 'applicant_name' => 'くらげ精密塗装株式会社（架空） 代表取締役 見本 太郎', 'contact_dept' => '総務部 環境課（見本）', 'contact_name' => '見本 花子', 'contact_tel' => '000-0000-0000') as $k => $v) kp_set($k, $v);
    $site = function (string $name, int $emp, string $note) use ($db, $now): int { $db->prepare('INSERT INTO sites (name, address, employees, industry, industry_code, facilities, note, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute(array($name, '○○県○○市くらげ町（見本）', $emp, '製造業', '2800', '', $note, $now)); return (int)$db->lastInsertId(); };
    $s1 = $site('本社工場（架空）', 48, '届出先：○○県 環境保全課（見本）');
    $s2 = $site('第二工場（架空）', 12, '');
    $prod = function (string $name, array $comps, string $date) use ($db, $now): int {
        $db->prepare('INSERT INTO products (name, maker, sds_date, note, created_at, updated_at) VALUES (?,?,?,?,?,?)')->execute(array($name, '見本化学（架空）', $date, '見本の製品。含有率は見本の値', $now, $now));
        $id = (int)$db->lastInsertId();
        foreach ($comps as $i => $c) $db->prepare('INSERT INTO components (product_id, name, cas, subst_no, pct, pct_text, sort) VALUES (?,?,?,?,?,?,?)')->execute(array($id, $c[0], $c[1], $c[2], $c[3], $c[4] ?? ($c[3] !== null ? $c[3] . '%' : ''), $i));
        return $id;
    };
    $p1 = $prod('ウレタン塗料（見本）', array(array('キシレン', '1330-20-7', '', 25.0), array('エチルベンゼン', '100-41-4', '', 8.0), array('トルエン', '108-88-3', '', 5.0), array('酢酸ブチル', '123-86-4', '', 20.0), array('鉛化合物（鉛として）', '', '1-353', 0.08)), '2025-04-01');
    $p2 = $prod('ラッカーシンナー（見本）', array(array('メチルベンゼン', '108-88-3', '', 40.0), array('キシレン', '1330-20-7', '', 20.0), array('メタノール', '67-56-1', '', 15.0), array('酢酸エチル', '141-78-6', '', 25.0)), '2024-10-01');
    $p3 = $prod('金属洗浄剤（見本）', array(array('ジクロロメタン', '75-09-2', '', 60.0), array('安定剤', '', '', null, '1%未満')), '2025-01-15');
    $p4 = $prod('ニッケルめっき液（見本）', array(array('硫酸ニッケル（ニッケルとして）', '7786-81-4', '1-355', 6.0), array('ほう酸', '', '', null, '3〜5%')), '2025-06-01');
    $p5 = $prod('防錆油（見本）', array(array('トリメチルベンゼン', '25551-13-7', '', 3.0), array('鉱油', '64742-88-7', '', 90.0)), '2023-11-01');
    $p6 = $prod('接着剤（見本）', array(array('ヘキサン', '110-54-3', '', 30.0)), '2025-02-01');
    foreach (array(array('108-88-3', '1-347'), array('1330-20-7', '1-103'), array('100-41-4', '1-073'), array('75-09-2', '1-213'), array('110-54-3', '1-436'), array('25551-13-7', '1-342')) as $c)
        $db->prepare('INSERT INTO cas_map (cas, subst_no, note, created_at) VALUES (?,?,?,?)')->execute(array($c[0], $c[1], '見本の SDS から', $now));
    $use = function (int $site, int $pid, ?float $pur, ?float $b, ?float $e, ?float $qty, string $note) use ($db, $now, $fy): void {
        $db->prepare('INSERT INTO usages (fy, site_id, product_id, kind, purchase, stock_begin, stock_end, qty, note, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute(array($fy, $site, $pid, 'use', $pur, $b, $e, $qty, $note, $now));
    };
    $use($s1, $p1, 8000, 600, 900, null, '購入の記録と棚卸し（見本）');
    $use($s1, $p2, 3600, 300, 200, null, '購入の記録と棚卸し（見本）');
    $use($s1, $p3, null, null, null, 1500, '使用の記録（見本）');
    $use($s1, $p4, null, null, null, 9000, '建浴・補給の記録（見本）');
    $use($s1, $p6, null, null, null, 400, '');
    $use($s2, $p2, null, null, null, 900, '');
    $use($s2, $p5, null, null, null, 2000, '');
    $rel = function (string $no, array $v) use ($db, $now, $fy, $s1): void {
        $db->prepare('INSERT INTO releases (fy, site_id, subst_no, air, water, water_name, soil, landfill, landfill_type, sewer, sewer_name, offsite, waste_methods, waste_kinds, method, basis, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute(array($fy, $s1, $no, $v[0], 0, '', 0, 0, '', 0, '', $v[1], '02', '03', '1', $v[2], $now));
    };
    $rel('1-347', array(1574, 291, '物質収支：取扱量 1,865kg − 廃塗料・廃シンナーで外へ出した量 291kg（処理業者の受入記録）＝大気 1,574kg（見本）'));
    $rel('1-103', array(2248, 417, '物質収支：取扱量 2,665kg − 廃塗料・廃シンナー 417kg ＝大気 2,248kg（見本）'));
    // WDS（2版）
    $db->prepare('INSERT INTO wds (site_id, name, created_at, updated_at) VALUES (?,?,?,?)')->execute(array($s1, '塗装ブースの廃塗料・廃シンナー', $now, $now));
    $w = (int)$db->lastInsertId();
    $d = kp_wds_blank(kp_site($s1));
    $d = array_merge($d, array('doc_no' => 'WDS-001', 'date' => ($fy + 1) . '-04-10', 'writer' => '見本 花子', 'em_dept' => '製造部 塗装課', 'em_person' => '見本 次郎', 'em_tel' => '000-0000-0000',
        'waste_name' => '塗装ブースの廃塗料・廃シンナー', 'process' => '吹付け塗装の色替え時の洗浄で出る廃シンナーと、使い残しの塗料（ウレタン塗料・ラッカーシンナー）。ドラム缶に集めて保管。', 'kinds' => array('廃油'), 'special' => array('引火性廃油'),
        'tokuyu' => array('鉛又はその化合物' => '△', 'ベンゼン' => '×', 'ジクロロメタン' => '×'), 'comp_req' => array(array('name' => 'キシレン', 'amount' => '28%（平均値）《20〜35%》', 'cas' => '1330-20-7', 'no' => '1-103／80'), array('name' => 'トルエン', 'amount' => '22%（平均値）《15〜30%》', 'cas' => '108-88-3', 'no' => '1-347／300'), array('name' => 'エチルベンゼン', 'amount' => '4%（原材料の含有率から）', 'cas' => '100-41-4', 'no' => '1-073／53')),
        'comp_other' => array(array('name' => '酢酸エチル', 'amount' => '約15%', 'cas' => '141-78-6', 'no' => ''), array('name' => '塗料固形分（樹脂・顔料）', 'amount' => '約20%', 'cas' => '', 'no' => '')),
        'hazard' => '有', 'hazards' => array('引火性', '急性毒性'), 'flash_c' => '4', 'shape' => '液状', 'viscosity' => '弱', 'odor' => '強', 'odor_kind' => '溶剤臭', 'color' => '灰色〜黒', 'sg' => '0.9', 'precursor' => '無',
        'stability' => '無', 'pack_container' => '200L ドラム缶', 'freq' => '継続予定', 'freq_text' => '月1回', 'qty' => '400', 'qty_unit' => 'kg', 'qty_per' => '月', 'gloves' => '1', 'goggles' => '1', 'gasmask' => '1', 'gasmask_type' => '有機ガス用', 'fire_water' => '不可', 'fire_method' => '粉末・泡消火器',
        'info_sds' => '有', 'info_analysis' => '無', 'info_sample' => '有', 'sample_kind' => '均一', 'info_photo' => '有', 'products' => array($p1, $p2)));
    $v1 = $d; $v1['comp_req'] = array_slice($d['comp_req'], 0, 2); $v1['date'] = ($fy + 1) . '-01-20';
    $db->prepare('INSERT INTO wds_versions (wds_id, ver, data, change_kind, change_note, author, confirmer, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute(array($w, 1, json_encode($v1, JSON_UNESCAPED_UNICODE), '新規', '作成', '見本 花子', '処理業者 担当（見本）', date('Y-m-d H:i:s', strtotime('-60 days'))));
    $db->prepare('INSERT INTO wds_versions (wds_id, ver, data, change_kind, change_note, author, confirmer, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute(array($w, 2, json_encode($d, JSON_UNESCAPED_UNICODE), '改訂', '⑦ にエチルベンゼンを追加（化管法の第一種指定化学物質の名称と割合）', '見本 花子', '処理業者 担当（見本）', $now));
}

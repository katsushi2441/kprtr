<?php
// デモのトップ：Kurage PRTR・WDS 台帳 の説明。台帳の画面は kprtr.php
$base = is_file(__DIR__ . '/kprtr_substances.php') ? __DIR__ : dirname((string)$_SERVER['SCRIPT_FILENAME']);   // 手元の試験ではリンクで置くので、開いた場所の表を読む
require $base . '/kprtr_substances.php'; require $base . '/kprtr_seido.php';
$url = 'https://proto.exbridge.jp/kprtr/';
$kapp = 'c2125a1850107084';   // kappstore の商品ID
$title = 'PRTR届出の集計とWDS（廃棄物データシート）の作成｜化管法の対象物質の照合と年間取扱量（Kurage PRTR・WDS 台帳）';
$desc = '化管法（PRTR）の届出の集計と、産業廃棄物の WDS（廃棄物データシート）の作成・管理をする業務システムのデモです。製品の成分を第一種指定化学物質（政令番号・管理番号）と照合し、年度・事業所ごとの年間取扱量と届出の要件の目安、排出量・移動量の記録、届出書の下書きの印刷・CSV、環境省の WDS 様式（第3版）での作成と版の管理まで。';
$share = '【Kurage PRTR・WDS 台帳】PRTR の届出の集計（化管法の対象物質の照合・年間取扱量・排出量と移動量）と、WDS（廃棄物データシート）の作成・版の管理をする業務システムのデモ。';
$faq = array(
    array('PRTR の届出が必要な事業者は？', '次の3つをすべて満たす事業者です（PRTR届出の手引き）。(1) 対象業種（製造業など施行令第三条の24業種）を営んでいる、(2) 事業者全体で常時使用する従業員が21人以上、(3) いずれかの第一種指定化学物質の年間取扱量が1トン以上（特定第一種指定化学物質は0.5トン以上）の事業所を持っている、または特別要件施設（下水道終末処理施設・廃棄物処理施設・ダイオキシン類の特定施設など）を設置している。このシステムは、入れた記録からこの3つを目安で判定します。'),
    array('年間取扱量はどう計算しますか？', '年間取扱量は、年度（4月〜翌3月）の対象物質の年間製造量と年間使用量の合計です。原材料の年間使用量は「年間購入量 ＋ 年度初めの在庫 − 年度末の在庫」、そこに含まれる物質の量は「原材料の年間使用量 × 含有率 ÷ 100」で出し、同じ物質を含む原材料の分をすべて足します（PRTR排出量等算出マニュアル）。含有率が1質量%（特定第一種は0.1質量%）未満の製品の成分は入れません。'),
    array('PRTR の届出の期間は？', '毎年4月1日から6月30日までに、前の年度（4月〜翌3月）に把握した排出量・移動量を、事業所ごとに都道府県等へ届け出ます（6月30日が土日のときは次の月曜日まで）。届出は電子による届出が基本です。このシステムは届出書（様式第1）の項目に沿った下書きと CSV を出します。'),
    array('排出量・移動量は自動で計算されますか？', '自動では推計しません。大気・公共用水域・土壌・埋立処分の排出量と、下水道・事業所の外への移動量を、物質ごとに人が入れます。算出の方法（物質収支・実測・排出係数・物性値など）と根拠のメモを残せます。届出書に書く数値は、有効数字2桁（1kg 未満は小数1桁）に直して表示します。'),
    array('WDS（廃棄物データシート）とは？', '排出事業者が、産業廃棄物の処理を委託するときに、廃棄物の性状や取り扱いの注意を処理業者に伝えるための書式です。環境省が「廃棄物情報の提供に関するガイドライン（WDSガイドライン）」で様式を示しています。このシステムは第3版（令和7年12月）の様式の16項目に沿って作り、直すたびに版を残して、変更履歴の欄に出します。'),
    array('PRTR と WDS はどうつながりますか？', '廃棄物処理法施行規則の改正（令和8年1月施行）で、化管法の第一種指定化学物質等取扱事業者が産業廃棄物の処理を委託するときは、廃棄物に含まれる・付着している第一種指定化学物質の名称と量または割合を委託契約に含めることになりました。WDS の「⑦廃棄物の組成・成分情報」の欄に書く情報です。このシステムでは、台帳の原材料の成分から第一種指定化学物質を引用して、WDS の下書きにできます。'),
    array('対象物質の一覧はどこから？', '特定化学物質の環境への排出量の把握等及び管理の改善の促進に関する法律施行令の別表第一（第一種 515物質・うち特定第一種 23）と別表第二（第二種 134物質）を e-Gov 法令検索から取り、環境省・経済産業省の一覧の管理番号と突き合わせて同梱しています。CAS 登録番号は、再配布に CAS の許可が要るため同梱していません。SDS に書かれた CAS と政令番号を、台帳の中の対応表に足していきます。'),
    array('データはどこに置かれますか？', '自社のサーバーやレンタルサーバーに置いた PHP と SQLite のファイルに入ります。外部のクラウドサービスへは送りません（AI を社外のサービスにつないだときは、貼った SDS の文章だけが送られます）。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage PRTR・WDS 台帳', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kprtr-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage PRTR・WDS 台帳', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$S = kp_substances(); $n1 = count(array_filter($S, fn($s) => $s['kind'] === 1)); $nt = count(array_filter($S, fn($s) => $s['tokutei'])); $n2 = count($S) - $n1;
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kprtr-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kprtr-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#0f766e;--bd:#0b524c;--ink:#16201f;--mut:#5d6866;--line:#dde6e4;--paper:#f5f9f8}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}a{color:var(--bd)}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e3f3f0;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #c5d1ce}
.pshare .btn.xb{background:#16201f;color:#fff;border-color:#16201f}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
h3{font-size:17px;margin:0 0 6px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(22,32,31,.04);min-width:0}
.card p{margin:0;font-size:15px;color:#2c3634}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e3f3f0;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch}
table{border-collapse:collapse;width:100%;font-size:14.5px;background:#fff}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}th{background:#eef5f3;white-space:nowrap}td.n{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.calc{font-size:17px;background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 18px}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#2c3634}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage PRTR・WDS 台帳</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">化管法（PRTR）の届出と、産業廃棄物の WDS の実務に</span>
    <h1>PRTR の届出の集計と、WDS（廃棄物データシート）の作成を、ひとつの台帳で。</h1>
    <p class="lead">原材料の SDS の成分を、化管法の第一種指定化学物質（政令番号・管理番号）と照合し、年度・事業所ごとの年間取扱量と届出の要件の目安を出します。排出量・移動量を記録して届出書の下書きを印刷・CSV で。産業廃棄物ごとの WDS は環境省の様式（第3版）で作り、版を残します。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kprtr'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kprtr') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kprtr.php">デモを開く</a></div>
    <p class="hint">デモには、架空の塗装工場の見本（事業所2か所・原材料6製品・前年度の使用量・排出量・WDS 1件）が入っています。製品や使用量を足したり、WDS を作ったりして試せます（あなた専用で、2日で消えます）。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">製品の台帳</span><h3>原材料と SDS の成分</h3><p>製品名・メーカー・SDS の PDF と、成分（物質名・CAS 番号・含有率）を記録します。SDS の本文を貼ると成分の下書きが入り、CSV でも入れられます。保存するのは人です。</p></div>
  <div class="card"><span class="tag">対象物質の照合</span><h3>政令番号・管理番号</h3><p>化管法の第一種指定化学物質 <?= $n1 ?>（特定第一種 <?= $nt ?>）・第二種 <?= $n2 ?> の一覧を同梱。政令番号・CAS の対応表・名称で照合し、政令番号と管理番号を出します。</p></div>
  <div class="card"><span class="tag">年間取扱量</span><h3>使用量 × 含有率</h3><p>年度・事業所ごとに製品の使用量（購入量と在庫から）を入れると、物質ごとの年間取扱量を出し、1t（特定第一種 0.5t）の目安と比べます。</p></div>
  <div class="card"><span class="tag">届出の目安</span><h3>業種・従業員・取扱量</h3><p>対象業種・従業員21人以上・取扱量の3つの要件を目安で判定し、目安以上・目安に近い物質を一覧の上に出します。</p></div>
  <div class="card"><span class="tag">排出量・移動量</span><h3>届出書の様式に沿って</h3><p>大気・公共用水域・土壌・埋立、下水道・事業所の外への移動を物質ごとに記録。算出の方法と根拠を残し、届出書（様式第1）の下書きを印刷・CSV で出します。</p></div>
  <div class="card"><span class="tag">WDS</span><h3>廃棄物データシートと版</h3><p>環境省の WDS 様式（第3版）の16項目で廃棄物ごとに作成・印刷。台帳の成分から第一種指定化学物質を引用でき、直すたびに版が残ります。</p></div>
</div></section>

<section><h2>PRTR の届出の要件（目安）</h2>
<p>次の3つをすべて満たす事業者が、事業所ごとに、前の年度の排出量・移動量を毎年4月1日〜6月30日に届け出ます（PRTR届出の手引き 2026年3月）。</p>
<div class="grid3">
  <div class="card rule"><h3>(1) 対象業種</h3><p>金属鉱業・製造業・電気業・ガス業・下水道業・燃料小売業・自動車整備業・産業廃棄物処分業・医療業・自然科学研究所など24業種（施行令第三条）。</p></div>
  <div class="card rule"><h3>(2) 従業員 21人以上</h3><p>事業者全体で常時使用する従業員の数が21人以上（施行令第四条第二号）。</p></div>
  <div class="card rule"><h3>(3) 年間取扱量</h3><p>いずれかの第一種指定化学物質が1トン以上、または特定第一種が0.5トン以上の事業所がある。特別要件施設を設置している事業所も対象（施行令第四条第一号）。</p></div>
</div>
<div class="calc" style="margin-top:14px">塗料A（年間使用量 22.1t・トルエン 10%）＋ シンナーB（9.3t・トルエン 10%）<br>トルエンの年間取扱量 ＝ 22.1t × 10% ＋ 9.3t × 10% ＝ <b>3.14t</b>（1t 以上）<br><span class="hint">PRTR排出量等算出マニュアル 第5.3版 第Ⅰ部の例。このシステムの計算の試験でも、この例の答えと一致することを確かめています。</span></div>
<p class="hint">含有率が1質量%（特定第一種は0.1質量%）未満の製品、固形物（粉状・粒状を除く）、密封された状態で使う製品、一般消費者用の製品、再生資源は、使用量を把握しなくてよいとされています（施行令第五条・算出マニュアル）。判定は目安です。手引きと届出先の都道府県等で確認してください。</p>
</section>

<section><h2>WDS（廃棄物データシート）の16項目</h2>
<p>環境省「廃棄物情報の提供に関するガイドライン（第3版・令和7年12月）」の WDS 様式の項目に沿って作ります。</p>
<div class="scroll-x"><table><tr><th>No.</th><th>項目</th><th>No.</th><th>項目</th></tr>
<?php $items = array('作成年月日', '排出事業者の名称等', '廃棄物の名称', '廃棄物の発生工程', '廃棄物の種類', '特定有害廃棄物', '廃棄物の組成・成分情報', 'その他含有物質', '水道水源における消毒副生成物前駆物質', '有害特性', '廃棄物の物理的・化学的性状', '品質安定性', '荷姿', '排出頻度・数量', '特別注意事項', 'その他の情報');
for ($i = 0; $i < 8; $i++): ?><tr><td><?= $i + 1 ?></td><td><?= e($items[$i]) ?></td><td><?= $i + 9 ?></td><td><?= e($items[$i + 8]) ?></td></tr>
<?php endfor; ?></table></div>
<p class="hint">廃棄物処理法施行規則第8条の4の2第6号ヘ（令和8年1月施行）：化管法の第一種指定化学物質等取扱事業者が産業廃棄物の処理を委託するときは、廃棄物に含まれる・付着している第一種指定化学物質の名称と量または割合を、委託契約に含める。出どころ：<a href="<?= e(KP_WDS_URL) ?>" target="_blank" rel="noopener">環境省 WDS ガイドライン</a>・e-Gov 法令検索。</p>
</section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>原材料と成分を登録する</h3><p>SDS の本文を貼って成分の下書きを作り、政令番号の照合を確かめて保存します。</p></div>
  <div class="card"><h3>年度の使用量を入れる</h3><p>事業所ごとに、製品の購入量と年度初め・年度末の在庫を入れると、物質ごとの年間取扱量と届出の目安が出ます。</p></div>
  <div class="card"><h3>排出量を記録し、WDS を作る</h3><p>目安以上の物質の排出量・移動量を入れて届出書の下書きを印刷。廃棄物ごとに WDS を作り、版を残します。</p></div>
</div></section>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>届出の判断・提出はしません</h3><p>届出の要否は入れた記録から出した目安です。提出は PRTR届出システム（電子）などで行います。届出書の下書きは様式の項目に沿ったものです。</p></div>
  <div class="card rule"><h3>排出量の自動推計・有害性の説明はしません</h3><p>排出量・移動量は人が算出して入れます。物質の性質・有害性の説明は載せず、政令番号と区分の照合だけをします。CAS 登録番号の一覧は同梱しません。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社の事業所で使いたい方へ</h2>
<p>PHP が動く社内のサーバーやレンタルサーバーに置くだけで動くシステムです。ソースコードごとお渡しするので、月額はかかりません。今の原材料の一覧（Excel など）の取り込みや、自社の WDS の書式に合わせた印刷、設置までご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><?php if ($kapp !== ''): ?><a class="btn" href="https://kappstore.exbridge.jp/app.php?id=<?= e($kapp) ?>#ref=kprtr-demo">導入版を見る</a><?php endif; ?><a class="btn ghost" href="https://exbridge.jp/contact.php?ref=kprtr-demo&amp;subject=<?= rawurlencode('「Kurage PRTR・WDS 台帳」の導入について') ?>#form">導入について相談する</a></p></div></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。デモの会社と製品は架空の見本です。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>

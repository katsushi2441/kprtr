#!/usr/bin/env python3
"""画面を通しで確かめる（デモの置き場で動かす）。
製品 → 成分（SDS の文から読み取り・旧い政令番号の直し）→ 照合 → 使用量 → 取扱量と届出の目安 → 排出量 → 届出書の印刷・CSV
→ WDS の作成（台帳から引用）・版 2・印刷 → 検索 → スマホ幅。
  tests/serve_local.sh 18401 demo &   のあとで   /usr/bin/python3 tests/e2e.py [URL]
公開したデモにも使える: /usr/bin/python3 tests/e2e.py https://proto.exbridge.jp/kprtr/kprtr.php --ai（--ai で AI の下書きも試す）
撮影は outputs/shots/e2e_*.png。
"""
import pathlib
import re
import sys

from playwright.sync_api import sync_playwright

ARGS = [a for a in sys.argv[1:] if not a.startswith("--")]
AI = "--ai" in sys.argv   # AI の下書きも試す（デモの AI につながっているとき）
URL = ARGS[0] if ARGS else "http://127.0.0.1:18401/kprtr.php"
LP = URL.rsplit("/", 1)[0] + "/"
SHOTS = pathlib.Path(__file__).resolve().parent.parent / "outputs" / "shots"
SHOTS.mkdir(parents=True, exist_ok=True)
errors, n = [], [0]
SDS = """安全データシート（試験）
製品名：試験用塗料C
会社名：見本化学株式会社
3. 組成及び成分情報
トルエン　108-88-3　40%　化管法 第1種 政令番号 1-300
酢酸ブチル　123-86-4　30%"""


def check(what, got, want):
    n[0] += 1
    ok = got == want
    print(f"  {'OK' if ok else 'NG'}  {what}: {got!r}" + ("" if ok else f"（答え {want!r}）"))
    if not ok:
        errors.append(what)


def open_details(page):
    page.evaluate("document.querySelectorAll('details').forEach(d => d.open = true)")


def kg(page, name):
    """取扱量の表で、その物質の年間取扱量（kg）の数。"""
    row = page.locator("tr", has=page.locator("b", has_text=re.compile("^" + name + "$"))).first
    t = row.inner_text()
    m = re.search(r"([\d,]+(?:\.\d+)?) kg", t)
    return m.group(1) if m else t


def no_overflow(page):
    return page.evaluate("document.scrollingElement.scrollWidth <= window.innerWidth + 1")


with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP", accept_downloads=True)
    page = ctx.new_page()
    page.on("pageerror", lambda e: errors.append(f"JS: {e}"))

    def dl(url):
        with page.expect_download() as d:
            page.evaluate("u => { const a = document.createElement('a'); a.href = u; document.body.appendChild(a); a.click(); a.remove(); }", url)
        return pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig")

    print("■ 説明のページ")
    page.goto(LP)
    check("題名に PRTR と WDS", all(k in page.title() for k in ("PRTR", "WDS", "廃棄物データシート")), True)
    check("noindex が無い", page.locator("meta[name=robots][content*=noindex]").count(), 0)
    check("説明のページに「無料」と書いていない（共通の販売代理の案内 partner-bar.js は除く）", "無料" in ctx.request.get(LP).text(), False)
    page.click("a.btn:has-text('デモを開く')")
    page.wait_for_url(re.compile(r"kprtr\.php"))

    print("■ ホーム（見本のデータ）")
    body = page.inner_text("body")
    check("本社工場は届出の対象になりそう", "届出の対象になりそう" in body, True)
    check("目安以上 3物質・近い 1物質", "目安以上 3物質・近い 1物質" in body, True)
    page.screenshot(path=str(SHOTS / "e2e_home.png"), full_page=True)
    base_tol = kg_tol = None

    print("■ 取扱量（見本）")
    page.goto(URL + "?p=totals")
    check("トルエン 1,865 kg（見本の手計算）", kg(page, "トルエン"), "1,865")
    check("ニッケル化合物 540 kg は特定第一種の目安 500 kg 以上", "目安以上" in page.locator("tr", has=page.locator("b", has_text="ニッケル化合物")).first.inner_text(), True)
    check("鉛 0.08% は下限（0.1%）未満なので入れない", "含有率が少ないので入れていない成分（1）" in page.inner_text("body"), True)

    if AI:
        print("■ AI の下書き（SDS を貼る）")
        page.goto(URL + "?p=product_edit")
        open_details(page)
        page.fill("textarea[name=sds_text]", SDS.replace("試験用塗料C", "試験用塗料D"))
        page.click("button[name=act][value=ai]")
        page.wait_for_load_state(timeout=180000)
        check("AI：製品名", page.locator("input[name=name]").input_value(), "試験用塗料D")
        names = page.locator("input[name='c_name[]']").evaluate_all("els => els.map(e => e.value)")
        nos = page.locator("input[name='c_no[]']").evaluate_all("els => els.map(e => e.value)")
        check("AI：トルエンが入り、旧い政令番号は 1-347 に直る", "トルエン" in names and nos[names.index("トルエン")] == "1-347", True)
        page.screenshot(path=str(SHOTS / "e2e_ai.png"), full_page=True)

    print("■ 製品を足す（SDS の文から読み取り）")
    page.goto(URL + "?p=product_edit")
    open_details(page)
    page.fill("textarea[name=sds_text]", SDS)
    page.click("button[name=act][value=rules]")
    page.wait_for_load_state()
    check("製品名", page.locator("input[name=name]").input_value(), "試験用塗料C")
    check("1行目の成分", page.locator("input[name='c_name[]']").nth(0).input_value(), "トルエン")
    check("旧い政令番号 1-300 を今の 1-347 に直す", page.locator("input[name='c_no[]']").nth(0).input_value(), "1-347")
    check("直したことを注に出す", "旧い番号と見て" in page.inner_text("body"), True)
    check("含有率 40", page.locator("input[name='c_pct[]']").nth(0).input_value(), "40")
    page.screenshot(path=str(SHOTS / "e2e_product_edit.png"), full_page=True)
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=product&id="))
    prod_url = page.url
    pid = re.search(r"id=(\d+)", prod_url).group(1)
    body = page.inner_text("body")
    check("トルエンは政令番号で照合", "1-347" in body and "政令番号で" in body, True)

    print("■ 使用量を足す（購入 1000 ＋ 年度初め 100 − 年度末 300 ＝ 800 kg）")
    page.goto(URL + "?p=usage")
    page.select_option("select[name=product_id]", pid)
    page.fill("input[name=purchase]", "1000")
    page.fill("input[name=stock_begin]", "100")
    page.fill("input[name=stock_end]", "300")
    page.click("#f button.btn:has-text('足す')")
    page.wait_for_load_state()
    check("使用量の行に 800 kg", "800 kg" in page.locator("tr", has_text="試験用塗料C").first.inner_text(), True)

    print("■ 取扱量（1,865 ＋ 800 × 40% ＝ 2,185 kg）")
    page.goto(URL + "?p=totals")
    check("トルエン 2,185 kg", kg(page, "トルエン"), "2,185")
    page.screenshot(path=str(SHOTS / "e2e_totals.png"), full_page=True)

    print("■ 排出量（大気 1234.5 kg → 届出書は 1200）")
    page.goto(URL + "?p=release&no=1-347")
    check("見本の算出の方法（物質収支）が選ばれたまま開く", page.locator("input[name='method[]'][value='1']").is_checked(), True)
    check("見本の廃棄物の処理方法（02）が選ばれたまま開く", page.locator("input[name='waste_methods[]'][value='02']").is_checked(), True)
    page.fill("input[name=air]", "1234.5")
    page.click("button.btn:has-text('保存')")
    page.wait_for_url(re.compile(r"p=totals"))
    page.goto(URL + "?p=form")
    body = page.inner_text("body")
    check("届出書の下書きにトルエン", "トルエン" in body, True)
    check("大気 1200（有効数字2桁）", "1200" in body, True)
    check("保存し直しても算出の方法が残る", "算出の方法 物質収支" in page.locator(".card", has_text="別紙番号 2").inner_text(), True)
    page.screenshot(path=str(SHOTS / "e2e_form.png"), full_page=True)
    csv = dl(URL + "?p=csv&t=form")
    check("届出書の CSV にトルエンと 1200", "トルエン" in csv and "1200" in csv, True)
    csv = dl(URL + "?p=csv&t=totals")
    check("取扱量の CSV に 2185", "2185" in csv, True)

    print("■ WDS を作る（台帳から引用）→ 版 2")
    page.goto(URL + "?p=wds_edit")
    page.fill("input[name=waste_name]", "試験の廃塗料")
    open_details(page)
    page.check(f"input[name='products[]'][value='{pid}']")
    page.click("button[name=act][value=quote]")
    page.wait_for_load_state()
    names = page.locator("input[name='comp_req_name[]']").evaluate_all("els => els.map(e => e.value)")
    check("引用した物質にトルエン", "トルエン" in names, True)
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=wds_view&id="))
    wid = re.search(r"id=(\d+)", page.url).group(1)
    page.goto(URL + f"?p=wds_edit&id={wid}")
    page.fill("textarea[name=process]", "塗装ブースの洗浄（試験）")
    if page.locator("[name=change_note]").count():
        page.fill("[name=change_note]", "発生工程を足した")
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=wds_view&id="))
    body = page.inner_text("body")
    check("版 2 ができた", "版 2" in body or "第2版" in body, True)
    page.goto(URL + f"?p=wds_print&id={wid}")
    body = page.inner_text("body")
    check("WDS の印刷に名称とトルエン", "試験の廃塗料" in body and "トルエン" in body, True)
    page.screenshot(path=str(SHOTS / "e2e_wds_print.png"), full_page=True)

    print("■ 検索")
    page.goto(URL + "?p=search&q=108-88-3")
    check("CAS で試験用塗料C が出る", "試験用塗料C" in page.inner_text("body"), True)
    page.goto(URL + "?p=search&q=300")
    check("管理番号 300 でトルエン", "トルエン" in page.inner_text("body"), True)

    print("■ スマホ幅（390px）")
    m = b.new_context(viewport={"width": 390, "height": 844}, locale="ja-JP", is_mobile=True, storage_state=ctx.storage_state())
    mp = m.new_page()
    for q, name in (("", "home"), ("?p=totals", "totals"), ("?p=product&id=" + pid, "product"), ("?p=wds_view&id=" + wid, "wds")):
        mp.goto(URL + q)
        check(f"横にはみ出さない（{name}）", no_overflow(mp), True)
        mp.screenshot(path=str(SHOTS / f"e2e_m_{name}.png"), full_page=True)
    mp.goto(LP)
    check("横にはみ出さない（説明のページ）", no_overflow(mp), True)
    mp.screenshot(path=str(SHOTS / "e2e_m_lp.png"), full_page=True)
    b.close()
print(f"\n確かめた数: {n[0]}  エラー: {errors or 'なし'}")
sys.exit(1 if errors else 0)

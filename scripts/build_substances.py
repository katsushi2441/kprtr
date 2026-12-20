#!/usr/bin/env python3
"""化管法の指定化学物質の一覧（public/kprtr_substances.php）を、一次情報から作り直す。

  /usr/bin/python3 scripts/build_substances.py [--fetch] [--check]
  --check は書かずに、同梱の一覧と一致するかだけを確かめる（tests/verify_egov.py が使う）。

材料（--fetch で取り直す。ふだんは outputs/ に取ってあるものを使う）:
  1. e-Gov 法令API: 特定化学物質の環境への排出量の把握等及び管理の改善の促進に関する法律施行令（412CO0000000138）
       別表第一（第一種 515）・別表第二（第二種 134）の号番号と名称、第四条の特定第一種（23）と元素等への換算
  2. 環境省「第一種指定化学物質リスト」「第二種指定化学物質リスト」（2021年改正、2023年4月1日施行）の PDF
       https://www.env.go.jp/chemi/prtr/archive/target_chemi/01.pdf ・ 02.pdf（公共データ利用規約 第1.0版）
       … 管理番号と号番号の対応
  3. 経済産業省「化管法管理番号リスト」（211015reflist.xlsx）… 管理番号・読みやすい表記（算用数字）・別名。
       表記と別名は、2 の環境省の PDF の本文にも同じ文字があることを確かめたものだけを使う。管理番号は 2 と一致を確かめる。

CAS 登録番号は入れない（環境省の一覧に「CAS の事前許可なく CAS 登録番号を再配布することは禁じられています」とある）。
CAS と物質の対応は、利用者が台帳の中で持つ（docs/03_seido.md）。
"""
import base64
import json
import pathlib
import re
import subprocess
import sys
import unicodedata
import urllib.request
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from xlsx_rows import rows  # noqa: E402

EGOV = ROOT / "outputs" / "egov"; METI = ROOT / "outputs" / "meti"
EGOV.mkdir(parents=True, exist_ok=True); METI.mkdir(parents=True, exist_ok=True)
UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36"
LAW = "412CO0000000138"
KANNUM = {"〇": 0, "一": 1, "二": 2, "三": 3, "四": 4, "五": 5, "六": 6, "七": 7, "八": 8, "九": 9}


def get(url, path):
    if "--fetch" in sys.argv or not path.exists():
        req = urllib.request.Request(url, headers={"User-Agent": UA})
        with urllib.request.urlopen(req, timeout=120) as r:
            path.write_bytes(r.read())
    return path


def kan2int(s):
    """漢数字（五百十五 など）を整数に。"""
    total, cur = 0, 0
    for ch in s:
        if ch in KANNUM: cur = KANNUM[ch]
        elif ch == "十": total += (cur or 1) * 10; cur = 0
        elif ch == "百": total += (cur or 1) * 100; cur = 0
        elif ch == "千": total += (cur or 1) * 1000; cur = 0
    return total + cur


def text(e):
    """要素の文字（ルビの読み Rt は除く。「砒ひ素」を「砒素」に）。"""
    out = []
    def walk(x):
        if x.tag == "Rt": 
            if x.tail: out.append(x.tail)
            return
        if x.text: out.append(x.text)
        for c in x: walk(c)
        if x.tail and x is not e: out.append(x.tail)
    walk(e)
    return re.sub(r"\s+", "", "".join(out))


def norm(s):
    s = unicodedata.normalize("NFKC", s or "")
    s = s.replace("’", "'").replace("′", "'").replace("‐", "-").replace("−", "-").replace("―", "-").replace("–", "-")
    return re.sub(r"\s+", "", s)


def main():
    p = get(f"https://laws.e-gov.go.jp/api/2/law_data/{LAW}?response_format=json&law_full_text_format=xml", EGOV / f"{LAW}.json")
    d = json.loads(p.read_text(encoding="utf-8")); rev = d["revision_info"]
    root = ET.fromstring(base64.b64decode(d["law_full_text"]))
    law = {}
    for at in root.iter("AppdxTable"):
        title = text(at.find("AppdxTableTitle")); kind = 1 if title == "別表第一" else 2 if title == "別表第二" else 0
        for it in at.findall("Item"):
            law[(kind, int(it.get("Num")))] = text(it.find("ItemSentence"))
    art4 = next(text(a) for a in root.find(".//MainProvision").iter("Article") if a.get("Num") == "4")
    m = re.search(r"特定第一種指定化学物質（(別表第一.*?)に掲げる第一種指定化学物質をいう", art4)
    tokutei = {kan2int(x) for x in re.findall(r"第([〇一二三四五六七八九十百]+)号", m.group(1))}
    conv = {}
    for no, el in re.findall(r"別表第一第([〇一二三四五六七八九十百]+)号に掲げる第一種指定化学物質(.+?)(?=（[０-９0-9]+）|ロその年度|ハ前条|$)", art4):
        conv[kan2int(no)] = el
    print(f"e-Gov: {rev['law_title']} 版 {rev['law_revision_id']}  第一種 {sum(1 for k in law if k[0]==1)} 第二種 {sum(1 for k in law if k[0]==2)} 特定 {len(tokutei)} 換算 {len(conv)}")

    env = {}
    envtext = {}
    for kind in (1, 2):
        pdf = get(f"https://www.env.go.jp/chemi/prtr/archive/target_chemi/0{kind}.pdf", METI / f"env_0{kind}.pdf")
        txt = subprocess.run(["pdftotext", "-layout", str(pdf), "-"], capture_output=True, text=True, check=True).stdout
        envtext[kind] = norm(txt)
        for line in txt.splitlines():
            mm = re.match(r"^\s*(\d+)\s+(\d+)\s+\S", line)
            if mm: env[(kind, int(mm.group(2)))] = int(mm.group(1))
    print(f"環境省 PDF: 管理番号と号番号の対応 {len(env)} 行")

    x = get("https://www.meti.go.jp/policy/chemical_management/law/pdf/211015reflist.xlsx", METI / "211015reflist.xlsx")
    meti = {}
    for r in list(rows(x).values())[0]:
        r = (r + [None] * 20)[:20]
        if not (r[0] and str(r[0]).isdigit() and r[8] and re.match(r"^[12]-\d{3}$", str(r[8]).strip())): continue
        kind = int(str(r[8]).strip()[0]); no = int(str(r[8]).strip()[2:])
        meti[(kind, no)] = {"kanri": int(r[0]), "name": (r[1] or "").strip(), "alias": (r[2] or "").strip(), "tokutei": bool(r[6])}
    print(f"経産省 Excel: 2021年改正の政令番号のある行 {len(meti)}")

    bad, out, notes = [], [], []
    for (kind, no), name in sorted(law.items()):
        k_env = env.get((kind, no)); mt = meti.get((kind, no), {})
        if k_env is None: bad.append(f"{kind}-{no:03d} 環境省 PDF に無い")
        if mt.get("kanri") != k_env: bad.append(f"{kind}-{no:03d} 管理番号が違う 経産省 {mt.get('kanri')} 環境省 {k_env}")
        if kind == 1 and mt.get("tokutei", False) != (no in tokutei): bad.append(f"1-{no:03d} 特定第一種の印が政令と違う")
        disp = mt.get("name", ""); alias = mt.get("alias", "")
        # PDF は長い名前を折り返すので、先頭の24字（別名は12字）で確かめる。見つからない表記・別名は使わない（政令の名称だけにする）
        if disp and norm(disp)[:24] not in envtext[kind]: notes.append(f"{kind}-{no:03d} 表記を使わない（環境省 PDF に同じ文字が無い）: {disp}"); disp = ""
        if alias and norm(alias)[:12] not in envtext[kind]: notes.append(f"{kind}-{no:03d} 別名を使わない（環境省 PDF に同じ文字が無い）: {alias}"); alias = ""
        out.append({"k": kind, "no": f"{kind}-{no:03d}", "kanri": k_env, "name": name, "disp": disp, "alias": alias,
                    "tokutei": 1 if (kind == 1 and no in tokutei) else 0, "conv": conv.get(no, "") if kind == 1 else ""})
    for b in notes: print("  注", b)
    for b in bad: print("  NG", b)
    print(f"突き合わせ: {len(out)} 物質  違い {len(bad)}")
    if bad and "--force" not in sys.argv: return 1

    def q(s): return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"
    lines = ["<?php", "/**", " * 化管法の指定化学物質の一覧（scripts/build_substances.py が作る。手で直さない）。",
             f" * 政令: e-Gov 法令API {LAW} 版 {rev['law_revision_id']}（別表第一・別表第二・第四条）",
             " * 管理番号・表記・別名: 環境省「第一種/第二種指定化学物質リスト（2021年改正、2023年4月1日施行）」（公共データ利用規約 第1.0版）を加工して作成。経済産業省「化管法管理番号リスト」と突き合わせ済み。",
             " * CAS 登録番号は含めない（再配布に CAS の許可が要るため）。出どころ: data/NOTICE.md",
             " * 列: 種別(1=第一種,2=第二種), 政令番号, 管理番号, 政令の名称, 表記(算用数字), 別名, 特定第一種(1/0), 元素等への換算",
             " */", "declare(strict_types=1);",
             f"const KP_SUBST_VERSION = {q(rev['law_revision_id'])};",
             "function kp_substances(): array", "{", "    static $s = null; if ($s !== null) return $s; $s = array();", "    foreach (array("]
    for o in out:
        lines.append(f"        array({o['k']},{q(o['no'])},{o['kanri']},{q(o['name'])},{q(o['disp'])},{q(o['alias'])},{o['tokutei']},{q(o['conv'])}),")
    lines += ["    ) as $r) $s[$r[1]] = array('kind' => $r[0], 'no' => $r[1], 'kanri' => $r[2], 'name' => $r[3], 'disp' => $r[4] !== '' ? $r[4] : $r[3], 'alias' => $r[5], 'tokutei' => (bool)$r[6], 'conv' => $r[7]);",
              "    return $s;", "}", ""]
    dest = ROOT / "public" / "kprtr_substances.php"
    if "--check" in sys.argv:
        same = dest.read_text(encoding="utf-8") == "\n".join(lines)
        print("同梱の一覧と一次情報から作り直したものが " + ("一致" if same else "違う（scripts/build_substances.py --fetch で作り直す）"))
        return 0 if same else 1
    dest.write_text("\n".join(lines), encoding="utf-8")
    print("書いた: public/kprtr_substances.php")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())

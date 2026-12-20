#!/usr/bin/env python3
"""同梱の物質の一覧と、制度の数字・業種を、一次情報（e-Gov 法令API・環境省の一覧）と突き合わせる。
  /usr/bin/python3 tests/verify_egov.py [--fetch]
1. scripts/build_substances.py --check … 一覧（政令番号・管理番号・名称・特定第一種・換算）を作り直して同梱のものと比べる
2. 施行令 第三条の業種（24）・第四条の 1トン／0.5トン（特定）・21人・第五条の 1%／0.1% を、kprtr_seido.php の値と比べる
"""
import base64
import json
import pathlib
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parent.parent
bad, n = [], [0]


def check(what, ok):
    n[0] += 1
    print(f"  {'OK' if ok else 'NG'}  {what}")
    if not ok:
        bad.append(what)


args = ["/usr/bin/python3", str(ROOT / "scripts" / "build_substances.py"), "--check"] + (["--fetch"] if "--fetch" in sys.argv else [])
r = subprocess.run(args, capture_output=True, text=True)
print(r.stdout.strip())
check("物質の一覧が一次情報と一致", r.returncode == 0)

d = json.loads((ROOT / "outputs" / "egov" / "412CO0000000138.json").read_text(encoding="utf-8"))
root = ET.fromstring(base64.b64decode(d["law_full_text"]))
arts = {a.get("Num"): a for a in root.find(".//MainProvision").iter("Article")}


def clean(e):
    return re.sub(r"\s+", "", "".join(t for x in e.iter() if x.tag != "Rt" for t in [x.text or ""]))


law_ind = [clean(it.find("ItemSentence")) for it in arts["3"].findall(".//Item")]
php = subprocess.run(["php", "-r", "require '" + str(ROOT / "public" / "kprtr_seido.php") + "'; echo json_encode(array('ind' => kp_industries(), 'ton' => KP_TON, 'tt' => KP_TON_TOKUTEI, 'emp' => KP_EMPLOYEES, 'pct' => KP_PCT, 'pt' => KP_PCT_TOKUTEI), JSON_UNESCAPED_UNICODE);"],
                     capture_output=True, text=True, check=True)
s = json.loads(php.stdout)
check(f"第三条の業種 {len(law_ind)} が kp_industries と同じ順・同じ文字", law_ind == [re.sub(r"\s+", "", x) for x in s["ind"]])
a4, a5 = clean(arts["4"]), clean(arts["5"])
check("第四条: 特定第一種以外は 1トン以上（KP_TON=1000kg）", "一トン以上である事業所" in a4 and s["ton"] == 1000)
check("第四条: 特定第一種は 0.5トン以上（KP_TON_TOKUTEI=500kg）", "〇・五トン以上である事業所" in a4 and s["tt"] == 500)
check("第四条: 常時使用する従業員の数が 21人以上（KP_EMPLOYEES）", "二十一人以上" in a4 and s["emp"] == 21)
check("第五条: 製品の含有率 1% 以上（KP_PCT）・特定第一種 0.1% 以上（KP_PCT_TOKUTEI）", "一パーセント以上" in a5 and "〇・一パーセント以上" in a5 and s["pct"] == 1 and s["pt"] == 0.1)
print(f"\n確かめた数: {n[0]}  違い: {bad or 'なし'}  （e-Gov 版 {d['revision_info']['law_revision_id']}）")
sys.exit(1 if bad else 0)

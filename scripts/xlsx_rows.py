"""xlsx を外部ライブラリなしで読む（共有文字列・数値・インライン文字列）。rows(path) → シートごとの行のリスト。"""
import re
import zipfile
import xml.etree.ElementTree as ET

NS = {"m": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}


def _col(ref):
    n = 0
    for ch in re.match(r"[A-Z]+", ref).group(0):
        n = n * 26 + ord(ch) - 64
    return n - 1


def rows(path):
    z = zipfile.ZipFile(path)
    ss = []
    if "xl/sharedStrings.xml" in z.namelist():
        for si in ET.fromstring(z.read("xl/sharedStrings.xml")).findall("m:si", NS):
            # ふりがな（rPh）は除き、本文（t と r/t）だけを読む
            parts = [si.find("m:t", NS)] + [r.find("m:t", NS) for r in si.findall("m:r", NS)]
            ss.append("".join(t.text or "" for t in parts if t is not None))
    out = {}
    wb = ET.fromstring(z.read("xl/workbook.xml"))
    rels = ET.fromstring(z.read("xl/_rels/workbook.xml.rels"))
    rmap = {r.get("Id"): r.get("Target") for r in rels}
    for sh in wb.find("m:sheets", NS):
        rid = sh.get("{http://schemas.openxmlformats.org/officeDocument/2006/relationships}id")
        tgt = rmap[rid].lstrip("/")
        tgt = tgt if tgt.startswith("xl/") else "xl/" + tgt
        data = []
        for r in ET.fromstring(z.read(tgt)).iter("{%s}row" % NS["m"]):
            row = []
            for c in r.findall("m:c", NS):
                i = _col(c.get("r")); t = c.get("t"); v = c.find("m:v", NS)
                if t == "s" and v is not None: val = ss[int(v.text)]
                elif t == "inlineStr": val = "".join(x.text or "" for x in c.iter("{%s}t" % NS["m"]))
                else: val = v.text if v is not None else None
                while len(row) < i: row.append(None)
                row.append(val)
            data.append(row)
        out[sh.get("name")] = data
    return out

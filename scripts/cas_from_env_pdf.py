#!/usr/bin/env python3
"""環境省の「第一種／第二種指定化学物質リスト」の PDF から、台帳の「CAS の対応表」に取り込む CSV を、利用者が自分の手元で作る。

  python3 scripts/cas_from_env_pdf.py 01.pdf [02.pdf] > cas_map.csv
  （pdftotext が要る。Debian/Ubuntu なら poppler-utils）

PDF は利用者が環境省のページから取る:
  https://www.env.go.jp/chemi/prtr/archive/target_chemi/01.pdf（第一種）
  https://www.env.go.jp/chemi/prtr/archive/target_chemi/02.pdf（第二種）
できた CSV（CAS, 政令番号, メモ）は、台帳の「CAS の対応表」の画面に貼って取り込む。

注意（PDF の注記より）:
  - CAS 登録番号は参考として載っているもの。対象物質かどうかは物質名・別名で判断する。複数の CAS がある物質は載っていないことがある。
  - CAS 登録番号は Chemical Abstracts Service（CAS）の知的財産で、CAS の事前許可なく再配布することは禁じられている。
    このため Kurage PRTR・WDS 台帳は CAS の一覧を同梱していない。作った CSV は自社の台帳で使うだけにし、配らないこと。
"""
import re
import subprocess
import sys

CAS = re.compile(r"(\d{2,7}-\d{2}-\d)\s*$")


def cas_ok(c):
    d = c.replace("-", "")
    return sum(int(x) * (i + 1) for i, x in enumerate(reversed(d[:-1]))) % 10 == int(d[-1])


def main(paths):
    if not paths:
        print(__doc__, file=sys.stderr)
        return 1
    seen, n = set(), 0
    print("CAS,政令番号,メモ")
    for path in paths:
        txt = subprocess.run(["pdftotext", "-layout", path, "-"], capture_output=True, text=True, check=True).stdout
        kind = 2 if "第二種指定化学物質リスト" in txt else 1
        for line in txt.splitlines():
            m = re.match(r"^\s*(\d+)\s+(\d+)\s+\S", line)
            c = CAS.search(line)
            if not (m and c) or not cas_ok(c.group(1)):
                continue
            key = (c.group(1), kind)
            if key in seen:
                continue
            seen.add(key)
            print(f"{c.group(1)},{kind}-{int(m.group(2)):03d},環境省の指定化学物質リスト（参考・管理番号 {m.group(1)}）")
            n += 1
    print(f"{n} 件。CAS は参考です。対象かどうかは物質名・別名で確かめてください。CSV は配らないでください。", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))

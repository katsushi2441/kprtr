#!/usr/bin/env bash
# 配布用の zip を作る（設定の見本・説明書つき。合言葉・データ・デモの設定と見本は入れない）
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-prtr.zip; tmp=$(mktemp -d); d="$tmp/kurage-prtr"
mkdir -p "$d/docs" "$d/scripts"
cp public/kprtr.php public/kprtr_substances.php public/kprtr_seido.php public/kprtr_mcp.php public/kprtr_config.php.example public/kprtr-mascot.png public/.htaccess README.md LICENSE "$d/"
cp data/NOTICE.md "$d/NOTICE.md"
cp docs/01_setup.md docs/02_ai_mcp.md docs/03_seido.md "$d/docs/"
cp scripts/cas_from_env_pdf.py "$d/scripts/"
for f in kprtr.php kprtr_substances.php kprtr_seido.php kprtr_mcp.php; do php -l "$d/$f" >/dev/null; done
[ ! -e "$d/kprtr_config.php" ] && [ ! -e "$d/kprtr_data" ] && [ ! -e "$d/demo_seed" ] || { echo "設定かデータが混ざった。止める" >&2; exit 1; }
if grep -rlE '[0-9]{2,7}-[0-9]{2}-[0-9]' "$d/kprtr_substances.php" >/dev/null; then echo "一覧に CAS らしい番号がある。止める" >&2; exit 1; fi
rm -f "$out"; (cd "$tmp" && zip -qr - kurage-prtr) > "$out"; rm -rf "$tmp"
unzip -l "$out" | tail -3

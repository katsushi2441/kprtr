#!/usr/bin/env bash
# 手元で画面を試す: tests/serve_local.sh ポート [demo]
# outputs/local/ に public の写し（シンボリックリンク）と試験用の設定を置いて php -S で開く。データは outputs/local/kprtr_data（demo のときは outputs/local_demo/）
set -euo pipefail
cd "$(dirname "$0")/.."
port=${1:?ポート}; d=outputs/local${2:+_$2}; mkdir -p "$d"
for f in kprtr.php kprtr_substances.php kprtr_seido.php kprtr-mascot.png; do ln -sf "$PWD/public/$f" "$d/$f"; done
ln -sfn "$PWD/demo/demo_seed" "$d/demo_seed"
ln -sf "$PWD/demo/index.php" "$d/index.php"
[ -f outputs/kprtr-ogp.png ] && ln -sf "$PWD/outputs/kprtr-ogp.png" "$d/kprtr-ogp.png"
if [ "${2:-}" = demo ]; then
  printf "<?php\ndefine('KP_DEMO', true);\ndefine('KP_ORG_NAME', 'くらげ精密塗装（デモ・架空）');\n" > "$d/kprtr_config.php"
else
  printf "<?php\ndefine('KP_API_TOKEN', 'testtoken123');\ndefine('KP_PASS', 'localtest');\ndefine('KP_ORG_NAME', '試験工業株式会社');\n" > "$d/kprtr_config.php"
fi
exec php -d upload_max_filesize=20M -d post_max_size=40M -S 127.0.0.1:$port -t "$d"

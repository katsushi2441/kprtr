<?php
/** デモ（https://proto.exbridge.jp/kprtr/）の設定。訪問者ごとに別の見本データを作り、2日で消す。AI の合言葉は配置のときに足す。 */
define('KP_ORG_NAME', 'くらげ精密塗装（デモ・架空）');
define('KP_DEMO', true);
define('KP_MAX_MB', 5);
// デモの AI は gemma4（当社サーバーの共通の中継 :18343 経由）。デモで DeepSeek は使わない。
define('KP_AI_URL', 'http://exbridge.ddns.net:18343/v1/chat/completions');
define('KP_AI_MODEL', 'gemma4:12b-it-qat');

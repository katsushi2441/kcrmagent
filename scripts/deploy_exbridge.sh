#!/usr/bin/env bash
# 社内のアドレス帳・営業台帳の配置。https://exbridge.jp/kcrmagent/ （2026-12-15）
# 取引先の名前とメールアドレスが入るので、パスワード付き・検索に載せない。公開デモ（proto.exbridge.jp/kcrmagent・deploy_demo.sh）とは別物。
# パスワードと合言葉は kcrmagent/.env の KCA_XB_PASSWORD・KCA_XB_SYNC_TOKEN・KCA_XB_MCP_TOKEN（リポジトリに置かない）。
# exbridge.jp で PHP がファイル（SQLite）を書くので AddHandler application/x-httpd-php（CLAUDE.md の heteml の項）。
# データ（kca_data/kcrmagent.sqlite）は送らない・消さない。配置し直してもデータはそのまま。
set -euo pipefail
cd "$(dirname "$0")/.."
php scripts/check_kcrmagent.php >/dev/null || { echo "自己テスト失敗→配置中止" >&2; exit 1; }
set -a; . /home/kojima/work/aixec/.env; . ./.env; set +a
KEY=$(grep -m1 '^RELAY_CLIENT_KCRMAGENT=' /home/kojima/work/kaima/.env | cut -d= -f2)
for v in KCA_XB_PASSWORD KCA_XB_SYNC_TOKEN KCA_XB_MCP_TOKEN; do [ -n "${!v:-}" ] || { echo "$v が .env にない" >&2; exit 1; }; done
remote="/web/exbridge_jp/kcrmagent"
up() { curl --fail --silent --show-error --ftp-create-dirs -T "$1" \
  "ftp://${FTP_USER}:${FTP_PASS}@${FTP_HOST}${remote}/${2}"; echo "up: $2"; }
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
HASH=$(KCA_PW="$KCA_XB_PASSWORD" php -r 'echo password_hash(getenv("KCA_PW"), PASSWORD_DEFAULT);')
cat > "$tmp/kcrmagent_config.php" <<EOF
<?php
// exbridge.jp/kcrmagent/ の設定（scripts/deploy_exbridge.sh が作る。手で直さない）
define('KCA_TITLE',         '営業台帳・アドレス帳（エクスブリッジ）');
define('KCA_BRAND_COLOR',   '#1b6d8c');
define('KCA_PASSWORD',      '');
define('KCA_PASSWORD_HASH', '${HASH}');
define('KCA_API_TOKEN',     '');
define('KCA_MCP_TOKEN',     '${KCA_XB_MCP_TOKEN}');
define('KCA_API_BASE',      'http://exbridge.ddns.net:18343/v1');
define('KCA_API_KEY',       '${KEY}');
define('KCA_MODEL',         'gemma4:12b-it-qat');
define('KCA_STAGES',        '新規,提案中,受注,失注');
define('KCA_ACT_TYPES',     '訪問,電話,メール,オンライン,メモ');
define('KCA_KINDS',         '仕入先,取り扱いの相談,お客様,見込み先,士業,その他');
define('KCA_SYNC_TOKEN',    '${KCA_XB_SYNC_TOKEN}');
define('KCA_RATE_PER_HOUR', 30);
define('KCA_INPUT_MAX',     4000);
define('KCA_DEMO',          false);
EOF
cat > "$tmp/.htaccess" <<'EOF'
AddHandler application/x-httpd-php .php
DirectoryIndex index.php
Options -Indexes
<IfModule mod_headers.c>
Header set X-Robots-Tag "noindex, nofollow"
</IfModule>
EOF
up public/kcrmagent.php kcrmagent.php
up "$tmp/kcrmagent_config.php" kcrmagent_config.php
up demo/index.php index.php
up "$tmp/.htaccess" .htaccess
up public/kca_data/.htaccess kca_data/.htaccess
echo "published: https://exbridge.jp/kcrmagent/"

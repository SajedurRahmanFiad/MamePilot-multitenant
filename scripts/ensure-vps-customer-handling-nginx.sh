#!/usr/bin/env bash
set -euo pipefail

if [[ "$(id -u)" != 0 ]]; then
  echo 'Run this Nginx setup helper through the VPS root SSH account.' >&2
  exit 1
fi

site_link='/etc/nginx/sites-enabled/mamepilot'
snippet='/etc/nginx/snippets/mamepilot-customer-handling-api.conf'
if [[ ! -e "$site_link" ]]; then
  echo "MamePilot Nginx site is missing: $site_link" >&2
  exit 1
fi
site_config="$(readlink -f "$site_link")"
if [[ ! -f "$site_config" ]]; then
  echo "MamePilot Nginx configuration is missing: $site_config" >&2
  exit 1
fi

if grep -Eq 'location[[:space:]]+(\^~[[:space:]]+)?/customer-handling/api' "$site_config"; then
  nginx -t
  systemctl reload nginx
  echo 'Customer Handling API route is already configured in Nginx.'
  exit 0
fi

php_socket="$(find /run/php -maxdepth 1 -type s -name 'php*-fpm.sock' -print 2>/dev/null | sort -V | tail -n 1)"
if [[ -z "$php_socket" ]]; then
  echo 'No PHP-FPM socket was found under /run/php.' >&2
  exit 1
fi

install -d -m 0755 /etc/nginx/snippets
backup="${site_config}.before-customer-handling.$(date -u +%Y%m%dT%H%M%SZ)"
cp -a "$site_config" "$backup"
cat > "$snippet" <<EOF
location = /customer-handling/api {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/mamepilot/public/customer-handling/api/index.php;
    fastcgi_param SCRIPT_NAME /customer-handling/api/index.php;
    fastcgi_param DOCUMENT_ROOT /var/www/mamepilot/public;
    fastcgi_pass unix:$php_socket;
    fastcgi_read_timeout 180s;
}

location ^~ /customer-handling/api/ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/mamepilot/public/customer-handling/api/index.php;
    fastcgi_param SCRIPT_NAME /customer-handling/api/index.php;
    fastcgi_param DOCUMENT_ROOT /var/www/mamepilot/public;
    fastcgi_pass unix:$php_socket;
    fastcgi_read_timeout 180s;
}
EOF
chmod 0644 "$snippet"

python3 - "$site_config" "$snippet" <<'PY'
from pathlib import Path
import sys

site_path = Path(sys.argv[1])
snippet_path = Path(sys.argv[2])
text = site_path.read_text(encoding='utf-8')
include = f'    include {snippet_path};\n'
if include.strip() not in text:
    marker = '    location / {\n'
    index = text.find(marker)
    if index < 0:
        raise SystemExit('Could not find the MamePilot HTTPS static location in its Nginx server block.')
    text = text[:index] + include + text[index:]
    site_path.write_text(text, encoding='utf-8')
PY

if ! nginx -t; then
  cp -a "$backup" "$site_config"
  rm -f "$snippet"
  echo 'Nginx validation failed; restored the original MamePilot site configuration.' >&2
  exit 1
fi
systemctl reload nginx
echo "Customer Handling API route is enabled. Previous site configuration backup: $backup"

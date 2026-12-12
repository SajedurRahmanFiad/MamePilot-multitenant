#!/usr/bin/env bash
set -euo pipefail

if [[ "$(id -u)" != 0 ]]; then
  echo 'Run this PHP upload setup helper through the VPS root SSH account.' >&2
  exit 1
fi

php_ini="$(find /etc/php -path '*/fpm/php.ini' -type f -print 2>/dev/null | sort -V | tail -n 1)"
if [[ -z "$php_ini" ]]; then
  echo 'No PHP-FPM php.ini was found under /etc/php.' >&2
  exit 1
fi

php_version="$(basename "$(dirname "$(dirname "$php_ini")")")"
service_name="php${php_version}-fpm"
unit_files="$(systemctl list-unit-files --type=service --no-pager)"
if [[ "$unit_files" == *"${service_name}.service"* ]]; then
  :
else
  echo "PHP-FPM service was not found: $service_name" >&2
  exit 1
fi

python3 - "$php_ini" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding='utf-8')
settings = {
    'upload_max_filesize': '20M',
    'post_max_size': '64M',
    'memory_limit': '128M',
}

for key, value in settings.items():
    marker = f'{key} ='
    lines = text.splitlines()
    matches = [index for index, line in enumerate(lines) if line.strip().startswith(marker)]
    if matches:
        lines[matches[0]] = f'{key} = {value}'
    else:
        lines.append(f'{key} = {value}')
    text = '\n'.join(lines) + '\n'

path.write_text(text, encoding='utf-8')
PY

systemctl reload "$service_name"
echo "PHP-FPM upload limits are configured in $php_ini and $service_name was reloaded."

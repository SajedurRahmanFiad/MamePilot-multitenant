#!/usr/bin/env bash
set -euo pipefail

if [[ "$(id -u)" != 0 ]]; then
  echo 'Run this Playground worker setup helper through the VPS root SSH account.' >&2
  exit 1
fi

source_root='/var/www/mamepilot/source'
unit_source="$source_root/deploy/systemd/mamepilot-playground-worker.service"
unit_target='/etc/systemd/system/mamepilot-playground-worker.service'
regular_unit_source="$source_root/deploy/systemd/mamepilot-regular-worker.service"
regular_unit_target='/etc/systemd/system/mamepilot-regular-worker.service'

if [[ ! -s "$source_root/.env" ]]; then
  echo "Private application environment is missing: $source_root/.env" >&2
  exit 1
fi
if [[ ! -s "$source_root/customer-handling-system/backend/playground-worker-supervisor.php" ]]; then
  echo 'Playground worker supervisor is missing from the deployed source.' >&2
  exit 1
fi
if [[ ! -s "$source_root/customer-handling-system/backend/regular-worker-supervisor.php" || ! -s "$regular_unit_source" ]]; then
  echo 'Regular inbox worker supervisor or systemd unit is missing from the deployed source.' >&2
  exit 1
fi
if ! id fiad >/dev/null 2>&1 || ! getent group www-data >/dev/null 2>&1; then
  echo 'Expected fiad deployment user and www-data group were not found.' >&2
  exit 1
fi

install -o root -g root -m 0644 "$unit_source" "$unit_target"
install -o root -g root -m 0644 "$regular_unit_source" "$regular_unit_target"
systemd-analyze verify "$unit_target"
systemd-analyze verify "$regular_unit_target"
systemctl daemon-reload
systemctl enable --now mamepilot-playground-worker.service
systemctl restart mamepilot-playground-worker.service
systemctl enable --now mamepilot-regular-worker.service
systemctl restart mamepilot-regular-worker.service
systemctl --no-pager --full status mamepilot-playground-worker.service
systemctl --no-pager --full status mamepilot-regular-worker.service

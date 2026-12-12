#!/usr/bin/env bash
set -euo pipefail

if [[ "$(id -u)" != 0 ]]; then
  echo 'Run this upload storage setup helper through the VPS root SSH account.' >&2
  exit 1
fi

storage_root='/var/www/mamepilot/source/customer-handling-system/backend/storage'
install -d -o fiad -g www-data -m 2775 "$storage_root"
install -d -o fiad -g www-data -m 2775 "$storage_root/uploads"
echo "Customer Handling upload storage is ready at $storage_root/uploads."

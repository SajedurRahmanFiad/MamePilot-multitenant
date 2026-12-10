#!/usr/bin/env bash
set -euo pipefail

deployment_user="${1:-fiad}"
if [[ "$(id -u)" != 0 ]]; then
  echo 'Run this provisioning helper through the VPS root SSH account.' >&2
  exit 1
fi
if ! id "$deployment_user" >/dev/null 2>&1; then
  echo "Deployment account $deployment_user does not exist on this VPS." >&2
  exit 1
fi

install_docker_repository() {
  if [[ ! -r /etc/os-release ]]; then
    echo 'Cannot identify the VPS Linux distribution.' >&2
    exit 1
  fi
  . /etc/os-release
  if [[ "${ID:-}" != ubuntu ]]; then
    echo "Automatic Docker installation supports Ubuntu; this host reports ${ID:-unknown}." >&2
    exit 1
  fi
  local codename="${UBUNTU_CODENAME:-${VERSION_CODENAME:-}}"
  if [[ -z "$codename" ]]; then
    echo 'Ubuntu release codename is unavailable.' >&2
    exit 1
  fi

  apt-get update
  DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
  chmod a+r /etc/apt/keyrings/docker.asc
  cat > /etc/apt/sources.list.d/docker.sources <<EOF
Types: deb
URIs: https://download.docker.com/linux/ubuntu
Suites: $codename
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
EOF
  apt-get update
}

if ! command -v docker >/dev/null 2>&1; then
  install_docker_repository
  DEBIAN_FRONTEND=noninteractive apt-get install -y \
    docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
elif ! docker compose version >/dev/null 2>&1; then
  install_docker_repository
  DEBIAN_FRONTEND=noninteractive apt-get install -y docker-compose-plugin
fi

if ! getent group docker >/dev/null; then
  groupadd --system docker
fi
usermod -aG docker "$deployment_user"
systemctl enable --now docker
docker compose version >/dev/null
docker info --format '{{.ServerVersion}}' >/dev/null
printf 'Docker Engine and Compose are ready for %s.\n' "$deployment_user"

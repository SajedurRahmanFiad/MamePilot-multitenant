#!/usr/bin/env bash
set -euo pipefail

source_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$source_root"

if [[ ! -s .env ]]; then
  echo "Missing private .env in $source_root." >&2
  exit 1
fi
if ! command -v docker >/dev/null 2>&1 || ! docker compose version >/dev/null 2>&1; then
  echo 'Docker Engine and Compose are not provisioned; run scripts/provision-vps-docker.sh as root.' >&2
  exit 1
fi

python3 - <<'PY'
from pathlib import Path
import re
import secrets

env_path = Path('.env')
managed = {
    'VECTOR_DB_URL', 'VECTOR_DB_API_KEY', 'VECTOR_DB_PORT',
    'VECTOR_EMBEDDING_URL', 'VECTOR_EMBEDDING_TOKEN', 'VECTOR_EMBEDDING_PORT',
    'VECTOR_EMBEDDING_MODEL',
}
values = {}
preserved = []
for line in env_path.read_text(encoding='utf-8').splitlines():
    match = re.match(r'^\s*([A-Z_]+)\s*=(.*)$', line)
    if match and match.group(1) in managed:
        value = match.group(2).strip()
        if value:
            values[match.group(1)] = value
    else:
        preserved.append(line)

values.setdefault('VECTOR_DB_PORT', '6333')
values.setdefault('VECTOR_EMBEDDING_PORT', '8081')
values.setdefault('VECTOR_DB_URL', f"http://127.0.0.1:{values['VECTOR_DB_PORT']}")
values.setdefault('VECTOR_EMBEDDING_URL', f"http://127.0.0.1:{values['VECTOR_EMBEDDING_PORT']}")
values.setdefault('VECTOR_EMBEDDING_MODEL', 'sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2')
values.setdefault('VECTOR_DB_API_KEY', secrets.token_hex(32))
values.setdefault('VECTOR_EMBEDDING_TOKEN', secrets.token_hex(32))

expected = {
    'VECTOR_DB_URL': f"http://127.0.0.1:{values['VECTOR_DB_PORT']}",
    'VECTOR_EMBEDDING_URL': f"http://127.0.0.1:{values['VECTOR_EMBEDDING_PORT']}",
}
for key, value in expected.items():
    if values[key] != value:
        raise SystemExit(f'{key} must point to the matching loopback service endpoint.')
for key in ('VECTOR_DB_API_KEY', 'VECTOR_EMBEDDING_TOKEN'):
    if not values[key] or not re.fullmatch(r'[A-Fa-f0-9]{64}', values[key]):
        raise SystemExit(f'{key} must contain a 32-byte hexadecimal secret.')

env_path.write_text('\n'.join(preserved).rstrip() + '\n' + '\n'.join(f'{key}={values[key]}' for key in sorted(managed)) + '\n', encoding='utf-8')
print('Private vector configuration is ready; secret values are hidden.')
PY

docker compose --env-file .env config --quiet
docker compose --env-file .env up -d --build vector-db vector-embeddings

ready=0
for _ in $(seq 1 120); do
  if curl -fsS --max-time 5 http://127.0.0.1:6333/healthz >/dev/null 2>&1 \
    && curl -fsS --max-time 5 http://127.0.0.1:8081/health >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 2
done
if [[ "$ready" != 1 ]]; then
  docker compose --env-file .env ps
  echo 'Playground vector services did not become healthy within four minutes.' >&2
  exit 1
fi

test "$(docker compose port vector-db 6333)" = '127.0.0.1:6333'
test "$(docker compose port vector-embeddings 8081)" = '127.0.0.1:8081'
python3 - <<'PY'
from pathlib import Path
import json
import urllib.request

settings = {}
for line in Path('.env').read_text(encoding='utf-8').splitlines():
    if '=' in line and not line.lstrip().startswith('#'):
        key, value = line.split('=', 1)
        settings[key.strip()] = value.strip()

request = urllib.request.Request(
    settings['VECTOR_DB_URL'].rstrip('/') + '/collections',
    headers={'api-key': settings['VECTOR_DB_API_KEY']},
)
with urllib.request.urlopen(request, timeout=10) as response:
    result = json.loads(response.read())
    if response.status != 200 or not isinstance(result.get('result', {}).get('collections'), list):
        raise SystemExit('Qdrant API-key check failed.')

request = urllib.request.Request(
    settings['VECTOR_EMBEDDING_URL'].rstrip('/') + '/embed',
    data=json.dumps({'texts': ['MamePilot vector service readiness check']}).encode(),
    headers={
        'Content-Type': 'application/json',
        'Authorization': 'Bearer ' + settings['VECTOR_EMBEDDING_TOKEN'],
    },
)
with urllib.request.urlopen(request, timeout=30) as response:
    result = json.loads(response.read())
    vectors = result.get('vectors')
    if response.status != 200 or not isinstance(vectors, list) or len(vectors) != 1 or len(vectors[0]) != 384:
        raise SystemExit('Embedding token or vector format check failed.')
print('Qdrant authentication and embedding service checks passed.')
PY

docker compose --env-file .env ps --status running vector-db vector-embeddings
echo 'Playground vector services are healthy and bound to localhost.'

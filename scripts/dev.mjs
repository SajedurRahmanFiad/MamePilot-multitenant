import { spawn, spawnSync } from 'node:child_process';
import { existsSync, readFileSync, watch, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { delimiter, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const tenantHost = process.env.MAMEPILOT_TENANT_HOST || 'cymbah.localhost';
const dockerCommand = process.env.DOCKER_COMMAND || (process.platform === 'win32'
  ? resolve(process.env.ProgramFiles || 'C:\\Program Files', 'Docker', 'Docker', 'resources', 'bin', 'docker.exe')
  : 'docker');
const dockerDesktopCommand = process.platform === 'win32'
  ? [
      resolve(process.env.ProgramFiles || 'C:\\Program Files', 'Docker', 'Docker', 'Docker Desktop.exe'),
      resolve(process.env.LOCALAPPDATA || '', 'Programs', 'DockerDesktop', 'Docker Desktop.exe'),
    ].find(existsSync)
  : null;
const vectorServiceEnv = {
  ...process.env,
  PATH: [dirname(dockerCommand), process.env.PATH].filter(Boolean).join(delimiter),
};

function ensureLocalVectorConfig() {
  const envPath = resolve(root, '.env');
  if (!existsSync(envPath)) throw new Error('Local .env is missing. Create it from .env.example once, then vector credentials are generated automatically.');

  const original = readFileSync(envPath, 'utf8');
  const newline = original.includes('\r\n') ? '\r\n' : '\n';
  const keys = [
    'VECTOR_DB_URL', 'VECTOR_DB_API_KEY', 'VECTOR_DB_PORT',
    'VECTOR_EMBEDDING_URL', 'VECTOR_EMBEDDING_TOKEN', 'VECTOR_EMBEDDING_PORT',
    'VECTOR_EMBEDDING_MODEL',
  ];
  const settings = {};
  const preserved = [];
  for (const line of original.split(/\r?\n/)) {
    const match = line.match(/^\s*([A-Z_]+)\s*=(.*)$/);
    if (match && keys.includes(match[1])) {
      if (match[2].trim()) settings[match[1]] = match[2].trim();
    } else {
      preserved.push(line);
    }
  }

  settings.VECTOR_DB_PORT ||= '6333';
  settings.VECTOR_EMBEDDING_PORT ||= '8081';
  settings.VECTOR_DB_URL ||= `http://127.0.0.1:${settings.VECTOR_DB_PORT}`;
  settings.VECTOR_EMBEDDING_URL ||= `http://127.0.0.1:${settings.VECTOR_EMBEDDING_PORT}`;
  settings.VECTOR_EMBEDDING_MODEL ||= 'sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2';
  settings.VECTOR_DB_API_KEY ||= randomBytes(32).toString('hex');
  settings.VECTOR_EMBEDDING_TOKEN ||= randomBytes(32).toString('hex');

  for (const [key, expected] of [
    ['VECTOR_DB_URL', `http://127.0.0.1:${settings.VECTOR_DB_PORT}`],
    ['VECTOR_EMBEDDING_URL', `http://127.0.0.1:${settings.VECTOR_EMBEDDING_PORT}`],
  ]) {
    if (settings[key] !== expected) throw new Error(`${key} must point to its local 127.0.0.1 service.`);
  }

  const next = [...preserved, ...keys.map((key) => `${key}=${settings[key]}`)].join(newline).replace(new RegExp(`${newline}+$`), '') + newline;
  if (next !== original) writeFileSync(envPath, next, 'utf8');
  return settings;
}

async function ensureVectorServices() {
  const vectorSettings = ensureLocalVectorConfig();
  const engineDeadline = Date.now() + 2 * 60 * 1000;
  let desktopStarted = false;
  while (Date.now() < engineDeadline) {
    const engine = spawnSync(dockerCommand, ['info', '--format', '{{.ServerVersion}}'], {
      cwd: root,
      env: vectorServiceEnv,
      stdio: 'ignore',
      timeout: 5000,
    });
    if (engine.status === 0) break;
    if (!desktopStarted && dockerDesktopCommand) {
      console.log('Starting Docker Desktop for local Playground services.');
      const desktop = spawn(dockerDesktopCommand, [], { detached: true, stdio: 'ignore', windowsHide: true });
      desktop.once('error', (error) => console.warn(`Could not start Docker Desktop automatically: ${error.message}`));
      desktop.unref();
      desktopStarted = true;
    }
    await new Promise((resolve) => setTimeout(resolve, 2000));
  }
  const engine = spawnSync(dockerCommand, ['info', '--format', '{{.ServerVersion}}'], {
    cwd: root,
    env: vectorServiceEnv,
    stdio: 'ignore',
    timeout: 5000,
  });
  if (engine.status !== 0) throw new Error('Docker Engine is not responding. Start Docker Desktop and try again.');

  const config = spawnSync(dockerCommand, ['compose', '--env-file', '.env', 'config', '--quiet'], {
    cwd: root,
    env: vectorServiceEnv,
    stdio: 'inherit',
  });
  if (config.error) throw new Error(`Docker is required for local Playground vector services: ${config.error.message}`);
  if (config.status !== 0) throw new Error('Docker Compose could not validate the local vector service configuration. Check the vector entries in .env.');

  const started = spawnSync(dockerCommand, ['compose', '--env-file', '.env', 'up', '-d', '--build', 'vector-db', 'vector-embeddings'], {
    cwd: root,
    env: vectorServiceEnv,
    stdio: 'inherit',
  });
  if (started.error) throw new Error(`Could not start local Playground vector services: ${started.error.message}`);
  if (started.status !== 0) throw new Error('Docker Compose could not start the local Playground vector services.');

  console.log('Waiting for local Playground vector services to become healthy.');
  const deadline = Date.now() + 4 * 60 * 1000;
  while (Date.now() < deadline) {
    try {
      const [qdrant, embeddings] = await Promise.all([
        fetch(`${vectorSettings.VECTOR_DB_URL}/healthz`, { signal: AbortSignal.timeout(5000) }),
        fetch(`${vectorSettings.VECTOR_EMBEDDING_URL}/health`, { signal: AbortSignal.timeout(5000) }),
      ]);
      if (qdrant.ok && embeddings.ok) {
        console.log('Local Playground vector services are healthy.');
        return;
      }
    } catch { /* First startup may still be downloading and loading the embedding model. */ }
    await new Promise((resolve) => setTimeout(resolve, 2000));
  }
  throw new Error('Local Playground vector services did not become healthy within four minutes.');
}

try {
  await ensureVectorServices();
} catch (error) {
  console.error(`Local vector service startup failed: ${error instanceof Error ? error.message : String(error)}`);
  process.exit(1);
}

const servers = [
  {
    name: 'MamePilot',
    cwd: root,
    script: resolve(root, 'node_modules/vite/bin/vite.js'),
    args: process.argv.slice(2),
  },
  {
    name: 'Customer handling API',
    cwd: root,
    script: process.env.PHP_EXECUTABLE || 'php',
    args: ['-S', '127.0.0.1:8000', 'customer-handling-system/backend/public/index.php'],
    executable: true,
  },
  {
    name: 'Customer handling Playground worker',
    cwd: root,
    script: process.env.PHP_EXECUTABLE || 'php',
    args: [
      'customer-handling-system/backend/worker.php',
      `--tenant-host=${tenantHost}`,
      '--playground',
      '--daemon',
    ],
    executable: true,
  },
];

const children = new Set();
const watchers = [];
let stopping = false;
let playgroundWorker = null;
let restartingPlaygroundWorker = false;
let workerRestartTimer = null;

function startServer(server) {
  const command = server.executable ? server.script : process.execPath;
  const args = server.executable ? server.args : [server.script, ...server.args];
  if (server.name === 'Customer handling Playground worker') {
    console.log(`Starting local Playground worker for ${tenantHost}.`);
  }
  const child = spawn(command, args, {
    cwd: server.cwd,
    env: process.env,
    stdio: 'inherit',
  });
  children.add(child);
  if (server.name === 'Customer handling Playground worker') playgroundWorker = child;
  child.once('error', (error) => {
    console.error(`${server.name} dev server failed to start: ${error.message}`);
    stop(1);
  });
  child.once('exit', (code) => {
    children.delete(child);
    if (server.name === 'Customer handling Playground worker' && restartingPlaygroundWorker && !stopping) {
      restartingPlaygroundWorker = false;
      startServer(server);
      return;
    }
    if (!stopping) {
      console.error(`${server.name} dev server exited${code === null ? '' : ` with code ${code}`}.`);
      stop(code ?? 1);
    }
  });
}

function stop(exitCode = 0) {
  if (stopping) return;
  stopping = true;
  if (workerRestartTimer) clearTimeout(workerRestartTimer);
  for (const watcher of watchers) watcher.close();
  for (const child of children) {
    if (child.exitCode === null && !child.killed) child.kill();
  }
  process.exitCode = exitCode;
}

function restartPlaygroundWorker() {
  if (stopping || restartingPlaygroundWorker || !playgroundWorker || playgroundWorker.exitCode !== null || playgroundWorker.killed) return;
  restartingPlaygroundWorker = true;
  playgroundWorker.kill();
}

function scheduleWorkerRestart() {
  if (workerRestartTimer) clearTimeout(workerRestartTimer);
  workerRestartTimer = setTimeout(() => {
    workerRestartTimer = null;
    console.log('Customer Handling backend changed; restarting the Playground worker.');
    restartPlaygroundWorker();
  }, 250);
}

for (const backendRoot of [
  resolve(root, 'backend'),
  resolve(root, 'customer-handling-system/backend'),
]) {
  try {
    const watcher = watch(backendRoot, { recursive: true }, (_eventType, filename) => {
      const changedFile = filename?.toString() ?? '';
      if (changedFile && !changedFile.toLowerCase().endsWith('.php')) return;
      scheduleWorkerRestart();
    });
    watchers.push(watcher);
  } catch (error) {
    console.warn(`Could not watch ${backendRoot} for Playground worker reloads: ${error.message}`);
  }
}

for (const server of servers) startServer(server);

process.once('SIGINT', () => stop(0));
process.once('SIGTERM', () => stop(0));

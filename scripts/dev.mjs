import { spawn } from 'node:child_process';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { findPhpExecutable } from './php.mjs';

const root = resolve(fileURLToPath(new URL('..', import.meta.url)));
const children = [];
let stopping = false;

function stopChildren(signal = 'SIGTERM') {
  if (stopping) return;
  stopping = true;
  for (const child of children) {
    if (child.exitCode === null && !child.killed) child.kill(signal);
  }
}

function start(label, command, args) {
  const child = spawn(command, args, {
    cwd: root,
    stdio: 'inherit',
    windowsHide: true,
  });
  children.push(child);
  child.on('error', (error) => {
    console.error(`[${label}] Could not start ${command}: ${error.message}`);
    if (label === 'api' && error.code === 'ENOENT') {
      console.error('[api] Install PHP and ensure php.exe is available in PATH.');
    }
    stopChildren();
    process.exitCode = 1;
  });
  child.on('exit', (code, signal) => {
    if (stopping) return;
    if (code !== 0) {
      console.error(`[${label}] exited ${signal ? `from ${signal}` : `with code ${code}`}. Stopping the other dev server.`);
      process.exitCode = code ?? 1;
      stopChildren();
    }
  });
}

process.on('SIGINT', () => stopChildren('SIGINT'));
process.on('SIGTERM', () => stopChildren('SIGTERM'));

console.log('Starting PHP API at http://127.0.0.1:8000 and Vite at http://localhost:3000');
let phpExecutable;
try {
  phpExecutable = findPhpExecutable();
} catch (error) {
  console.error(`[api] ${error.message}`);
  process.exit(1);
}
start('api', phpExecutable, ['-S', '127.0.0.1:8000', 'php/router.php']);
start('web', process.execPath, ['node_modules/vite/bin/vite.js', '--port=3000', '--host=0.0.0.0']);

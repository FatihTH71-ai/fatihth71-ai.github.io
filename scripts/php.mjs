import { existsSync, readdirSync } from 'node:fs';
import { delimiter, join, resolve } from 'node:path';
import { spawn } from 'node:child_process';
import { pathToFileURL } from 'node:url';

export function findPhpExecutable() {
  const executableName = process.platform === 'win32' ? 'php.exe' : 'php';
  const candidates = [];

  if (process.env.PHP_BINARY) candidates.push(process.env.PHP_BINARY);
  for (const directory of (process.env.PATH ?? '').split(delimiter)) {
    if (directory) candidates.push(join(directory, executableName));
  }

  if (process.platform === 'win32' && process.env.LOCALAPPDATA) {
    const wingetPackages = join(process.env.LOCALAPPDATA, 'Microsoft', 'WinGet', 'Packages');
    try {
      for (const packageName of readdirSync(wingetPackages)) {
        if (packageName.startsWith('PHP.PHP.8')) {
          candidates.push(join(wingetPackages, packageName, executableName));
        }
      }
    } catch {
      // Winget may not be installed; PATH and PHP_BINARY are still checked.
    }
  }

  const executable = candidates.find((candidate) => existsSync(candidate));
  if (!executable) {
    throw new Error('PHP CLI was not found. Add php.exe to PATH, set PHP_BINARY, or install PHP.');
  }
  return executable;
}

function runPhp(args) {
  let executable;
  try {
    executable = findPhpExecutable();
  } catch (error) {
    console.error(error.message);
    process.exit(1);
  }

  const child = spawn(executable, args, { stdio: 'inherit', windowsHide: true });
  for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => child.kill(signal));
  }
  child.on('error', (error) => {
    console.error(`Could not start PHP: ${error.message}`);
    process.exitCode = 1;
  });
  child.on('exit', (code, signal) => {
    process.exitCode = code ?? (signal ? 1 : 0);
  });
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  runPhp(process.argv.slice(2));
}

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, existsSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { createServer as createTcpServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import WebSocket from 'ws';

const realtimeDir = fileURLToPath(new URL('.', import.meta.url));
const allowedIp = '192.0.2.10';
const sessionCookie = 'laravel_session=placeholder-session';
const xsrfCookie = 'XSRF-TOKEN=placeholder-token';

function listen(server) {
    return new Promise((resolve) => {
        server.listen(0, '127.0.0.1', () => resolve(server.address().port));
    });
}

function delay(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function startAuthStub() {
    let ipsSeen = 0;
    const ipsWaiters = [];
    const server = createServer((req, res) => {
        const cookie = req.headers.cookie || '';
        const xsrf = req.headers['x-xsrf-token'] || '';
        const signedIn = cookie.includes('laravel_session=') && xsrf.length > 0;

        if (req.method === 'POST' && req.url === '/terminal/auth') {
            const status = signedIn ? 200 : 401;
            res.writeHead(status, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ authenticated: signedIn }));
            return;
        }

        if (req.method === 'POST' && req.url === '/terminal/auth/ips') {
            if (!signedIn) {
                res.writeHead(401, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ ipAddresses: [] }));
                return;
            }

            res.writeHead(200, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ ipAddresses: [allowedIp] }));
            ipsSeen += 1;
            ipsWaiters.splice(0).forEach((resolve) => resolve());
            return;
        }

        res.writeHead(404);
        res.end();
    });

    return {
        server,
        ready: listen(server),
        untilIps(count) {
            const ready = () => ipsSeen >= count;
            if (ready()) {
                return Promise.resolve();
            }

            return new Promise((resolve) => {
                const check = () => {
                    if (ready()) {
                        resolve();
                    } else {
                        ipsWaiters.push(check);
                    }
                };
                ipsWaiters.push(check);
            });
        },
    };
}

function startTerminalServer(stubPort) {
    const child = spawn(process.execPath, [
        '--import',
        './test/register-auth-redirect.mjs',
        'terminal-server.js',
    ], {
        cwd: realtimeDir,
        env: {
            ...process.env,
            APP_NAME: 'laravel',
            TERMINAL_AUTH_STUB_PORT: String(stubPort),
        },
        stdio: ['ignore', 'pipe', 'pipe'],
    });

    let output = '';
    child.stdout.on('data', (chunk) => {
        output += chunk.toString();
    });
    child.stderr.on('data', (chunk) => {
        output += chunk.toString();
    });

    const ready = new Promise((resolve, reject) => {
        const timeout = setTimeout(() => {
            reject(new Error(`terminal server did not listen on 6002\n${output}`));
        }, 8000);
        const poll = setInterval(() => {
            fetch('http://127.0.0.1:6002/ready').then((response) => {
                if (response.ok) {
                    clearTimeout(timeout);
                    clearInterval(poll);
                    resolve();
                }
            }).catch(() => {});
        }, 50);
        child.once('exit', (code) => {
            clearTimeout(timeout);
            clearInterval(poll);
            reject(new Error(`terminal server exited ${code}\n${output}`));
        });
    });

    return {
        child,
        ready,
        output: () => output,
        stop() {
            child.kill('SIGKILL');
        },
    };
}

function sshCommand(options) {
    return [
        'ssh',
        ...options,
        `root@${allowedIp}`,
        "'bash -se'",
        '<<',
        '\\EOF',
        'EOF',
    ].join(' ');
}

function openTerminal() {
    return new Promise((resolve) => {
        const messages = [];
        let upgradeStatus = null;
        let opened = false;
        const ws = new WebSocket('ws://127.0.0.1:6002/terminal/ws', {
            headers: {
                Cookie: `${xsrfCookie}; ${sessionCookie}`,
            },
        });

        const result = {
            messages,
            get upgradeStatus() {
                return upgradeStatus;
            },
            get opened() {
                return opened;
            },
            send(command) {
                ws.send(JSON.stringify({ command: [command] }));
            },
            close() {
                ws.close();
            },
        };

        ws.on('unexpected-response', (_request, response) => {
            upgradeStatus = response.statusCode;
            resolve(result);
        });
        ws.on('message', (data) => {
            messages.push(data.toString());
        });
        ws.on('open', () => {
            opened = true;
            resolve(result);
        });
        ws.on('error', () => resolve(result));
    });
}

async function sendWhenReady(auth, ipsCount, options) {
    const client = await openTerminal();
    assert.equal(
        client.opened,
        true,
        `session was rejected before the command could be tested (${client.upgradeStatus})`,
    );
    await auth.untilIps(ipsCount);
    await delay(100);
    client.send(sshCommand(options));
    await delay(1500);
    client.close();

    return client;
}

test('client SSH options are not executed for an allowlisted server', async () => {
    const work = mkdtempSync(join(tmpdir(), 'coolify-terminal-'));
    const proxyMarker = join(work, 'proxy-command');
    const jumpHits = [];
    const jumpServer = createTcpServer((socket) => {
        jumpHits.push(socket.remoteAddress);
        socket.destroy();
    });
    const auth = startAuthStub();
    let terminal;
    const failures = [];

    try {
        const [stubPort, jumpPort] = await Promise.all([
            auth.ready,
            listen(jumpServer),
        ]);
        terminal = startTerminalServer(stubPort);
        await terminal.ready;

        try {
            await sendWhenReady(auth, 1, [
                '-o',
                `ProxyCommand=tee</etc/hostname>${proxyMarker}`,
                '-o',
                'BatchMode=yes',
                '-o',
                'StrictHostKeyChecking=no',
                '-o',
                'UserKnownHostsFile=/dev/null',
                '-o',
                'ConnectTimeout=1',
            ]);
            assert.equal(existsSync(proxyMarker), false, 'ProxyCommand ran in the terminal process');
        } catch (error) {
            failures.push(error.message);
        }

        try {
            await sendWhenReady(auth, 2, [
                '-o',
                `ProxyJump=127.0.0.1:${jumpPort}`,
                '-o',
                'BatchMode=yes',
                '-o',
                'StrictHostKeyChecking=no',
                '-o',
                'UserKnownHostsFile=/dev/null',
                '-o',
                'ConnectTimeout=2',
            ]);
            assert.equal(jumpHits.length, 0, 'ProxyJump connected to a client-chosen host');
        } catch (error) {
            failures.push(error.message);
        }

        const configMarker = 'echo-local-command-marker';
        const controlMarker = 'coolify-controlpath-marker';
        try {
            const config = await sendWhenReady(auth, 3, [
                '-G',
                '-o',
                `LocalCommand=${configMarker}`,
                '-o',
                'PermitLocalCommand=yes',
                '-o',
                `ControlPath=${controlMarker}`,
            ]);
            const leaked = config.messages.join('\n')
                .split('\n')
                .filter((line) => line.includes(configMarker) || line.includes(controlMarker));
            assert.equal(
                leaked.length,
                0,
                `OpenSSH accepted client LocalCommand and ControlPath options:\n${leaked.join('\n')}`,
            );
        } catch (error) {
            failures.push(error.message);
        }

        assert.equal(failures.length, 0, failures.join('\n\n'));
    } finally {
        terminal?.stop();
        auth.server.close();
        jumpServer.close();
        rmSync(work, { recursive: true, force: true });
        await delay(200);
    }
});

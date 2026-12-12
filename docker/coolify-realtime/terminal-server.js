import { WebSocketServer } from 'ws';
import http from 'http';
import pty from 'node-pty';
import axios from 'axios';
import cookie from 'cookie';
import 'dotenv/config';

const userSessions = new Map();

const server = http.createServer((req, res) => {
    if (req.url === '/ready') {
        res.writeHead(200, { 'Content-Type': 'text/plain' });
        res.end('OK');
    } else {
        res.writeHead(404, { 'Content-Type': 'text/plain' });
        res.end('Not Found');
    }
});

const getSessionCookie = (req) => {
    const cookies = cookie.parse(req.headers.cookie || '');
    const xsrfToken = cookies['XSRF-TOKEN'];
    const appName = process.env.APP_NAME || 'laravel';
    const sessionCookieName = `${appName.replace(/[^a-zA-Z0-9]/g, '_').toLowerCase()}_session`;
    return {
        sessionCookieName,
        xsrfToken: xsrfToken,
        laravelSession: cookies[sessionCookieName]
    }
}

const verifyClient = async (info, callback) => {
    const { xsrfToken, laravelSession, sessionCookieName } = getSessionCookie(info.req);

    // Verify presence of required tokens
    if (!laravelSession || !xsrfToken) {
        return callback(false, 401, 'Unauthorized: Missing required tokens');
    }

    try {
        // Authenticate with Laravel backend
        const response = await axios.post(`http://coolify:8080/terminal/auth`, null, {
            headers: {
                'Cookie': `${sessionCookieName}=${laravelSession}`,
                'X-XSRF-TOKEN': xsrfToken
            },
        });

        if (response.status === 200) {
            // Authentication successful
            callback(true);
        } else {
            callback(false, 401, 'Unauthorized: Invalid credentials');
        }
    } catch (error) {
        console.error('Authentication error:', error.message);
        callback(false, 500, 'Internal Server Error');
    }
};


const wss = new WebSocketServer({ server, path: '/terminal/ws', verifyClient: verifyClient });

wss.on('connection', async (ws, req) => {
    const userId = generateUserId();
    const userSession = { ws, userId, ptyProcess: null, isActive: false, authorizedServers: [] };
    const { xsrfToken, laravelSession, sessionCookieName } = getSessionCookie(req);

    // Verify presence of required tokens
    if (!laravelSession || !xsrfToken) {
        ws.close(401, 'Unauthorized: Missing required tokens');
        return;
    }
    try {
        const response = await axios.post(`http://coolify:8080/terminal/auth/ips`, null, {
            headers: {
                'Cookie': `${sessionCookieName}=${laravelSession}`,
                'X-XSRF-TOKEN': xsrfToken
            },
        });
        userSession.authorizedServers = sanitizeAuthorizedServers(response.data?.servers);
    } catch (error) {
        console.error('Authorization error:', error.message);
        ws.close(1008, 'Unauthorized');
        return;
    }
    userSessions.set(userId, userSession);

    ws.on('message', (message) => {
        handleMessage(userSession, message);

    });
    ws.on('error', (err) => handleError(err, userId));
    ws.on('close', () => handleClose(userId));

});

const messageHandlers = {
    message: (session, data) => session.ptyProcess.write(data),
    resize: (session, { cols, rows }) => {
        cols = cols > 0 ? cols : 80;
        rows = rows > 0 ? rows : 30;
        session.ptyProcess.resize(cols, rows)
    },
    pause: (session) => session.ptyProcess.pause(),
    resume: (session) => session.ptyProcess.resume(),
    checkActive: (session, data) => {
        if (data === 'force' && session.isActive) {
            killPtyProcess(session.userId);
        } else {
            session.ws.send(session.isActive);
        }
    },
    command: (session, data) => handleCommand(session.ws, data, session.userId)
};

function handleMessage(userSession, message) {
    const parsed = parseMessage(message);
    if (!parsed) return;

    Object.entries(parsed).forEach(([key, value]) => {
        const handler = messageHandlers[key];
        if (handler && (userSession.isActive || key === 'checkActive' || key === 'command')) {
            handler(userSession, value);
        }
    });
}

function parseMessage(message) {
    try {
        return JSON.parse(message);
    } catch (e) {
        console.error('Failed to parse message:', e);
        return null;
    }
}

async function handleCommand(ws, command, userId) {
    const userSession = userSessions.get(userId);
    if (userSession && userSession.isActive) {
        const result = await killPtyProcess(userId);
        if (!result) {
            // if terminal is still active, even after we tried to kill it, dont continue and show error
            ws.send('unprocessable');
            return;
        }
    }

    const commandString = command[0].split('\n').join(' ');
    const timeout = extractTimeout(commandString);
    const clientArgs = extractSshArgs(commandString);
    const hereDocContent = extractHereDocContent(commandString);

    const destination = extractDestination(clientArgs);
    if (!destination) {
        ws.send('Invalid SSH command: No target host found');
        return;
    }

    // Client-supplied ssh options are never forwarded; only the destination is used to
    // select one of the servers the backend authorized for this session.
    const targetServer = findAuthorizedServer(userSession.authorizedServers, destination);
    if (!targetServer) {
        ws.send('Unauthorized: Target host not in authorized list');
        return;
    }
    const sshArgs = buildSshArgs(targetServer);

    const options = {
        name: 'xterm-color',
        cols: 80,
        rows: 30,
        cwd: process.env.HOME,
        env: {},
    };

    // NOTE: - Initiates a process within the Terminal container
    //         Establishes an SSH connection to root@coolify with RequestTTY enabled
    //         Executes the 'docker exec' command to connect to a specific container
    const ptyProcess = pty.spawn('ssh', sshArgs.concat([hereDocContent]), options);

    userSession.ptyProcess = ptyProcess;
    userSession.isActive = true;

    ws.send('pty-ready');

    ptyProcess.onData((data) => {
        ws.send(data);
    });

    // when parent closes
    ptyProcess.onExit(({ exitCode, signal }) => {
        console.error(`Process exited with code ${exitCode} and signal ${signal}`);
        ws.send('pty-exited');
        userSession.isActive = false;
    });

    if (timeout) {
        setTimeout(async () => {
            await killPtyProcess(userId);
        }, timeout * 1000);
    }
}

const SSH_KEYS_DIR = '/var/www/html/storage/app/ssh/keys/';
const SSH_USER_PATTERN = /^[A-Za-z0-9_.][A-Za-z0-9_.-]*$/;
const SSH_HOST_PATTERN = /^[A-Za-z0-9_.:\[\]][A-Za-z0-9_.:\[\]-]*$/;
const SSH_KEY_FILE_PATTERN = /^[A-Za-z0-9_][A-Za-z0-9_@.-]*$/;

function sanitizeAuthorizedServers(servers) {
    if (!Array.isArray(servers)) return [];

    return servers.filter(server => {
        if (!server || typeof server !== 'object') return false;
        const { ip, user, port, privateKeyLocation } = server;
        if (typeof ip !== 'string' || !SSH_HOST_PATTERN.test(ip)) return false;
        if (typeof user !== 'string' || !SSH_USER_PATTERN.test(user)) return false;
        if (!Number.isInteger(port) || port < 1 || port > 65535) return false;
        if (typeof privateKeyLocation !== 'string' || !privateKeyLocation.startsWith(SSH_KEYS_DIR)) return false;
        return SSH_KEY_FILE_PATTERN.test(privateKeyLocation.slice(SSH_KEYS_DIR.length));
    }).map(({ ip, user, port, privateKeyLocation, cloudflareTunnel }) => ({
        ip,
        user,
        port,
        privateKeyLocation,
        cloudflareTunnel: cloudflareTunnel === true,
    }));
}

function extractDestination(clientArgs) {
    const userAtHost = clientArgs[clientArgs.length - 1];
    if (typeof userAtHost !== 'string') return null;

    const match = userAtHost.match(/^([^@]+)@([^@]+)$/);
    if (!match) return null;

    const portIndex = clientArgs.indexOf('-p');
    const port = portIndex !== -1 ? parseInt(clientArgs[portIndex + 1], 10) : null;

    return { user: match[1], host: match[2], port: Number.isInteger(port) ? port : null };
}

function findAuthorizedServer(servers, destination) {
    const candidates = servers.filter(server =>
        server.ip === destination.host && server.user === destination.user
    );
    if (destination.port !== null) {
        const byPort = candidates.find(server => server.port === destination.port);
        if (byPort) return byPort;
    }
    return candidates[0] || null;
}

function buildSshArgs(server) {
    const args = [
        '-i', server.privateKeyLocation,
        '-o', 'StrictHostKeyChecking=no',
        '-o', 'UserKnownHostsFile=/dev/null',
        '-o', 'PasswordAuthentication=no',
        '-o', 'ConnectTimeout=10',
        '-o', 'ServerAliveInterval=20',
        '-o', 'LogLevel=ERROR',
        '-o', 'RequestTTY=yes',
        '-p', String(server.port),
    ];

    if (server.cloudflareTunnel) {
        args.push('-o', 'ProxyCommand=cloudflared access ssh --hostname %h');
    }

    // "--" stops ssh from parsing the destination or the remote command as options.
    args.push('--', `${server.user}@${server.ip}`);

    return args;
}

async function handleError(err, userId) {
    console.error('WebSocket error:', err);
    await killPtyProcess(userId);
}

async function handleClose(userId) {
    await killPtyProcess(userId);
    userSessions.delete(userId);
}

async function killPtyProcess(userId) {
    const session = userSessions.get(userId);
    if (!session?.ptyProcess) return false;

    return new Promise((resolve) => {
        // Loop to ensure terminal is killed before continuing
        let killAttempts = 0;
        const maxAttempts = 5;

        const attemptKill = () => {
            killAttempts++;

            // session.ptyProcess.kill() wont work here because of https://github.com/moby/moby/issues/9098
            // patch with https://github.com/moby/moby/issues/9098#issuecomment-189743947
            session.ptyProcess.write('set +o history\nkill -TERM -$$ && exit\nset -o history\n');

            setTimeout(() => {
                if (!session.isActive || !session.ptyProcess) {
                    resolve(true);
                    return;
                }

                if (killAttempts < maxAttempts) {
                    attemptKill();
                } else {
                    resolve(false);
                }
            }, 500);
        };

        attemptKill();
    });
}

function generateUserId() {
    return Math.random().toString(36).substring(2, 11);
}

function extractTimeout(commandString) {
    const timeoutMatch = commandString.match(/timeout (\d+)/);
    return timeoutMatch ? parseInt(timeoutMatch[1], 10) : null;
}

function extractSshArgs(commandString) {
    const sshCommandMatch = commandString.match(/ssh (.+?) 'bash -se'/);
    if (!sshCommandMatch) return [];

    const argsString = sshCommandMatch[1];
    let sshArgs = [];

    // Parse shell arguments respecting quotes
    let current = '';
    let inQuotes = false;
    let quoteChar = '';
    let i = 0;

    while (i < argsString.length) {
        const char = argsString[i];
        const nextChar = argsString[i + 1];

        if (!inQuotes && (char === '"' || char === "'")) {
            // Starting a quoted section
            inQuotes = true;
            quoteChar = char;
            current += char;
        } else if (inQuotes && char === quoteChar) {
            // Ending a quoted section
            inQuotes = false;
            current += char;
            quoteChar = '';
        } else if (!inQuotes && char === ' ') {
            // Space outside quotes - end of argument
            if (current.trim()) {
                sshArgs.push(current.trim());
                current = '';
            }
        } else {
            // Regular character
            current += char;
        }
        i++;
    }

    // Add final argument if exists
    if (current.trim()) {
        sshArgs.push(current.trim());
    }

    return sshArgs;
}

function extractHereDocContent(commandString) {
    const delimiterMatch = commandString.match(/<< (\S+)/);
    const delimiter = delimiterMatch ? delimiterMatch[1] : null;
    if (!delimiter) return '';
    const escapedDelimiter = delimiter.slice(1).trim().replace(/[/\-\\^$*+?.()|[\]{}]/g, '\\$&');
    const hereDocRegex = new RegExp(`<< \\\\${escapedDelimiter}([\\s\\S\\.]*?)${escapedDelimiter}`);
    const hereDocMatch = commandString.match(hereDocRegex);
    return hereDocMatch ? hereDocMatch[1] : '';
}

server.listen(6002, () => {
    console.log('Coolify realtime terminal server listening on port 6002. Let the hacking begin!');
});

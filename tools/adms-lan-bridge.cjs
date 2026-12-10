const http = require('node:http');
const https = require('node:https');
const net = require('node:net');
const { spawn } = require('node:child_process');

const bind = process.env.ADMS_BIND;
const port = Number(process.env.ADMS_PORT || 8081);
const devices = new Set((process.env.ADMS_DEVICE_IPS || '').split(',').filter(Boolean));
const token = process.env.ADMS_BRIDGE_TOKEN;
const masterUrl = process.env.ADMS_MASTER_URL ? new URL(process.env.ADMS_MASTER_URL) : null;
const serial = process.env.ADMS_DEVICE_SERIAL;
const lanHttp = masterUrl && masterUrl.protocol === 'http:' && net.isIPv4(masterUrl.hostname)
    && /^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)/.test(masterUrl.hostname);
if (masterUrl && ((!lanHttp && masterUrl.protocol !== 'https:') || masterUrl.username || masterUrl.password
    || masterUrl.pathname !== '/' || masterUrl.search || masterUrl.hash
    || !/^[A-Za-z0-9_-]{1,64}$/.test(serial || ''))) {
    throw new Error('Set ADMS_MASTER_URL to a private LAN HTTP or HTTPS origin and enter ADMS_DEVICE_SERIAL.');
}
if (net.isIP(bind || '') !== 4 || bind === '0.0.0.0'
    || !Number.isInteger(port) || port < 1 || port > 65535
    || !devices.size || [...devices].some(ip => net.isIP(ip) !== 4) || !token || token.length < 32) {
    throw new Error('Set ADMS_BIND, ADMS_DEVICE_IPS and ADMS_BRIDGE_TOKEN before starting.');
}

const server = http.createServer({ requestTimeout: 10000, headersTimeout: 5000 }, (request, response) => {
    const ip = request.socket.remoteAddress;
    const [path, query] = request.url.split('?', 2);
    const params = new URLSearchParams(query);
    const data = path === '/iclock/cdata';
    const poll = path === '/iclock/getrequest' || path === '/iclock/ping';
    response.setHeader('Connection', 'close');
    if (!devices.has(ip) || !(data || (poll && request.method === 'GET'))
        || !['GET', 'POST'].includes(request.method)
        || (masterUrl && (params.getAll('SN').length !== 1 || params.get('SN') !== serial))) {
        response.writeHead(404).end();
        return;
    }

    // Discard unsolicited biometric uploads locally.
    if (masterUrl && request.method === 'POST' && params.get('table') !== 'ATTLOG') {
        request.resume();
        response.writeHead(200, { 'Content-Type': 'text/plain' }).end('OK\r\n');
        return;
    }

    const chunks = [];
    let size = 0;
    let tooLarge = false;
    request.on('data', chunk => {
        size += chunk.length;
        if (size > 256 * 1024) {
            tooLarge = true;
            chunks.length = 0;
        } else {
            chunks.push(chunk);
        }
    });
    request.on('end', () => {
        if (tooLarge) {
            response.writeHead(413).end();
            return;
        }
        const transport = masterUrl && !lanHttp ? https : http;
        const upstream = transport.request({
            hostname: masterUrl ? masterUrl.hostname : '127.0.0.1',
            port: masterUrl ? (masterUrl.port || (lanHttp ? 80 : 443)) : Number(process.env.ADMS_MASTER_PORT || 8082),
            path: request.url,
            method: request.method,
            timeout: 8000,
            ...(transport === https && { rejectUnauthorized: true }),
            headers: {
                'X-Adms-Token': token,
                'X-Adms-Source': ip,
                'Content-Type': 'application/octet-stream',
                'Content-Length': size,
            },
        }, result => {
            if (result.statusCode !== 200) {
                result.resume();
                const status = result.statusCode >= 400 ? result.statusCode : 502;
                response.writeHead(status).end('ADMS request rejected\n');
                if (masterUrl) console.error(`[${new Date().toISOString()}] Master returned HTTP ${result.statusCode}`);
                return;
            }
            if (masterUrl && request.method === 'POST') {
                let acknowledgement = '';
                result.setEncoding('utf8');
                result.on('data', chunk => {
                    acknowledgement += chunk;
                    if (acknowledgement.length > 32) {
                        response.writeHead(502).end('Invalid ADMS response\n');
                        result.destroy();
                    }
                });
                result.on('end', () => {
                    if (response.headersSent) return;
                    if (acknowledgement.trim() === 'OK') {
                        response.writeHead(200, { 'Content-Type': 'text/plain' }).end('OK\r\n');
                    } else {
                        response.writeHead(502).end('Invalid ADMS response\n');
                    }
                });
                result.on('error', () => {
                    if (!response.headersSent) response.writeHead(502).end('Invalid ADMS response\n');
                });
                return;
            }
            result.on('error', () => response.destroy());
            response.writeHead(result.statusCode, { 'Content-Type': 'text/plain' });
            result.pipe(response);
        });
        upstream.on('timeout', () => upstream.destroy());
        upstream.on('error', () => {
            if (masterUrl) console.error(`[${new Date().toISOString()}] Master connection failed`);
            if (!response.headersSent) response.writeHead(503).end('Master unavailable\n');
            else response.destroy();
        });
        upstream.end(Buffer.concat(chunks));
    });
});
server.listen(port, bind, () => console.log(`ADMS bridge listening at ${bind}:${port}`));

// Local Windows installs can run the ADMS importer without starting the main scheduler.
if (!masterUrl && process.env.ADMS_IMPORT_PHP) {
    let running = false;
    setInterval(() => {
        if (running) return;
        running = true;
        const importer = spawn(process.env.ADMS_IMPORT_PHP, ['artisan', 'attendance:adms', 'import'], {
            stdio: 'ignore',
            windowsHide: true,
        });
        importer.on('error', () => { running = false; });
        importer.on('exit', () => { running = false; });
    }, 30000).unref();
}

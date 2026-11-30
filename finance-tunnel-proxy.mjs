import http from 'node:http';
import { pathToFileURL } from 'node:url';

const routes = new Map([
    ['/up', new Set(['GET', 'HEAD'])],
    ['/login', new Set(['GET', 'HEAD', 'POST'])],
    ['/two-factor-challenge', new Set(['GET', 'HEAD', 'POST'])],
    ['/oauth/authorize', new Set(['GET', 'HEAD', 'POST', 'DELETE'])],
    ['/oauth/token', new Set(['POST'])],
    ['/oauth/register', new Set(['POST'])],
    ['/mcp/finance', new Set(['GET', 'HEAD', 'POST', 'DELETE'])],
    ['/.well-known/oauth-protected-resource', new Set(['GET', 'HEAD'])],
    ['/.well-known/oauth-protected-resource/mcp/finance', new Set(['GET', 'HEAD'])],
    ['/.well-known/oauth-authorization-server', new Set(['GET', 'HEAD'])],
    ['/.well-known/oauth-authorization-server/mcp/finance', new Set(['GET', 'HEAD'])],
    ['/favicon.ico', new Set(['GET', 'HEAD'])],
    ['/favicon.svg', new Set(['GET', 'HEAD'])],
    ['/apple-touch-icon.png', new Set(['GET', 'HEAD'])],
]);

export function allowsFinanceTunnelRequest(method, target) {
    if (typeof target !== 'string' || ! target.startsWith('/') || target.startsWith('//')) {
        return false;
    }

    const rawPath = target.split('?', 1)[0];

    if (routes.get(rawPath)?.has(method)) {
        return true;
    }

    return ['GET', 'HEAD'].includes(method)
        && /^\/build\/assets\/[A-Za-z0-9._-]+\.(?:js|css|woff2?|ttf|png|svg|webp|jpe?g)$/.test(rawPath);
}

export function createFinanceTunnelProxy({ publicHost, upstreamPort }) {
    if (! /^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.trycloudflare\.com$/i.test(publicHost)) {
        throw new Error('Invalid temporary Cloudflare host.');
    }

    if (! Number.isInteger(upstreamPort) || upstreamPort < 1 || upstreamPort > 65535) {
        throw new Error('Invalid local server port.');
    }

    return http.createServer((request, response) => {
        if (request.headers.host?.toLowerCase() !== publicHost.toLowerCase()
            || ! allowsFinanceTunnelRequest(request.method, request.url)) {
            response.writeHead(404, { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' });
            response.end('Not found');
            return;
        }

        const headers = { ...request.headers };
        for (const name of Object.keys(headers)) {
            if (name === 'forwarded' || name.startsWith('x-forwarded-') || name.startsWith('cf-')) {
                delete headers[name];
            }
        }

        headers.host = publicHost;
        headers['x-forwarded-host'] = publicHost;
        headers['x-forwarded-proto'] = 'https';
        headers['x-forwarded-port'] = '443';
        headers['x-forwarded-for'] = '127.0.0.1';

        const upstream = http.request({
            host: '127.0.0.1',
            port: upstreamPort,
            method: request.method,
            path: request.url,
            headers,
            timeout: 120_000,
        }, (upstreamResponse) => {
            response.writeHead(upstreamResponse.statusCode ?? 502, upstreamResponse.headers);
            upstreamResponse.pipe(response);
        });

        upstream.on('timeout', () => upstream.destroy());
        upstream.on('error', () => {
            if (! response.headersSent) {
                response.writeHead(502, { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' });
            }
            response.end('Local service unavailable');
        });
        request.pipe(upstream);
    });
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const publicHost = process.env.FINANCE_TUNNEL_HOST ?? '';
    const upstreamPort = Number(process.env.FINANCE_TUNNEL_UPSTREAM_PORT ?? 18788);
    const listenPort = Number(process.env.FINANCE_TUNNEL_PROXY_PORT ?? 18789);

    createFinanceTunnelProxy({ publicHost, upstreamPort }).listen(listenPort, '127.0.0.1');
}

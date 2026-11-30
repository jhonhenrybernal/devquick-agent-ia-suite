import assert from 'node:assert/strict';
import http from 'node:http';
import { once } from 'node:events';
import test from 'node:test';
import { allowsFinanceTunnelRequest, createFinanceTunnelProxy } from '../../finance-tunnel-proxy.mjs';

function requestProxy(port, path, headers) {
    return new Promise((resolve, reject) => {
        const request = http.request({ host: '127.0.0.1', port, path, headers }, (response) => {
            response.resume();
            response.on('end', () => resolve(response.statusCode));
        });
        request.on('error', reject);
        request.end();
    });
}

test('only the finance and sign-in routes are reachable through the tunnel', () => {
    for (const [method, target] of [
        ['GET', '/login'],
        ['POST', '/login'],
        ['POST', '/mcp/finance'],
        ['GET', '/.well-known/oauth-protected-resource/mcp/finance'],
        ['POST', '/oauth/register'],
        ['GET', '/build/assets/app-123.js'],
    ]) {
        assert.equal(allowsFinanceTunnelRequest(method, target), true, target);
    }

    for (const [method, target] of [
        ['POST', '/mcp/dolibarr'],
        ['GET', '/dashboard'],
        ['GET', '/storage/private.pdf'],
        ['GET', '/build/assets/../../.env'],
        ['GET', '/build/assets/%2e%2e%2fprivate.js'],
        ['GET', '//mcp/finance'],
        ['POST', '/oauth/authorize/extra'],
        ['POST', '/build/assets/app-123.js'],
    ]) {
        assert.equal(allowsFinanceTunnelRequest(method, target), false, target);
    }
});

test('proxy rejects other hosts and replaces forwarded headers before reaching Laravel', async () => {
    let forwardedHeaders;
    const upstream = http.createServer((request, response) => {
        forwardedHeaders = request.headers;
        response.end('ok');
    });
    upstream.listen(0, '127.0.0.1');
    await once(upstream, 'listening');

    const proxy = createFinanceTunnelProxy({
        publicHost: 'example.trycloudflare.com',
        upstreamPort: upstream.address().port,
    });
    proxy.listen(0, '127.0.0.1');
    await once(proxy, 'listening');
    const port = proxy.address().port;

    try {
        const denied = await requestProxy(port, '/mcp/dolibarr', { host: 'example.trycloudflare.com' });
        assert.equal(denied, 404);
        const wrongHost = await requestProxy(port, '/login', { host: 'other.trycloudflare.com' });
        assert.equal(wrongHost, 404);

        const allowed = await requestProxy(port, '/login?test=1', {
            host: 'example.trycloudflare.com',
            'x-forwarded-host': 'evil.example',
            'x-forwarded-proto': 'http',
            'cf-connecting-ip': '203.0.113.1',
        });
        assert.equal(allowed, 200);
        assert.equal(forwardedHeaders['x-forwarded-host'], 'example.trycloudflare.com');
        assert.equal(forwardedHeaders['x-forwarded-proto'], 'https');
        assert.equal(forwardedHeaders['cf-connecting-ip'], undefined);
    } finally {
        proxy.closeAllConnections();
        upstream.closeAllConnections();
        await Promise.all([new Promise((resolve) => proxy.close(resolve)), new Promise((resolve) => upstream.close(resolve))]);
    }
});

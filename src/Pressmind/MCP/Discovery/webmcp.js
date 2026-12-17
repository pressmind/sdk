// <!-- pressmind:discovery -->
// Experimental bridge for browsers that implement the WebMCP imperative API.
(() => {
    const context = document.modelContext;
    if (!context?.registerTool) return;

    const endpoint = new URL(document.currentScript.dataset.endpoint);
    if (endpoint.origin !== location.origin) return;
    let id = 0;
    let version = '2025-11-25';

    async function rpc(method, params, notification = false) {
        const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' };
        if (method !== 'initialize') headers['MCP-Protocol-Version'] = version;
        const request = { jsonrpc: '2.0', method, params };
        if (!notification) request.id = ++id;
        const response = await fetch(endpoint, {
            method: 'POST', headers, body: JSON.stringify(request),
            credentials: 'omit', redirect: 'error', signal: AbortSignal.timeout(15000)
        });
        if (!response.ok) throw new Error('MCP HTTP ' + response.status);
        if (notification) return;
        const message = await response.json();
        if (message.id !== request.id || message.error) throw new Error('MCP request failed');
        return message.result;
    }

    async function register() {
        const init = await rpc('initialize', {
            protocolVersion: version, capabilities: {}, clientInfo: { name: 'pressmind-webmcp', version: '1.0' }
        });
        version = init.protocolVersion;
        await rpc('notifications/initialized', {}, true);
        const { tools } = await rpc('tools/list', {});
        for (const { name, description, inputSchema } of tools) {
            await context.registerTool({
                name, description, inputSchema, annotations: { readOnlyHint: true },
                async execute(args) {
                    const result = await rpc('tools/call', { name, arguments: args });
                    if (result.isError) throw new Error('MCP tool failed');
                    return JSON.parse(result.content[0].text);
                }
            });
        }
    }

    const ready = register().catch(() => console.warn('WebMCP registration failed.'));
    context.waitForToolsUntil?.(ready);
})();

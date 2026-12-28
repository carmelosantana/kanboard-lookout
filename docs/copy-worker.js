// Optional. A Cloudflare Worker that shows the last copy of your status page while the server behind it is down.
// Route it on the page's domain, bind a KV namespace as COPY, set the variable PAGE to the page's address without a
// slash at the end, and give it the cron trigger "*/5 * * * *".
export default {
    async scheduled(event, env) {
        const answer = await fetch(env.PAGE + '/copy', { signal: AbortSignal.timeout(15000) });
        if (answer.ok) await env.COPY.put('page', await answer.text());
    },
    async fetch(request, env) {
        try {
            const answer = await fetch(request, { signal: AbortSignal.timeout(8000) });
            if (answer.status < 500 || request.method === 'POST') return answer;
        } catch { /* the server does not answer */ }
        const copy = request.method === 'GET' ? await env.COPY.get('page') : null;
        return new Response(copy ?? 'This page can\'t be shown right now.', { status: 503, headers: { 'Content-Type': copy ? 'text/html; charset=utf-8' : 'text/plain; charset=utf-8', 'Cache-Control': 'no-store', 'Retry-After': '60' } });
    },
};

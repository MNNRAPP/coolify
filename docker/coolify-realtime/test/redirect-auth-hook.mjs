export async function resolve(specifier, context, nextResolve) {
    if (specifier === 'axios' && context.parentURL?.endsWith('/terminal-server.js')) {
        return {
            shortCircuit: true,
            url: new URL('./axios-auth-redirect.mjs', import.meta.url).href,
        };
    }

    return nextResolve(specifier, context);
}

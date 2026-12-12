import { register } from 'node:module';

// The terminal server posts to the hardcoded host coolify:8080. This loader
// rewrites only that client's axios import so the test can answer those posts
// on localhost. terminal-server.js itself is unchanged.
register('./redirect-auth-hook.mjs', {
    parentURL: import.meta.url,
});

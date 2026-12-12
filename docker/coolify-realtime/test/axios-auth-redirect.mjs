import axios from 'axios';

const stubPort = process.env.TERMINAL_AUTH_STUB_PORT;

export default {
    post(url, data, config) {
        const rewritten = String(url).replace(
            'http://coolify:8080',
            `http://127.0.0.1:${stubPort}`,
        );

        return axios.post(rewritten, data, config);
    },
};

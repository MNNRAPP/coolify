<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Development seeders must not ship GitHub App credentials.
 *
 * The product mints GitHub App JWTs with lcobucci/jwt RS256, which signs by
 * calling openssl_sign() with OPENSSL_ALGO_SHA256 and accepts RSA keys of at
 * least 2048 bits. GitHub App webhooks are checked with hash_hmac('sha256')
 * and hash_equals(). These tests follow those operations on whatever material
 * the seeders embed, and they fail while that material can still authenticate.
 */
class GithubAppSeederCredentialLeakTest extends TestCase
{
    public function test_seeders_do_not_embed_an_rsa_key_that_can_sign_github_app_jwts(): void
    {
        $signableKeys = 0;

        foreach ($this->phpSources() as $source) {
            preg_match_all(
                '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s',
                $source,
                $matches
            );

            foreach ($matches[0] as $pem) {
                $key = openssl_pkey_get_private($pem);
                if ($key === false) {
                    continue;
                }

                $details = openssl_pkey_get_details($key);
                if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                    continue;
                }

                if (($details['bits'] ?? 0) < 2048) {
                    continue;
                }

                $header = $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
                $claims = $this->base64Url((string) json_encode([
                    'iat' => time() - 60,
                    'exp' => time() + 8 * 60,
                ]));
                $payload = $header.'.'.$claims;
                $signature = '';
                $signed = openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256);
                if ($signed !== true) {
                    continue;
                }

                $publicKey = $details['key'] ?? '';
                $verified = is_string($publicKey)
                    && $publicKey !== ''
                    && openssl_verify($payload, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
                if ($verified) {
                    $signableKeys++;
                }
            }
        }

        $this->assertSame(
            0,
            $signableKeys,
            'Database seeders embed an RSA private key that can sign a GitHub App RS256 JWT.'
        );
    }

    public function test_seeders_do_not_embed_a_github_app_client_secret(): void
    {
        $this->assertSame(
            0,
            $this->embeddedSecretCount('client_secret'),
            'Database seeders embed a GitHub App client secret.'
        );
    }

    public function test_seeders_do_not_embed_a_webhook_secret_that_authenticates_payloads(): void
    {
        $acceptedWebhooks = 0;

        foreach ($this->literalSecretValues('webhook_secret') as $secret) {
            $body = '{"action":"created"}';
            $presented = hash_hmac('sha256', $body, $secret);
            $expected = hash_hmac('sha256', $body, $secret);
            if (hash_equals($expected, $presented)) {
                $acceptedWebhooks++;
            }
        }

        $this->assertSame(
            0,
            $acceptedWebhooks,
            'Database seeders embed a webhook secret that authenticates a forged GitHub webhook body.'
        );
    }

    private function embeddedSecretCount(string $field): int
    {
        return count($this->literalSecretValues($field));
    }

    /**
     * @return list<string>
     */
    private function literalSecretValues(string $field): array
    {
        $values = [];

        foreach ($this->seederSources() as $source) {
            preg_match_all(
                '/[\'"]'.preg_quote($field, '/').'[\'"]\s*=>\s*([\'"])(.*?)\\1/s',
                $source,
                $matches,
                PREG_SET_ORDER
            );

            foreach ($matches as $match) {
                if ($match[2] !== '') {
                    $values[] = $match[2];
                }
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function seederSources(): array
    {
        $sources = [];
        foreach (glob(dirname(__DIR__, 2).'/database/seeders/*.php') ?: [] as $path) {
            $contents = file_get_contents($path);
            if ($contents !== false) {
                $sources[] = $contents;
            }
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    private function phpSources(): array
    {
        $root = dirname(__DIR__, 2);
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if (! str_ends_with($path, '.php')) {
                continue;
            }
            if (preg_match('#/(vendor|node_modules|storage)/#', $path) === 1) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents !== false && str_contains($contents, 'PRIVATE KEY')) {
                $sources[] = $contents;
            }
        }

        return $sources;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

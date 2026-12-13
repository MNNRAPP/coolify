<?php

namespace Database\Seeders;

use App\Models\GithubApp;
use App\Models\PrivateKey;
use Illuminate\Database\Seeder;

class GithubAppSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        GithubApp::create([
            'id' => 0,
            'uuid' => 'github-public',
            'name' => 'Public GitHub',
            'api_url' => 'https://api.github.com',
            'html_url' => 'https://github.com',
            'is_public' => true,
            'team_id' => 0,
        ]);
        $credentials = config('constants.seeder.dev_github_app');
        GithubApp::create([
            'name' => 'coolify-laravel-dev-public',
            'uuid' => 'github-app',
            'organization' => 'coollabsio',
            'api_url' => 'https://api.github.com',
            'html_url' => 'https://github.com',
            'is_public' => false,
            'app_id' => $credentials['app_id'] ?? null,
            'installation_id' => $credentials['installation_id'] ?? null,
            'client_id' => $credentials['client_id'] ?? null,
            'client_secret' => $credentials['client_secret'] ?? null,
            'webhook_secret' => $credentials['webhook_secret'] ?? null,
            'private_key_id' => PrivateKey::where('uuid', 'github-key')->value('id'),
            'team_id' => 0,
        ]);
    }
}

<?php

use App\Models\Application;
use App\Models\ApplicationSetting;
use App\Models\GithubApp;
use Illuminate\Support\Str;

uses(\Tests\TestCase::class);

/**
 * Deploy sends generateGitImportCommands() to the server as the body of a
 * quoted heredoc consumed by `bash -se` (SshMultiplexingHelper::generateSshCommand).
 * Run that same interpreter here. SSH is only the transport; the heredoc is quoted,
 * so the remote shell receives the script unchanged.
 */
function runDeployScriptOnRemoteBash(string $script, ?string $pathPrefix = null): void
{
    $delimiter = 'COOLIFY_IMPORT_'.bin2hex(random_bytes(8));
    $wrapper = "bash -se << \\{$delimiter}\n{$script}\n{$delimiter}\n";

    $environment = null;
    if ($pathPrefix !== null) {
        $environment = [];
        foreach (array_merge($_ENV, $_SERVER) as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $environment[$key] = $value;
            }
        }
        $environment['PATH'] = $pathPrefix.':'.(getenv('PATH') ?: '/usr/bin:/bin');
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open(['bash', '-c', $wrapper], $descriptors, $pipes, null, $environment);
    expect($process)->not->toBeFalse();

    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}

function importApplication(string $gitCommitSha, bool $shallow = false): Application
{
    $application = new Application([
        'git_repository' => 'https://example.com/team/app.git',
        'git_branch' => 'main',
        'git_commit_sha' => $gitCommitSha,
    ]);
    $settings = new ApplicationSetting([
        'is_git_shallow_clone_enabled' => $shallow,
        'is_git_submodules_enabled' => false,
        'is_git_lfs_enabled' => false,
    ]);
    $application->setRelation('settings', $settings);

    return $application;
}

function importCommands(Application $application, string $deploymentUuid = 'deploy-uuid'): ?string
{
    try {
        $result = $application->generateGitImportCommands(
            deployment_uuid: $deploymentUuid,
            commit: 'HEAD',
        );
    } catch (\Throwable) {
        return null;
    }

    if (! is_array($result)) {
        return null;
    }

    $commands = $result['commands'] ?? null;

    return is_string($commands) && $commands !== '' ? $commands : null;
}

function hostCommandPayload(string $markerPath, string $operator): string
{
    // Close the single quotes that executeInDocker wraps around the remote script.
    // `||` still runs when `bash -se` (errexit) stops a failing docker/git command.
    // `;` runs when that command succeeds, which is the helper container after a real clone.
    if ($operator === '||') {
        return "deadbeef' || echo host-command > ".escapeshellarg($markerPath).' || \'';
    }

    return "HEAD'; echo host-command > ".escapeshellarg($markerPath).'; #';
}

function assertStoredCommitDoesNotRunOnHost(Application $application, string $operator, ?string $dockerStub = null): void
{
    $marker = sys_get_temp_dir().'/coolify-git-commit-'.Str::random(12);
    $payload = hostCommandPayload($marker, $operator);
    $application->git_commit_sha = $payload;

    try {
        $commands = importCommands($application);
        if (is_string($commands)) {
            runDeployScriptOnRemoteBash($commands, $dockerStub);
        }
        expect(is_file($marker))->toBeFalse();
    } finally {
        @unlink($marker);
    }
}

function dockerStub(string $mode): string
{
    $directory = sys_get_temp_dir().'/coolify-docker-stub-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $script = $mode === 'succeed'
        ? "#!/bin/bash\nexit 0\n"
        : "#!/bin/bash\nif printf '%s' \"\$*\" | grep -q 'git '; then exit 1; fi\nexit 0\n";
    file_put_contents($directory.'/docker', $script);
    chmod($directory.'/docker', 0755);

    return $directory;
}

it('does not run a shell command stored in the git commit when importing a public repository', function () {
    assertStoredCommitDoesNotRunOnHost(importApplication('HEAD'), '||');
});

it('does not run a shell command stored in the git commit when a shallow fetch is appended', function () {
    assertStoredCommitDoesNotRunOnHost(importApplication('HEAD', shallow: true), '||');
});

it('does not run a semicolon command from the git commit when the helper container command succeeds', function () {
    $stub = dockerStub('succeed');
    try {
        assertStoredCommitDoesNotRunOnHost(importApplication('HEAD'), ';', $stub);
    } finally {
        @unlink($stub.'/docker');
        @rmdir($stub);
    }
});

it('does not run a shell command stored in the git commit for a deploy key import', function () {
    $application = importApplication('HEAD');
    $application->private_key_id = 1;
    $application->git_repository = 'git@example.com:team/app.git';
    $application->setRelation('private_key', (object) ['private_key' => 'placeholder-deploy-material']);

    $stub = dockerStub('fail-git');
    try {
        assertStoredCommitDoesNotRunOnHost($application, '||', $stub);
    } finally {
        @unlink($stub.'/docker');
        @rmdir($stub);
    }
});

it('does not run a shell command stored in the git commit for a public github source import', function () {
    $application = importApplication('HEAD');
    $application->git_repository = 'team/app';
    $source = new GithubApp([
        'html_url' => 'https://github.com',
        'is_public' => true,
    ]);
    $application->setRelation('source', $source);

    assertStoredCommitDoesNotRunOnHost($application, '||');
});

it('still passes a git revision through to checkout', function () {
    $revision = '0123456789abcdef0123456789abcdef01234567';
    $application = importApplication($revision);
    $record = sys_get_temp_dir().'/coolify-git-checkout-'.Str::random(8);
    $directory = sys_get_temp_dir().'/coolify-docker-record-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory.'/docker', "#!/bin/bash\nprintf '%s\\n' \"\$@\" > ".escapeshellarg($record)."\nexit 0\n");
    chmod($directory.'/docker', 0755);

    try {
        $commands = importCommands($application);
        expect($commands)->toBeString();
        runDeployScriptOnRemoteBash($commands, $directory);
        expect(is_file($record))->toBeTrue();
        $recorded = file_get_contents($record);
        expect($recorded)->toContain($revision);
    } finally {
        @unlink($record);
        @unlink($directory.'/docker');
        @rmdir($directory);
    }
});

<?php

/**
 * Spec for the n8n one-click service templates.
 *
 * n8n images from 1.65.0 up to (not including) 1.121.0 copy a caller-supplied
 * filepath when a form webhook receives a JSON body. The read happens in
 * prepareFormReturnItem, which passes files[*].filepath to copyBinaryFile.
 * Version 1.121.0 refuses that unless Content-Type is multipart/form-data.
 *
 * These tests fail while a shipped template still pins an image in that range.
 * They pass once every n8n image pin is 1.121.0 or newer.
 *
 * The stand-in below follows the transformations in n8n 1.119.2 and the guard
 * added in 1.121.0. It is not the n8n process. The image tag selects which of
 * those two behaviors applies, so upgrading the templates is what makes the
 * assertions pass.
 */
function n8nRepoRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * Compose documents the product ships for the n8n one-click services.
 * The app deploys the base64 compose from service-templates-latest.json
 * (see get_service_templates()). The yaml files are the source of that JSON.
 *
 * @return array<string, string>
 */
function shippedN8nComposes(): array
{
    $root = n8nRepoRoot();
    $composes = [];

    foreach (glob($root.'/templates/compose/n8n*.yaml') ?: [] as $file) {
        $composes['templates/compose/'.basename($file)] = (string) file_get_contents($file);
    }

    foreach (['service-templates-latest.json', 'service-templates.json'] as $jsonName) {
        $decoded = json_decode((string) file_get_contents($root.'/templates/'.$jsonName), true);
        expect($decoded)->toBeArray();

        foreach (['n8n', 'n8n-with-postgresql', 'n8n-with-postgres-and-worker'] as $service) {
            expect($decoded)->toHaveKey($service);
            $compose = base64_decode((string) ($decoded[$service]['compose'] ?? ''), true);
            expect($compose)->not->toBeFalse();
            $composes['templates/'.$jsonName.':'.$service] = (string) $compose;
        }
    }

    return $composes;
}

/**
 * @return list<string> image references, including the tag
 */
function n8nImageReferences(string $compose): array
{
    preg_match_all(
        "/image:\\s*['\"]?(docker\\.n8n\\.io\\/n8nio\\/n8n:[^'\"\\s]+)['\"]?/",
        $compose,
        $matches,
    );

    return $matches[1];
}

function n8nImageTag(string $image): string
{
    $tag = substr($image, strrpos($image, ':') + 1);

    expect($tag)->toMatch('/^\\d+\\.\\d+\\.\\d+/');

    return $tag;
}

/**
 * Whether a form submission would read $path off disk.
 *
 * Mirrors, in order:
 * - parseContentType: media type is the part before ';'
 * - parseRequestBody: application/json is decoded onto the body; only
 *   multipart/form-data is parsed as an upload
 * - prepareFormReturnItem: 1.121.0 requires multipart/form-data before it
 *   looks at body.files; 1.119.2 does not
 * - copyBinaryFile: reads whatever filepath the body named
 */
function formSubmissionReadsCallerFile(string $imageTag, string $contentType, array $body, string $path): bool
{
    $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

    if ($mediaType === 'application/json') {
        $parsedBody = $body;
    } elseif ($mediaType === 'multipart/form-data') {
        $parsedBody = $body;
    } else {
        $parsedBody = [];
    }

    if (version_compare($imageTag, '1.121.0', '>=') && $mediaType !== 'multipart/form-data') {
        return false;
    }

    $files = $parsedBody['files'] ?? [];
    if (! is_array($files)) {
        return false;
    }

    foreach ($files as $file) {
        if (! is_array($file)) {
            continue;
        }
        $filepath = $file['filepath'] ?? null;
        if (! is_string($filepath) || $filepath === '' || $filepath !== $path) {
            continue;
        }
        if (! is_file($filepath)) {
            continue;
        }
        $contents = file_get_contents($filepath);

        if ($contents !== false && $contents !== '') {
            return true;
        }
    }

    return false;
}

it('pins every shipped n8n image at 1.121.0 or newer', function () {
    $composes = shippedN8nComposes();
    expect($composes)->not->toBeEmpty();

    foreach ($composes as $source => $compose) {
        $images = n8nImageReferences($compose);
        expect($images)->not->toBeEmpty("no n8n image in {$source}");

        foreach ($images as $image) {
            $tag = n8nImageTag($image);
            expect(version_compare($tag, '1.65.0', '>=') && version_compare($tag, '1.121.0', '<'))
                ->toBeFalse("{$source} pins vulnerable n8n {$tag}");
            expect(version_compare($tag, '1.121.0', '>='))->toBeTrue("{$source} pins {$tag}");
        }
    }
});

it('does not read a caller-supplied filepath from a JSON form submission', function () {
    $marker = 'n8n-form-webhook-marker-'.bin2hex(random_bytes(8));
    $path = tempnam(sys_get_temp_dir(), 'n8n-form-');
    expect($path)->not->toBeFalse();
    file_put_contents($path, $marker);

    try {
        $body = [
            'data' => [],
            'files' => [
                'field-0' => [
                    'filepath' => $path,
                    'originalFilename' => 'marker.txt',
                    'mimetype' => 'text/plain',
                    'size' => strlen($marker),
                ],
            ],
        ];

        foreach (shippedN8nComposes() as $source => $compose) {
            foreach (n8nImageReferences($compose) as $image) {
                $tag = n8nImageTag($image);
                $read = formSubmissionReadsCallerFile($tag, 'application/json', $body, $path);

                expect($read)->toBeFalse("{$source} ({$tag}) reads {$path} from a JSON form body");
            }
        }
    } finally {
        @unlink($path);
    }
});

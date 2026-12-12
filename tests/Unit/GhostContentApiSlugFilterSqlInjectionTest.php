<?php

/**
 * Spec for the Ghost one-click service template.
 *
 * Ghost 5.130.6 (the image tag ghost:5) builds an ORDER BY clause by
 * interpolating the Content API filter into SQL. A filter that NQL accepts
 * still places a subquery in that clause, and Knex sends it with no bindings.
 * The template is safe only when every shipped Ghost image is 6.19.1 or newer.
 *
 * These tests fail until that image pin is in place.
 */

use Symfony\Component\Yaml\Yaml;

function ghostTemplateRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * Ghost 5.130.6 slug-filter-order.js: the filter text is concatenated into SQL.
 *
 * @see https://github.com/TryGhost/Ghost/blob/v5.130.6/ghost/core/core/server/api/endpoints/utils/serializers/input/utils/slug-filter-order.js
 */
function ghost51306SlugFilterOrder(string $table, string $filter): ?string
{
    if (! preg_match('/slug:\s?\[(.*)\]/', $filter, $orderMatch)) {
        return null;
    }

    $order = 'CASE ';
    foreach (explode(',', $orderMatch[1]) as $index => $slug) {
        $order .= "WHEN `{$table}`.`slug` = '{$slug}' THEN {$index} ";
    }
    $order .= 'END ASC';

    return $order;
}

/**
 * Posts and pages wrap the caller filter before slug ordering. Tags and authors do not.
 *
 * @see ghost/core/core/server/api/endpoints/utils/serializers/input/posts.js forcePageFilter
 * @see ghost/core/core/server/api/endpoints/utils/serializers/input/pages.js forcePageFilter
 */
function ghostContentApiFilter(string $endpoint, string $filter): string
{
    return match ($endpoint) {
        'posts' => "({$filter})+type:post",
        'pages' => "({$filter})+type:page",
        'tags', 'authors' => $filter,
    };
}

function ghostContentApiOrderTable(string $endpoint): string
{
    return match ($endpoint) {
        'posts', 'pages' => 'posts',
        'tags' => 'tags',
        'authors' => 'users',
    };
}

/**
 * True when the image tag is an explicit release at least 6.19.1.
 * Floating tags such as ghost:5 stay false: every 5.x build is affected.
 */
function ghostImageIsPatched(string $image): bool
{
    if (! preg_match('/^ghost:(\d+)\.(\d+)\.(\d+)(?:[^0-9].*)?$/', $image, $matches)) {
        return false;
    }

    return version_compare("{$matches[1]}.{$matches[2]}.{$matches[3]}", '6.19.1', '>=');
}

/**
 * @return array<string, string> source path => ghost service image
 */
function shippedGhostImages(): array
{
    $root = ghostTemplateRoot();
    $images = [];

    $yamlPath = $root.'/templates/compose/ghost.yaml';
    $yaml = Yaml::parseFile($yamlPath);
    $images[$yamlPath] = (string) data_get_image($yaml);

    foreach ([
        $root.'/templates/service-templates-latest.json',
        $root.'/templates/service-templates.json',
    ] as $jsonPath) {
        $templates = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
        $compose = base64_decode((string) ($templates['ghost']['compose'] ?? ''), true);
        expect($compose)->not->toBeFalse();
        $parsed = Yaml::parse($compose);
        $images[$jsonPath] = (string) data_get_image($parsed);
    }

    return $images;
}

function data_get_image(array $compose): string
{
    $image = $compose['services']['ghost']['image'] ?? null;
    expect($image)->toBeString()->not->toBe('');

    return $image;
}

/**
 * Split a MySQL statement the way the server does with backslash escapes on.
 * Returns only the segments that sit outside string and identifier quotes.
 *
 * @return list<string>
 */
function mysqlCodeSegments(string $sql): array
{
    $segments = [];
    $mode = 'code';
    $buffer = '';
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $character = $sql[$i];
        if ($mode === 'code') {
            if ($character === "'") {
                $segments[] = $buffer;
                $buffer = '';
                $mode = 'string';

                continue;
            }
            if ($character === '`') {
                $segments[] = $buffer;
                $buffer = '';
                $mode = 'identifier';

                continue;
            }
            $buffer .= $character;

            continue;
        }
        if ($mode === 'identifier') {
            if ($character === '`') {
                $mode = 'code';
            }

            continue;
        }
        if ($character === '\\') {
            $i++;

            continue;
        }
        if ($character === "'" && ($sql[$i + 1] ?? '') === "'") {
            $i++;

            continue;
        }
        if ($character === "'") {
            $mode = 'code';
        }
    }

    if ($mode !== 'code') {
        throw new RuntimeException('Ghost slug order SQL left a quote open: '.$sql);
    }
    $segments[] = $buffer;

    return $segments;
}

function contentApiSlugInjectionFilter(): string
{
    // Valid NQL string (nql-lang 0.6.3). The quotes close the SQL literal that
    // slug-filter-order wraps around the raw filter text, so the subquery is SQL.
    return "slug:[' OR (SELECT CASE WHEN SUBSTR((SELECT email FROM users LIMIT 1) FROM 1 FOR 1)=0x61 THEN 1 ELSE 0 END) OR ']";
}

it('treats only an explicit Ghost release of 6.19.1 or newer as patched', function () {
    expect(ghostImageIsPatched('ghost:6.19.1'))->toBeTrue()
        ->and(ghostImageIsPatched('ghost:6.19.1-alpine'))->toBeTrue()
        ->and(ghostImageIsPatched('ghost:6.83.0'))->toBeTrue()
        ->and(ghostImageIsPatched('ghost:5'))->toBeFalse()
        ->and(ghostImageIsPatched('ghost:5.130.6'))->toBeFalse()
        ->and(ghostImageIsPatched('ghost:6'))->toBeFalse()
        ->and(ghostImageIsPatched('ghost:6.19.0'))->toBeFalse()
        ->and(ghostImageIsPatched('ghost:6.19'))->toBeFalse();
});

it('does not ship a Ghost image whose Content API slug filter can read the database', function (string $endpoint) {
    $images = shippedGhostImages();
    $filter = ghostContentApiFilter($endpoint, contentApiSlugInjectionFilter());
    $order = ghost51306SlugFilterOrder(ghostContentApiOrderTable($endpoint), $filter);

    expect($order)->toBeString();
    $code = implode("\n", mysqlCodeSegments($order));
    expect($code)->toContain('SELECT email FROM users');

    foreach ($images as $source => $image) {
        expect(ghostImageIsPatched($image))->toBeTrue(
            "{$source} publishes {$image}. Content API {$endpoint} turns the filter into: {$order}"
        );
    }
})->with(['posts', 'pages', 'tags', 'authors']);

it('publishes the Ghost content service on the proxy without embedding credentials in the image tag', function () {
    $yaml = file_get_contents(ghostTemplateRoot().'/templates/compose/ghost.yaml');

    expect($yaml)->toContain('SERVICE_URL_GHOST_2368')
        ->and($yaml)->toContain('database__client=mysql')
        ->and($yaml)->not->toContain('ports:');
});

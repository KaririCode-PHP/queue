<?php

declare(strict_types=1);

/*
 * CycloneDX 1.5 SBOM built from composer.lock (Spec V4.3.3 §32).
 * Runtime packages are "required", development tools "excluded".
 * Usage: php tools/sbom.php [output-file]
 */

$root = dirname(__DIR__);
$lockFile = $root . '/composer.lock';

if (!is_file($lockFile)) {
    fwrite(STDERR, "composer.lock not found: run composer update first.\n");
    exit(1);
}

$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$lock = json_decode((string) file_get_contents($lockFile), true, flags: JSON_THROW_ON_ERROR);
$version = getenv('GITHUB_REF_NAME') ?: 'dev';

$component = static function (array $package, string $scope): array {
    $purl = "pkg:composer/{$package['name']}@{$package['version']}";

    return [
        'type' => 'library',
        'bom-ref' => $purl,
        'name' => $package['name'],
        'version' => $package['version'],
        'scope' => $scope,
        'purl' => $purl,
        'licenses' => array_map(
            static fn(string $id): array => ['license' => ['id' => $id]],
            $package['license'] ?? [],
        ),
    ];
};

$uuid = bin2hex(random_bytes(16));
$uuid[12] = '4';
$uuid[16] = dechex(8 | (hexdec($uuid[16]) & 3));

$bom = [
    'bomFormat' => 'CycloneDX',
    'specVersion' => '1.5',
    'serialNumber' => 'urn:uuid:' . implode('-', [substr($uuid, 0, 8), substr($uuid, 8, 4), substr($uuid, 12, 4), substr($uuid, 16, 4), substr($uuid, 20)]),
    'version' => 1,
    'metadata' => [
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'component' => [
            'type' => 'library',
            'name' => $composer['name'],
            'version' => $version,
            'purl' => "pkg:composer/{$composer['name']}@{$version}",
        ],
    ],
    'components' => [
        ...array_map(static fn(array $p): array => $component($p, 'required'), $lock['packages'] ?? []),
        ...array_map(static fn(array $p): array => $component($p, 'excluded'), $lock['packages-dev'] ?? []),
    ],
];

$json = json_encode($bom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

if (isset($argv[1])) {
    file_put_contents($argv[1], $json);
    fwrite(STDERR, sprintf("SBOM: %d components written to %s\n", count($bom['components']), $argv[1]));
} else {
    echo $json;
}

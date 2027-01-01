<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$manifest = json_decode(file_get_contents($root . '/modules/Oppricing/manifest.json'), true, 16, JSON_THROW_ON_ERROR);
$version = $manifest['version'] ?? null;
if (!is_string($version) || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version)) {
    throw new RuntimeException('Invalid module version.');
}

$archiveName = "Oppricing-$version.zip";
$archive = $root . '/dist/' . $archiveName;
$checksumFile = $root . '/dist/SHA256SUMS';
if (!is_file($archive) || !is_file($checksumFile)) {
    throw new RuntimeException('Build the release archives before checking the installer instructions.');
}

$checksumLines = file($checksumFile, FILE_IGNORE_NEW_LINES);
$checksumPattern = '/^[0-9a-f]{64}  ' . preg_quote($archiveName, '/') . '$/D';
$installerLines = array_values(array_filter(
    $checksumLines === false ? [] : $checksumLines,
    static fn (string $line): bool => preg_match($checksumPattern, $line) === 1
));
if (count($installerLines) !== 1
    || !hash_equals(substr($installerLines[0], 0, 64), hash_file('sha256', $archive))) {
    throw new RuntimeException('The installer checksum entry is missing, duplicated or incorrect.');
}

$grepPattern = '  Oppricing-' . str_replace('.', '\\.', $version) . '\\.zip$';
$powershellPattern = '^[0-9a-f]{64}' . $grepPattern;
$expectedSelectors = [
    "grep '$grepPattern' SHA256SUMS | sha256sum --check -",
    "grep '$grepPattern' SHA256SUMS | shasum -a 256 --check",
    "\$line = @(Get-Content -LiteralPath '.\\SHA256SUMS' | Where-Object { \$_ -match '$powershellPattern' })",
];
$instructions = file_get_contents($root . '/INSTALL.md');
preg_match_all('/^.*(?:grep .*Oppricing-.*SHA256SUMS|Where-Object .*Oppricing-).*$/m', (string) $instructions, $documentedSelectors);
if ($documentedSelectors[0] !== $expectedSelectors) {
    throw new RuntimeException('Installer checksum selectors do not match the module version.');
}
foreach (array_unique([$grepPattern, $powershellPattern]) as $pattern) {
    if (preg_match('/' . $pattern . '/D', $installerLines[0]) !== 1) {
        throw new RuntimeException('A documented checksum selector does not match the generated installer entry.');
    }
}

echo "PASS installer instructions select and verify $archiveName\n";

<?php

declare(strict_types=1);

/** Build the release archives from an explicit file allowlist. Run with PHP CLI outside the web root. */
if (PHP_SAPI !== 'cli' || !extension_loaded('zip')) {
    throw new RuntimeException('Use PHP CLI with the zip extension.');
}
$root = dirname(__DIR__);
$dist = $root . '/dist';
if (is_link($dist) || (!is_dir($dist) && !mkdir($dist, 0700))) {
    throw new RuntimeException('The local dist directory is unavailable.');
}
$module = 'modules/Oppricing/';
$manifest = json_decode(file_get_contents($root . '/' . $module . 'manifest.json'), true, 16, JSON_THROW_ON_ERROR);
$version = $manifest['version'];
if ($manifest['id'] !== 'oppricing' || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version)) {
    throw new RuntimeException('Invalid module version.');
}
$files = [
    'Api/Admin.php', 'Catalogue.php', 'Controller/Admin.php', 'Dashboard.php', 'Decimal.php', 'Decisions.php',
    'Engine.php', 'Host.php', 'Migrations.php', 'Planner.php', 'Policy.php', 'Provider.php', 'Renewals.php',
    'RetryLater.php', 'Scan.php', 'Service.php', 'Store.php', 'manifest.json',
    'templates/admin/mod_oppricing_index.html.twig', 'templates/admin/mod_oppricing_script.html.twig',
    'templates/admin/mod_oppricing_settings.html.twig',
    'templates/email/mod_oppricing_alert.html.twig',
];
$paths = array_map(static fn ($path) => $module . $path, $files);
$source = [
    ...$paths, '.gitattributes', '.gitignore', 'bin/package.php', 'README.md', 'INSTALL.md', 'CONFIGURATION.md', 'PRICING.md',
    'COMPATIBILITY.md', 'UNINSTALL.md', 'RELEASE-CHECKLIST.md', 'change-log.md', 'plan.md', 'runbook.md',
    'tests/README.md', 'tests/prepare.php', 'tests/release.php', 'tests/native.sh', 'tests/fixtures.php', 'tests/integration.php', 'tests/sandbox.php',
    'tests/unit.php', 'tests/impact.php', 'tests/ui.cjs', 'tests/checkout-guard.php',
];
$archives = [
    "Oppricing-$version.zip" => $paths,
    "clientfence-openprovider-pricing-$version-source.zip" => $source,
];
$checksums = '';
foreach ($archives as $name => $entries) {
    $zip = new ZipArchive();
    $target = $dist . '/' . $name;
    if (is_link($target) || $zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Cannot create $name.");
    }
    sort($entries, SORT_STRING);
    foreach ($entries as $entry) {
        $src = $root . '/' . $entry;
        if (!is_file($src) || is_link($src) || realpath($src) !== $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry)
            || !$zip->addFile($src, $entry) || !$zip->setMtimeName($entry, 946684800)
            || !$zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
            throw new RuntimeException("Cannot package $entry.");
        }
    }
    if (!$zip->close() || $zip->open($target, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true || $zip->numFiles !== count($entries)) {
        throw new RuntimeException("Invalid archive $name.");
    }
    foreach ($entries as $index => $entry) {
        if ($zip->getNameIndex($index) !== $entry || $zip->getFromIndex($index) !== file_get_contents($root . '/' . $entry)) {
            throw new RuntimeException("Content verification failed on $entry.");
        }
    }
    $zip->close();
    $checksums .= hash_file('sha256', $target) . "  $name\n";
    echo 'Verified ' . count($entries) . " files in $name\n";
}
if (is_link($dist . '/SHA256SUMS') || file_put_contents($dist . '/SHA256SUMS', $checksums, LOCK_EX) !== strlen($checksums)) {
    throw new RuntimeException('Could not save checksums.');
}
echo $checksums;

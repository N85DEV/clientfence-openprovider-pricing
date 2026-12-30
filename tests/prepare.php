<?php

declare(strict_types=1);

/**
 * Generate a configuration only in a fresh, private copy of an official release.
 * The database must already have been seeded in a separate disposable server.
 */
$name = getenv('OPPRICING_TEST_DB');
$user = getenv('OPPRICING_TEST_USER');
if (PHP_SAPI !== 'cli' || getenv('OPPRICING_DISPOSABLE') !== 'yes'
    || !is_string($name) || !preg_match('/^oppricing_test_[0-9a-f]{8,16}$/D', $name)
    || !is_string($user) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $user)
    || !is_file('config-sample.php') || !is_file('load.php') || is_dir('install') || file_exists('config.php')
    || is_link('config.php') || file_exists('data/' . $name) || is_link('data')) {
    throw new RuntimeException('Use a fresh disposable release, a local socket user and the dedicated lab database.');
}
umask(0077);
$config = require getcwd() . '/config-sample.php';
$config['info']['salt'] = bin2hex(random_bytes(16));
$config['info']['instance_id'] = bin2hex(random_bytes(16));
$config['url'] = 'localhost/';
$config['security']['force_https'] = false;
$config['maintenance_mode'] = ['enabled' => true, 'allowed_urls' => [], 'allowed_ips' => []];
$config['db'] = ['driver' => 'pdo_mysql', 'host' => 'localhost', 'port' => 3306,
    'name' => $name, 'user' => $user, 'password' => ''];
$config['path_data'] = getcwd() . '/data/' . $name;
$config['twig']['cache'] = $config['path_data'] . '/cache';
if (!mkdir($config['path_data'], 0700, true)) {
    throw new RuntimeException('Cannot create a private data directory.');
}
$handle = fopen('config.php', 'xb');
$content = "<?php\nreturn " . var_export($config, true) . ";\n";
if (!$handle || fwrite($handle, $content) !== strlen($content) || !fclose($handle)) {
    throw new RuntimeException('The disposable configuration could not be written.');
}
echo "Prepared a private CLI-only test copy.\n";

<?php
/**
 * two-machines-router.php — stands in for nginx in front of one MODx docroot, for tests/two-machines.sh:
 * https, the tenant's name as the host, X-Tenant passed on, friendly URLs as ?q=.
 *
 *     php -S 127.0.0.1:<port> -t <docroot> tests/two-machines-router.php
 *
 * The suffix of the host is taken from TWO_MACHINES_HOST_SUFFIX, the environment of the server.
 */
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = 443;
$tenant = (string) ($_SERVER['HTTP_X_TENANT'] ?? '');
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = $tenant . (getenv('TWO_MACHINES_HOST_SUFFIX') ?: '');
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && !str_ends_with($path, '.php') && is_file($_SERVER['DOCUMENT_ROOT'] . $path)) {
    return false;
}
if (!isset($_GET['q'])) {
    $_GET['q'] = $_REQUEST['q'] = ltrim($path, '/');
}
chdir($_SERVER['DOCUMENT_ROOT']);
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';

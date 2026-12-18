<?php
/**
 * Make the generated Cocolis API v2 models loadable on PHP 7.1 to 7.3.
 *
 * The models of the generated client (OpenAPI Generator) declare typed properties,
 * which only exist since PHP 7.4, while this module supports PHP 7.1 and later.
 * This script removes the property types and leaves everything else untouched.
 * It can be run any number of times.
 *
 * Usage, after copying the Model directory of a newly generated client into
 * lib/cocolis-api-v2/Model:
 *
 *     php scripts/make-models-php71-compatible.php
 *
 * Then lint the result on the oldest supported PHP version:
 *
 *     docker run --rm -v "$PWD":/module php:7.1-cli sh -c \
 *         'find /module/lib -name "*.php" -exec php -l {} \; | grep -v "^No syntax errors"'
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

$directory = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__) . '/lib/cocolis-api-v2/Model';
$files = glob($directory . '/*.php');
if (empty($files)) {
    fwrite(STDERR, "No model found in $directory\n");
    exit(1);
}

$changed = 0;
foreach ($files as $file) {
    $code = file_get_contents($file);

    // "protected static array $openAPINullables" => "protected static $openAPINullables"
    $updated = preg_replace(
        '/^(\s*(?:public|protected|private)(?:\s+static)?)\s+(?!static\b)\??[A-Za-z_\\\\][A-Za-z0-9_\\\\|]*(\s+\$[A-Za-z_])/m',
        '$1$2',
        $code
    );
    $updated = str_replace(' * PHP version 7.4', ' * PHP version 7.1', $updated);

    if ($updated !== $code) {
        file_put_contents($file, $updated);
        $changed++;
    }
}

echo count($files) . " models checked, $changed updated\n";

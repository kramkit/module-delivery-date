<?php

declare(strict_types=1);

$usage = "Run from the Magento root.\n"
    . "php PATH/TO/Test/Integration/VerifyLumaAssets.php [Vendor/theme] [locale]\n"
    . "The defaults are Magento/luma and en_US. Checks standard, unbundled Luma assets without loading Magento.\n";

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ($argc === 2 && $argv[1] === '--help') {
    fwrite(STDOUT, $usage);
    exit(0);
}
if (PHP_VERSION_ID < 80200) {
    fwrite(STDERR, "Error · PHP 8.2 or newer is required.\n");
    exit(1);
}

$theme = $argv[1] ?? 'Magento/luma';
$locale = $argv[2] ?? 'en_US';
if ($argc > 3 || !preg_match('~^[A-Za-z][A-Za-z0-9_]*/[A-Za-z][A-Za-z0-9_-]*$~D', $theme)
    || !preg_match('/^[a-z]{2,3}_[A-Z]{2}$/D', $locale)
) {
    fwrite(STDERR, "Error · Expected an optional Vendor/theme and locale such as en_US.\n" . $usage);
    exit(1);
}
if (!is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Error · The current directory is not a Magento root (app/bootstrap.php is missing).\n" . $usage);
    exit(1);
}

$prefix = 'frontend/' . $theme . '/' . $locale . '/';
$directory = 'pub/static/' . $prefix;
$configFile = 'requirejs-config.js';
$mixins = [
    'KramKit_DeliveryDate/js/mixin/shipping',
    'KramKit_DeliveryDate/js/mixin/set-shipping-information',
    'KramKit_DeliveryDate/js/mixin/payload-extender',
];
$files = [$configFile];
foreach ($mixins as $mixin) {
    $files[] = $mixin . '.js';
}

$errors = [];
$contents = [];
foreach ($files as $file) {
    $content = @file_get_contents($directory . $file);
    if ($content === false || $content === '') {
        $errors[] = 'Missing, unreadable or empty static asset: ' . $directory . $file;
        continue;
    }
    $contents[$file] = $content;
}
if (isset($contents[$configFile])) {
    foreach ($mixins as $mixin) {
        if (!preg_match('~[\'"]' . preg_quote($mixin, '~') . '[\'"]\s*:\s*true\b~', $contents[$configFile])) {
            $errors[] = 'RequireJS configuration lacks an enabled delivery mixin: ' . $mixin;
        }
    }
}

$manifestPath = $directory . 'sri-hashes.json';
$manifestText = @file_get_contents($manifestPath);
$manifest = null;
if ($manifestText === false || $manifestText === '') {
    $errors[] = 'Missing, unreadable or empty integrity manifest: ' . $manifestPath;
} else {
    try {
        $manifest = json_decode($manifestText, false, 512, JSON_THROW_ON_ERROR);
        if (!$manifest instanceof stdClass) {
            $errors[] = 'Integrity manifest must be a JSON object: ' . $manifestPath;
            $manifest = null;
        }
    } catch (JsonException) {
        $errors[] = 'Invalid JSON integrity manifest: ' . $manifestPath;
    }
}
if ($manifest !== null) {
    foreach ($files as $file) {
        $key = $prefix . $file;
        $expected = $manifest->{$key} ?? null;
        if (!is_string($expected) || !preg_match('~^sha256-[A-Za-z0-9+/]{43}=$~D', $expected)) {
            $errors[] = 'Missing or invalid SHA-256 integrity entry: ' . $key;
            continue;
        }
        if (isset($contents[$file])) {
            $actual = 'sha256-' . base64_encode(hash('sha256', $contents[$file], true));
            if (!hash_equals($expected, $actual)) {
                $errors[] = 'Stale SHA-256 integrity entry for deployed asset: ' . $key;
            }
        }
    }
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, 'Error · ' . $error . "\n");
    }
    fwrite(STDERR, 'Rebuild static content in a clean deployment for ' . $theme . ' ' . $locale
        . ". Deploy matching RequireJS configuration, JavaScript and sri-hashes.json together, clear Magento caches,"
        . " then rerun this check. Do not disable integrity checks.\n");
    exit(1);
}

fwrite(STDOUT, 'Verified · ' . $theme . ' ' . $locale
    . " has all three enabled delivery mixins and matching SHA-256 integrity for requirejs-config.js and their JavaScript.\n");

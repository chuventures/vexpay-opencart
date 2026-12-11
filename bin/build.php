<?php

declare(strict_types=1);

// Builds the two OpenCart packages from this folder:
//   dist/vexpay.ocmod.zip      OpenCart 4.0.2+ (the name is the extension code OpenCart 4 installs it under)
//   dist/vexpay-oc3.ocmod.zip  OpenCart 3.0.4+ (files under upload/, install.xml at the root: OpenCart 3's
//                              installer manifest; OpenCart 4 reads install.json instead)
// Each zip holds its build's shell, its own copy of the shared PHP core and the shared shell logic (src/).
//
//   php bin/build.php [out dir]        build both
//   php bin/build.php --check [dir]    build, then fail unless each zip holds only its branch's layout

const ROOT = __DIR__ . '/..';

const BUILDS = [
    'oc4' => ['zip' => 'vexpay.ocmod.zip', 'shell' => ROOT . '/oc4', 'library' => 'system/library/vexpay/'],
    'oc3' => ['zip' => 'vexpay-oc3.ocmod.zip', 'shell' => ROOT . '/oc3', 'library' => 'upload/system/library/vexpay/'],
];

/**
 * OpenCart 3's installer copies only the zip's upload/ folder and refuses the whole zip, before copying
 * anything, when one entry there is outside its allowed folders: "The directory <name> is not allowed to
 * be written to!". The 4.x zip carries one such folder whose name tells the merchant which build to use,
 * so uploading it on OpenCart 3 fails with that name. OpenCart 4 just copies it into
 * extension/vexpay/upload/ (a text file, never loaded).
 */
const WRONG_BUILD_MARKER = 'upload/VEX-Pay-para-OpenCart-4--en-OpenCart-3-instala-vexpay-oc3.ocmod.zip/LEEME.txt';

const WRONG_BUILD_TEXT = "Este archivo (vexpay.ocmod.zip) es VEX Pay para OpenCart 4.0.2 o posterior.\n"
    . "En OpenCart 3 instala vexpay-oc3.ocmod.zip: https://docs.vexpay.app/opencart\n\n"
    . "This file (vexpay.ocmod.zip) is VEX Pay for OpenCart 4.0.2 or later.\n"
    . "On OpenCart 3 install vexpay-oc3.ocmod.zip: https://docs.vexpay.app/opencart\n";

/** What each branch's zip may hold (path prefixes) and must hold. */
const LAYOUT = [
    'oc4' => [
        'allowed' => ['install.json', WRONG_BUILD_MARKER, 'admin/controller/payment/', 'admin/language/', 'admin/view/template/payment/', 'catalog/controller/payment/', 'catalog/model/payment/', 'catalog/language/', 'catalog/view/template/payment/', 'system/library/vexpay/'],
        'required' => ['install.json', WRONG_BUILD_MARKER, 'admin/controller/payment/vexpay.php', 'catalog/controller/payment/vexpay.php', 'catalog/model/payment/vexpay.php', 'system/library/vexpay/src/autoload.php', 'system/library/vexpay/src/Gateway.php', 'system/library/vexpay/Core/Contract.php', 'system/library/vexpay/Shell/OpenCartStore.php'],
    ],
    'oc3' => [
        'allowed' => ['install.xml', 'upload/admin/controller/extension/payment/', 'upload/admin/language/', 'upload/admin/view/template/extension/payment/', 'upload/catalog/controller/extension/payment/', 'upload/catalog/model/extension/payment/', 'upload/catalog/language/', 'upload/catalog/view/theme/default/template/extension/payment/', 'upload/system/library/vexpay/'],
        'required' => ['install.xml', 'upload/admin/controller/extension/payment/vexpay.php', 'upload/catalog/controller/extension/payment/vexpay.php', 'upload/catalog/model/extension/payment/vexpay.php', 'upload/system/library/vexpay/src/autoload.php', 'upload/system/library/vexpay/src/Gateway.php', 'upload/system/library/vexpay/Core/Contract.php', 'upload/system/library/vexpay/Shell/OpenCartStore.php'],
    ],
];

/** @return array<string, string> zip path → file on disk */
function files_of(string $build): array
{
    $b = BUILDS[$build];
    $out = [];
    foreach ([[$b['shell'], ''], [ROOT . '/src', $b['library'] . 'src/']] as [$dir, $prefix]) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            // No dotfiles (the core copy's manifest stays in the repo).
            if (preg_match('#(^|/)\.#', $rel) === 1) {
                continue;
            }
            $out[$prefix . $rel] = $file->getPathname();
        }
    }
    ksort($out);

    return $out;
}

function build(string $build, string $outDir): string
{
    if (!is_dir($outDir) && !mkdir($outDir, 0777, true) && !is_dir($outDir)) {
        throw new RuntimeException("cannot create {$outDir}");
    }
    $path = $outDir . '/' . BUILDS[$build]['zip'];
    @unlink($path);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("cannot write {$path}");
    }
    foreach (files_of($build) as $name => $file) {
        $zip->addFile($file, $name);
        // Same bytes for the same sources: fixed dates.
        $zip->setMtimeName($name, 1735689600);
    }
    if ($build === 'oc4') {
        $zip->addFromString(WRONG_BUILD_MARKER, WRONG_BUILD_TEXT);
        $zip->setMtimeName(WRONG_BUILD_MARKER, 1735689600);
    }
    $zip->close();

    return $path;
}

/** @return list<string> one line per problem */
function check_zip(string $build, string $path): array
{
    $problems = [];
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return ["{$path}: not a zip"];
    }
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = (string) $zip->getNameIndex($i);
    }
    $zip->close();
    foreach ($names as $name) {
        $ok = false;
        foreach (LAYOUT[$build]['allowed'] as $allowed) {
            if ($name === $allowed || (str_ends_with($allowed, '/') && str_starts_with($name, $allowed))) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            $problems[] = "{$build}: {$name} is outside the OpenCart " . substr($build, 2) . ' layout';
        }
    }
    foreach (LAYOUT[$build]['required'] as $required) {
        if (!in_array($required, $names, true)) {
            $problems[] = "{$build}: {$required} missing";
        }
    }
    // The installer manifest names the same version as the VERSION file.
    $version = trim((string) file_get_contents(ROOT . '/VERSION'));
    $zip->open($path);
    if ($build === 'oc4' && in_array('install.json', $names, true)) {
        $found = json_decode((string) $zip->getFromName('install.json'), true)['version'] ?? null;
    } elseif ($build === 'oc3' && in_array('install.xml', $names, true)) {
        $xml = simplexml_load_string((string) $zip->getFromName('install.xml'));
        $found = $xml === false ? null : (string) $xml->version;
        if ($xml === false || (string) $xml->code !== 'vexpay') {
            $problems[] = 'oc3: install.xml must be an OCMOD manifest with code vexpay';
        }
    } else {
        $found = $version;
    }
    $zip->close();
    if ($found !== $version) {
        $problems[] = "{$build}: manifest version " . var_export($found, true) . " is not VERSION {$version}";
    }
    // No VCS folders or macOS/Python junk.
    foreach ($names as $name) {
        if (preg_match('#(^|/)(\.git|\.svn|\.hg|__pycache__|\.DS_Store|\._[^/]*)(/|$)#', $name) === 1) {
            $problems[] = "{$build}: {$name} is junk (VCS, .DS_Store, ._*, __pycache__)";
        }
    }

    return $problems;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $args = array_slice($argv, 1);
    $check = in_array('--check', $args, true);
    $args = array_values(array_filter($args, static fn ($a) => $a !== '--check'));
    $outDir = $args[0] ?? ROOT . '/dist';
    $problems = [];
    foreach (array_keys(BUILDS) as $build) {
        $path = build($build, $outDir);
        echo "built {$path}\n";
        if ($check) {
            $problems = array_merge($problems, check_zip($build, $path));
        }
    }
    if ($problems !== []) {
        fwrite(STDERR, implode("\n", $problems) . "\n");
        exit(1);
    }
    if ($check) {
        echo "both zips hold only their branch's layout\n";
    }
}

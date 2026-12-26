<?php
if (PHP_SAPI !== 'cli') exit;
// Check the actual distribution against the package's runtime and documentation files.
chdir(dirname(__DIR__));
$zip = new ZipArchive();
if ($zip->open($argv[1] ?? '') !== true) throw new RuntimeException('Cannot open release ZIP');
$expected = ['composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'CONTRIBUTING.md',
    'examples/README.md', 'examples/php/products.php', 'examples/wordpress/recent-posts-cache.php'];
foreach (['src', 'wordpress'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
        if ($file->isFile() && in_array($file->getExtension(), ['php', 'js'], true)) {
            $expected[] = $file->getPathname();
        }
    }
}
$actual = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    // Git adds directory entries; Composer writes only files.
    if (str_ends_with($name, '/') && $zip->statIndex($i)['size'] === 0) continue;
    $actual[] = $name;
}
sort($actual);
sort($expected);
if ($actual !== $expected) {
    throw new RuntimeException('Unexpected: ' . implode(', ', array_diff($actual, $expected))
        . '; missing: ' . implode(', ', array_diff($expected, $actual)));
}
foreach ($expected as $name) {
    if ($zip->getFromName($name) !== file_get_contents($name)) {
        throw new RuntimeException('Release file differs from source: ' . $name);
    }
}
$zip->close();
echo 'Release ZIP passed: ' . count($actual) . " files verified\n";

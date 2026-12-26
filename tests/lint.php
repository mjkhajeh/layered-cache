<?php
if (PHP_SAPI !== 'cli') exit;
foreach (['src', 'wordpress', 'examples', 'tests'] as $folder) {
    $files = new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $folder);
    foreach (new RecursiveIteratorIterator($files) as $file) {
        if ($file->getExtension() !== 'php') continue;
        passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()), $status);
        if ($status !== 0) exit($status);
    }
}

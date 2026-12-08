<?php
/** Independent early-loader and stop-latch tests against actual WordPress core. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$plugin = dirname(__DIR__);
$temporaryRoot = __DIR__ . '/tmp';
$runDirectory = $temporaryRoot . '/bootstrap-' . bin2hex(random_bytes(8));
if (!is_dir($temporaryRoot) && !mkdir($temporaryRoot, 0770, true)) { throw new RuntimeException('Cannot create test fixture root.'); }
file_put_contents($temporaryRoot . '/.htaccess', "Require all denied\n");
if (!mkdir($runDirectory, 0770)) { throw new RuntimeException('Cannot create test fixture directory.'); }

$remove = static function (string $path) use ($runDirectory): void {
    $base = str_replace('\\', '/', realpath($runDirectory) ?: $runDirectory);
    $resolved = str_replace('\\', '/', realpath($path) ?: $path);
    if ($resolved !== $base && strpos($resolved, $base . '/') !== 0) { throw new RuntimeException('Refusing cleanup outside this test fixture.'); }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $entry) {
        if ($entry->isLink() || !$entry->isDir()) { unlink($entry->getPathname()); }
        else { rmdir($entry->getPathname()); }
    }
    rmdir($path);
};
$run = static function (string $scenario, string $directory): array {
    $command = [PHP_BINARY, '-n', __DIR__ . '/bootstrap-child.php', $scenario, $directory];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    if (!is_resource($process)) { throw new RuntimeException('Cannot launch bootstrap child.'); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exitCode = proc_close($process);
    if (strpos($scenario, 'direct-') === 0) {
        if ($exitCode !== 0 || $stdout !== '' || $stderr !== '') { throw new RuntimeException($scenario . ': direct access was not blocked. ' . $stdout . $stderr); }
        return ['ok' => true, 'checks' => 1];
    }
    $result = json_decode($stdout, true);
    if ($exitCode !== 0 || !is_array($result) || empty($result['ok']) || $stderr !== '') { throw new RuntimeException($scenario . ': child failed. ' . $stdout . $stderr); }
    return $result;
};
$checks = 0;
$scenarios = ['no-config', 'disabled', 'emergency', 'latched', 'foreign-latch', 'bad-namespace', 'bad-version', 'bad-plugin-directory', 'missing-engine-files', 'malformed-config', 'absent-extension', 'guard-lifecycle', 'guard-symlink', 'direct-loader', 'direct-guard', 'persistent-writer', 'persistent-reader', 'persistent-force-and-cas', 'persistent-flush-isolation', 'persistent-outage', 'persistent-latched-reader', 'persistent-recover'];
$results = [];
try {
    foreach (['class-avan-cache-backend.php', 'class-avan-object-cache.php', 'object-cache-api.php'] as $file) {
        if (!is_readable($plugin . '/includes/' . $file)) { throw new RuntimeException('Build incomplete: ' . $file . ' is required for loader tests.'); }
    }
    foreach ($scenarios as $scenario) {
        $directory = $runDirectory . '/' . (strpos($scenario, 'persistent-') === 0 ? 'persistent-shared' : $scenario);
        if (!is_dir($directory)) { mkdir($directory, 0770); }
        $result = $run($scenario, $directory);
        $checks += $result['checks'];
        $results[$scenario] = $result;
    }
    echo json_encode(['ok' => true, 'checks' => $checks, 'scenarios' => count($results), 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} finally {
    $remove($runDirectory);
}

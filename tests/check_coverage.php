<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

if (!extension_loaded('pcov')) {
    fwrite(STDERR, "ERROR: pcov extension is required to run coverage checks.\n");
    exit(1);
}

$rootDir = realpath(__DIR__ . '/..');
if ($rootDir === false) {
    fwrite(STDERR, "ERROR: Unable to resolve project root.\n");
    exit(1);
}

$threshold = 95.0;
$fileThreshold = 80.0;

$tests = [];
$testIter = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS)
);
foreach ($testIter as $entry) {
    if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
        continue;
    }
    $path = $entry->getPathname();
    $relFromTests = str_replace('\\', '/', substr($path, strlen(__DIR__) + 1));
    if (str_starts_with($relFromTests, '.sub_')
        || str_contains($relFromTests, '/.sub_')
        || str_starts_with($relFromTests, 'output/')
        || str_contains($relFromTests, '/output/')
    ) {
        continue;
    }
    if (str_ends_with($entry->getFilename(), 'Test.phpt')) {
        $tests[] = $path;
    }
}
if ($tests === []) {
    fwrite(STDERR, "ERROR: No *Test.phpt files found.\n");
    exit(1);
}
sort($tests);

$covTmpDir = sys_get_temp_dir() . '/pwg_priv_cov_' . bin2hex(random_bytes(8));
if (!mkdir($covTmpDir, 0700, true) && !is_dir($covTmpDir)) {
    fwrite(STDERR, "ERROR: Unable to create temporary coverage directory.\n");
    exit(1);
}

$prependFile = $covTmpDir . '/pcov_collector.php';
$prependCode = <<<'PHP'
<?php
if (extension_loaded('pcov') && getenv('PWG_COV_OUT_DIR') !== false) {
    \pcov\start();
    register_shutdown_function(static function (): void {
        register_shutdown_function(static function (): void {
            \pcov\stop();
            $data = \pcov\collect(\pcov\all);
            $outDir = getenv('PWG_COV_OUT_DIR');
            if (is_string($outDir) && is_dir($outDir)) {
                $target = $outDir . '/' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.cov';
                $written = file_put_contents($target, serialize($data), LOCK_EX);
                if ($written === false) {
                    fwrite(STDERR, "ERROR: Failed to write PCOV coverage output to {$target}\n");
                }
            }
        });
    });
}
PHP;
if (file_put_contents($prependFile, $prependCode) === false) {
    fwrite(STDERR, "ERROR: Unable to write PCOV collector script.\n");
    exit(1);
}
@chmod($prependFile, 0600);

$cleanup = static function () use ($covTmpDir): void {
    if (!is_dir($covTmpDir)) {
        return;
    }
    foreach (glob($covTmpDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($covTmpDir);
};
register_shutdown_function($cleanup);

$failures = [];
foreach ($tests as $testFile) {
    $cmd = [
        PHP_BINARY,
        '-d', 'variables_order=EGPCS',
        '-d', 'pcov.enabled=1',
        '-d', 'pcov.directory=' . $rootDir,
        '-d', 'auto_prepend_file=' . $prependFile,
        $testFile,
    ];
    $env = array_merge($_ENV, [
        'PWG_COV_OUT_DIR' => $covTmpDir,
        'PWG_COV_PREPEND' => $prependFile,
    ]);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $rootDir, $env);
    if (!is_resource($proc)) {
        $failures[] = basename($testFile) . ': failed to spawn';
        continue;
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    if ($rc !== 0) {
        $failures[] = basename($testFile) . " (exit {$rc}):\n{$stdout}\n{$stderr}";
        fwrite(STDOUT, 'F');
    } else {
        fwrite(STDOUT, '.');
    }
}
fwrite(STDOUT, "\n\n");

if ($failures !== []) {
    foreach ($failures as $fail) {
        fwrite(STDERR, "[FAIL] {$fail}\n");
    }
    exit(1);
}

$rootEntryFiles = ['get.php', 'main.inc.php', 'maintain.class.php', 'admin.php'];
$productionFiles = [];
$resolvedEntries = [];
foreach ($rootEntryFiles as $entryRel) {
    $resolved = realpath($rootDir . '/' . $entryRel);
    if ($resolved === false) {
        fwrite(STDERR, "ERROR: Expected production entrypoint missing: {$entryRel}\n");
        exit(1);
    }
    $resolvedEntries[$entryRel] = $resolved;
    $productionFiles[] = $resolved;
}
$realGetPhp = $resolvedEntries['get.php'];
$realMainInc = $resolvedEntries['main.inc.php'];

$includeDir = $rootDir . '/include';
if (!is_dir($includeDir)) {
    fwrite(STDERR, "ERROR: Production include directory not found: {$includeDir}\n");
    exit(1);
}
$includeIter = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($includeDir, FilesystemIterator::SKIP_DOTS)
);
$includeCount = 0;
foreach ($includeIter as $entry) {
    if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
        continue;
    }
    if (!str_ends_with($entry->getFilename(), '.php')) {
        continue;
    }
    $realInc = realpath($entry->getPathname());
    if ($realInc === false) {
        fwrite(STDERR, "ERROR: Unable to resolve production file: {$entry->getPathname()}\n");
        exit(1);
    }
    $productionFiles[] = $realInc;
    $includeCount++;
}
if ($includeCount === 0) {
    fwrite(STDERR, "ERROR: No production PHP files discovered under include/.\n");
    exit(1);
}
$productionFiles = array_values(array_unique($productionFiles));
sort($productionFiles);

/** @var array<string, array<int, int>> $merged */
$merged = [];
foreach ($productionFiles as $f) {
    $merged[$f] = [];
}

$covFiles = glob($covTmpDir . '/*.cov');
if (!is_array($covFiles) || count($covFiles) < count($tests)) {
    $foundCount = is_array($covFiles) ? count($covFiles) : 0;
    fwrite(STDERR, sprintf(
        "ERROR: Expected at least %d coverage artifact(s) from %d test suite(s), found %d.\n",
        count($tests),
        count($tests),
        $foundCount
    ));
    exit(1);
}
sort($covFiles);

$subPrefix = $rootDir . '/tests/.sub_';
$covErrors = [];
foreach ($covFiles as $covFile) {
    $raw = @file_get_contents($covFile);
    if (!is_string($raw) || $raw === '') {
        $covErrors[] = basename($covFile) . ': failed to read coverage data';
        continue;
    }
    $data = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($data)) {
        $covErrors[] = basename($covFile) . ': failed to unserialize coverage data';
        continue;
    }
    foreach ($data as $filePath => $lines) {
        if (!is_string($filePath) || !is_array($lines)) {
            continue;
        }
        $real = realpath($filePath) ?: $filePath;
        if (!isset($merged[$real]) && str_starts_with($filePath, $subPrefix)) {
            if (basename($filePath) === 'get.php') {
                $real = $realGetPhp;
            } elseif (basename($filePath) === 'main.inc.php') {
                $real = $realMainInc;
            }
        }
        if (!isset($merged[$real])) {
            continue;
        }
        foreach ($lines as $lineNo => $state) {
            if (!is_int($lineNo)) {
                continue;
            }
            $prev = $merged[$real][$lineNo] ?? null;
            if ($prev === 1 || $state === 1) {
                $merged[$real][$lineNo] = 1;
            } elseif ($prev === null && $state === -1) {
                $merged[$real][$lineNo] = -1;
            }
        }
    }
}

if ($covErrors !== []) {
    foreach ($covErrors as $err) {
        fwrite(STDERR, "ERROR: Coverage artifact failure: {$err}\n");
    }
    exit(1);
}

$verboseMissed = in_array('--verbose-missed', $argv ?? [], true);
$totalCovered = 0;
$totalExecutable = 0;
$unloadedFiles = [];
$belowFileFloor = [];
$rows = [];

foreach ($merged as $file => $lines) {
    $rel = str_replace($rootDir . '/', '', $file);
    $covered = 0;
    $executable = 0;
    $missedLines = [];
    foreach ($lines as $lineNo => $state) {
        $executable++;
        if ($state === 1) {
            $covered++;
        } else {
            $missedLines[] = $lineNo;
        }
    }
    if ($executable === 0) {
        $pct = 0.0;
        $unloadedFiles[] = $rel;
    } else {
        $pct = ($covered / $executable) * 100.0;
        if ($pct < $fileThreshold) {
            $belowFileFloor[] = sprintf('%s (%.2f%% < %.1f%%)', $rel, $pct, $fileThreshold);
        }
    }
    $totalCovered += $covered;
    $totalExecutable += $executable;
    $rows[] = [
        'file' => $rel,
        'pct' => $pct,
        'covered' => $covered,
        'executable' => $executable,
        'missed' => $missedLines,
    ];
}

usort($rows, static fn (array $a, array $b): int => $a['pct'] <=> $b['pct']);

fwrite(STDOUT, sprintf("%-38s %8s %12s   %s\n", 'File', 'Cov %', 'Lines', 'Sample Missed'));
fwrite(STDOUT, str_repeat('-', 84) . "\n");
foreach ($rows as $r) {
    if ($r['executable'] === 0) {
        $missedSample = '[UNLOADED]';
    } else {
        $limit = $verboseMissed ? 999 : 10;
        $missedSample = implode(',', array_slice($r['missed'], 0, $limit));
        if (count($r['missed']) > $limit) {
            $missedSample .= ',...';
        }
    }
    fwrite(STDOUT, sprintf(
        "%-38s %7.2f%% %5d/%-6d %s\n",
        $r['file'],
        $r['pct'],
        $r['covered'],
        $r['executable'],
        $missedSample
    ));
}

$aggregatePct = $totalExecutable > 0 ? ($totalCovered / $totalExecutable) * 100.0 : 0.0;
fwrite(STDOUT, str_repeat('-', 84) . "\n");
fwrite(STDOUT, sprintf(
    "%-38s %7.2f%% %5d/%-6d (threshold: %.1f%%, per-file: %.1f%%)\n",
    'TOTAL',
    $aggregatePct,
    $totalCovered,
    $totalExecutable,
    $threshold,
    $fileThreshold
));

$failed = false;
if ($unloadedFiles !== []) {
    fwrite(STDERR, "ERROR: Unloaded production file(s) with 0 executable lines collected: " . implode(', ', $unloadedFiles) . "\n");
    $failed = true;
}
if ($belowFileFloor !== []) {
    fwrite(STDERR, "ERROR: File(s) below minimum per-file coverage floor: " . implode(', ', $belowFileFloor) . "\n");
    $failed = true;
}
if ($aggregatePct < $threshold) {
    fwrite(STDERR, sprintf("ERROR: Coverage %.2f%% is below minimum required %.1f%%.\n", $aggregatePct, $threshold));
    $failed = true;
}
if ($failed) {
    exit(1);
}

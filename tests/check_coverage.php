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
$tests = glob(__DIR__ . '/*Test.phpt');
if (!is_array($tests) || $tests === []) {
    fwrite(STDERR, "ERROR: No *Test.phpt files found.\n");
    exit(1);
}
sort($tests);

$covTmpDir = sys_get_temp_dir() . '/pwg_priv_cov_' . bin2hex(random_bytes(5));
mkdir($covTmpDir, 0755, true);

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
                @file_put_contents(
                    $outDir . '/' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.cov',
                    serialize($data)
                );
            }
        });
    });
}
PHP;
file_put_contents($prependFile, $prependCode);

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

$realGetPhp = realpath($rootDir . '/get.php') ?: ($rootDir . '/get.php');
$realMainInc = realpath($rootDir . '/main.inc.php') ?: ($rootDir . '/main.inc.php');

$productionFiles = [
    $realGetPhp,
    $realMainInc,
    realpath($rootDir . '/maintain.class.php') ?: ($rootDir . '/maintain.class.php'),
    realpath($rootDir . '/admin.php') ?: ($rootDir . '/admin.php'),
];
foreach (glob($rootDir . '/include/*.php') ?: [] as $incFile) {
    $realInc = realpath($incFile);
    if ($realInc !== false) {
        $productionFiles[] = $realInc;
    }
}
sort($productionFiles);

/** @var array<string, array<int, int>> $merged */
$merged = [];
foreach ($productionFiles as $f) {
    $merged[$f] = [];
}

$subPrefix = $rootDir . '/tests/.sub_';
foreach (glob($covTmpDir . '/*.cov') ?: [] as $covFile) {
    $raw = @file_get_contents($covFile);
    if (!is_string($raw)) {
        continue;
    }
    $data = @unserialize($raw);
    if (!is_array($data)) {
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

$verboseMissed = in_array('--verbose-missed', $argv ?? [], true);
$totalCovered = 0;
$totalExecutable = 0;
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
    $pct = $executable > 0 ? ($covered / $executable) * 100.0 : 100.0;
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
    $limit = $verboseMissed ? 999 : 10;
    $missedSample = implode(',', array_slice($r['missed'], 0, $limit));
    if (count($r['missed']) > $limit) {
        $missedSample .= ',...';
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
    "%-38s %7.2f%% %5d/%-6d (threshold: %.1f%%)\n",
    'TOTAL',
    $aggregatePct,
    $totalCovered,
    $totalExecutable,
    $threshold
));

if ($aggregatePct < $threshold) {
    fwrite(STDERR, sprintf("ERROR: Coverage %.2f%% is below minimum required %.1f%%.\n", $aggregatePct, $threshold));
    exit(1);
}

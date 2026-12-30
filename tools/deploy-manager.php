#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Quizite Deployment Manager CLI (PHP 8.2+, zero external dependencies).
 * Manages declarative multi-target packaging, preflight checks, and isolated contract verification.
 *
 * Usage:
 *   php tools/deploy-manager.php list
 *   php tools/deploy-manager.php doctor [php-host|cf-static|all]
 *   php tools/deploy-manager.php build <php-host|cf-static|all>
 *   php tools/deploy-manager.php verify <php-host|cf-static|all>
 *   php tools/deploy-manager.php clean [php-host|cf-static|all]
 *   php tools/deploy-manager.php deploy-guide <php-host|cf-static>
 */

final class QuiziteDeployManager
{
    private string $rootDir;
    /** @var array<string, mixed> */
    private array $registry;

    public function __construct(string $rootDir)
    {
        $this->rootDir = rtrim($rootDir, "/\\");
        $registryPath = $this->rootDir . '/deploy/targets.json';
        if (!is_file($registryPath)) {
            throw new RuntimeException('Missing target registry: deploy/targets.json');
        }

        $decoded = json_decode((string) file_get_contents($registryPath), true);
        if (!is_array($decoded) || empty($decoded['targets']) || !is_array($decoded['targets'])) {
            throw new RuntimeException('Invalid target registry in deploy/targets.json');
        }

        $this->registry = $decoded;
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $arg = $argv[2] ?? 'all';

        return match ($command) {
            'list', 'status' => $this->cmdList(),
            'doctor'         => $this->cmdDoctor($arg),
            'build'          => $this->cmdBuild($arg),
            'verify'         => $this->cmdVerify($arg),
            'clean'          => $this->cmdClean($arg),
            'deploy-guide'   => $this->cmdDeployGuide($argv[2] ?? ''),
            'help', '-h', '--help' => $this->cmdHelp(),
            default          => $this->fail("Unknown command: {$command}. Run with 'help' for usage."),
        };
    }

    private function cmdHelp(): int
    {
        $targets = implode('|', array_keys($this->registry['targets']));
        echo "Quizite Deployment Manager (PHP " . PHP_VERSION . ")\n\n";
        echo "Commands:\n";
        echo "  list                       Show registered targets, build status, and privacy profiles\n";
        echo "  doctor [{$targets}|all]    Run read-only preflight checks (PHP lint, bank validation, privacy)\n";
        echo "  build <{$targets}|all>     Stage clean allowlisted build bundle(s) into dist/<target>/\n";
        echo "  verify <{$targets}|all>    Run isolated contract and integrity verification on built bundle(s)\n";
        echo "  clean [{$targets}|all]     Remove staged dist/<target>/ build folder(s)\n";
        echo "  deploy-guide <{$targets}>  Print manual deployment steps (never pushes automatically)\n";
        return 0;
    }

    private function cmdList(): int
    {
        $git = $this->getGitInfo();
        echo "=== Quizite Deployment Targets ===\n";
        echo "Repository: branch={$git['branch']} sha={$git['sha']}\n\n";

        foreach ($this->registry['targets'] as $id => $target) {
            $outDir = $this->rootPath((string) $target['outputDir']);
            $manifestPath = $outDir . '/deploy-manifest.json';
            $status = 'NOT BUILT';
            $builtMeta = '';

            if (is_file($manifestPath)) {
                $manifest = json_decode((string) file_get_contents($manifestPath), true);
                if (is_array($manifest)) {
                    $fresh = $this->isBuildFresh($target, $outDir, $manifest);
                    $status = $fresh ? 'BUILT (fresh)' : 'BUILT (stale — rebuild recommended)';
                    $fileCount = is_array($manifest['files'] ?? null) ? count($manifest['files']) : 0;
                    $builtAt = (string) ($manifest['builtAtUtc'] ?? 'unknown');
                    $builtMeta = " | {$fileCount} files | built {$builtAt}";
                }
            }

            $caps = $target['runtime']['capabilities'] ?? [];
            $keys = !empty($caps['keysHiddenFromClient']) ? 'hidden on server' : 'exposed in browser (waiver)';
            $auth = !empty($caps['serverAuthoritative']) ? 'server clock/state' : 'browser clock/localStorage';

            echo "- {$id} [{$target['role']}]\n";
            echo "    Label   : {$target['label']}\n";
            echo "    Status  : {$status}{$builtMeta}\n";
            echo "    Output  : {$target['outputDir']}\n";
            echo "    Security: keys {$keys}; {$auth}\n";
            if (!empty($target['privacyWaivers'])) {
                echo "    Waivers : " . implode('; ', $target['privacyWaivers']) . "\n";
            }
            echo "\n";
        }

        return 0;
    }

    private function cmdDoctor(string $targetArg): int
    {
        $targets = $this->resolveTargets($targetArg);
        if ($targets === null) {
            return 1;
        }

        $errors = 0;
        $warnings = 0;

        echo "=== Quizite Deployment Doctor ===\n";
        echo "PHP CLI: " . PHP_VERSION . ' (' . PHP_OS_FAMILY . ")\n";
        if (version_compare(PHP_VERSION, '8.2.0', '<')) {
            echo "[FAIL] PHP 8.2+ is required.\n";
            $errors++;
        } elseif (version_compare(PHP_VERSION, '8.3.0', '<')) {
            echo "[WARN] PHP 8.2 security support ends 31 Dec 2026; local XAMPP 8.2 is supported, hosted Docker uses PHP 8.3.\n";
            $warnings++;
        } else {
            echo "[OK]   PHP version meets 8.2+ requirement.\n";
        }

        $pdoDrivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
        echo "[INFO] PDO drivers: " . (empty($pdoDrivers) ? 'none' : implode(', ', $pdoDrivers)) . "\n";

        // Validate canonical bank
        $bankRel = (string) ($this->registry['canonicalBank'] ?? 'api/data/questions.json');
        $bankCheck = $this->validateQuestionBank($this->rootPath($bankRel));
        if (!$bankCheck['ok']) {
            echo "[FAIL] Canonical bank ({$bankRel}): {$bankCheck['error']}\n";
            $errors++;
        } else {
            echo "[OK]   Canonical bank ({$bankRel}): {$bankCheck['total']} unique items ({$bankCheck['mcq']} MCQ, {$bankCheck['identification']} identification).\n";
        }

        // Check private source directories not included in allowlists
        foreach ((array) ($this->registry['privateSourcePaths'] ?? []) as $privateRel) {
            if (file_exists($this->rootPath((string) $privateRel))) {
                echo "[INFO] Private/local path present in workspace ({$privateRel}); excluded by strict build allowlists.\n";
            }
        }

        // Per-target checks
        $nodeBin = $this->findExecutable('node');
        foreach ($targets as $id) {
            $target = $this->registry['targets'][$id];
            echo "\n--- Target: {$id} ({$target['role']}) ---\n";

            foreach ($target['copyMap'] as $entry) {
                $src = $this->rootPath((string) $entry['from']);
                if (!is_file($src)) {
                    echo "[FAIL] Missing source file: {$entry['from']}\n";
                    $errors++;
                }
            }
            echo "[OK]   Allowlist sources checked (" . count($target['copyMap']) . " entries).\n";

            if ($id === 'php-host') {
                $phpFiles = [];
                foreach ($target['copyMap'] as $entry) {
                    if (str_ends_with((string) $entry['from'], '.php')) {
                        $phpFiles[] = (string) $entry['from'];
                    }
                }
                foreach (array_unique($phpFiles) as $relPhp) {
                    $lint = $this->runProcess([PHP_BINARY, '-l', $this->rootPath($relPhp)]);
                    if ($lint['exitCode'] !== 0) {
                        echo "[FAIL] PHP syntax error in {$relPhp}: {$lint['output']}\n";
                        $errors++;
                    }
                }
                echo "[OK]   PHP syntax lint passed (" . count($phpFiles) . " PHP files).\n";
            }

            if ($id === 'cf-static') {
                if ($nodeBin !== null) {
                    foreach (['assets/js/api-client.js', 'assets/js/static-engine.js', 'assets/js/app.js'] as $jsRel) {
                        $check = $this->runProcess([$nodeBin, '--check', $this->rootPath($jsRel)]);
                        if ($check['exitCode'] !== 0) {
                            echo "[FAIL] JS syntax error in {$jsRel}: {$check['output']}\n";
                            $errors++;
                        }
                    }
                    echo "[OK]   JS syntax checks passed via Node.\n";
                } else {
                    echo "[WARN] Node.js not found on PATH; JS syntax and automated cf-static parity execution will be skipped.\n";
                    $warnings++;
                }
                echo "[WARN] Static preview waiver: answer keys are loaded client-side and exam clock uses browser time (S24/Q03/R12).\n";
                $warnings++;
            }
        }

        echo "\nDoctor summary: {$errors} error(s), {$warnings} warning(s).\n";
        return $errors === 0 ? 0 : 1;
    }

    private function cmdBuild(string $targetArg): int
    {
        $targets = $this->resolveTargets($targetArg);
        if ($targets === null) {
            return 1;
        }

        $git = $this->getGitInfo();

        foreach ($targets as $id) {
            $target = $this->registry['targets'][$id];
            $outDir = $this->rootPath((string) $target['outputDir']);

            echo "Building target '{$id}' -> {$target['outputDir']} ...\n";

            if (is_dir($outDir)) {
                $this->removeDirectory($outDir);
            }
            $this->ensureDirectory($outDir);

            /** @var array<string, string> $fileHashes */
            $fileHashes = [];

            foreach ($target['copyMap'] as $entry) {
                $src = $this->rootPath((string) $entry['from']);
                $relDest = ltrim(str_replace('\\', '/', (string) $entry['to']), '/');
                $dest = $outDir . '/' . $relDest;

                if (!is_file($src)) {
                    return $this->fail("Missing source file for '{$id}': {$entry['from']}");
                }

                $this->ensureDirectory(dirname($dest));
                $bytes = (string) file_get_contents($src);

                if (($entry['eol'] ?? null) === 'lf') {
                    $bytes = str_replace("\r\n", "\n", $bytes);
                }

                if (file_put_contents($dest, $bytes) === false) {
                    return $this->fail("Failed writing staged file: {$relDest}");
                }

                if (!empty($entry['executable'])) {
                    @chmod($dest, 0755);
                }

                $fileHashes[$relDest] = hash('sha256', $bytes);
            }

            // Generate target-specific runtime-config.js
            $runtimeRel = ltrim(str_replace('\\', '/', (string) $target['generatedRuntimeConfig']), '/');
            $runtimeDest = $outDir . '/' . $runtimeRel;
            $this->ensureDirectory(dirname($runtimeDest));
            $runtimeJs = $this->renderRuntimeConfigJs($id, (array) $target['runtime']);
            if (file_put_contents($runtimeDest, $runtimeJs) === false) {
                return $this->fail("Failed writing generated {$runtimeRel}");
            }
            $fileHashes[$runtimeRel] = hash('sha256', $runtimeJs);

            // Verify no forbidden paths exist in output
            foreach ((array) ($target['forbiddenInOutput'] ?? []) as $forbidden) {
                if (file_exists($outDir . '/' . ltrim((string) $forbidden, '/'))) {
                    return $this->fail("Build safety failure: forbidden path '{$forbidden}' found in {$target['outputDir']}");
                }
            }

            ksort($fileHashes);

            $manifest = [
                'schemaVersion'  => 1,
                'target'         => $id,
                'role'           => $target['role'],
                'builtAtUtc'     => gmdate('c'),
                'gitBranch'      => $git['branch'],
                'gitSha'         => $git['sha'],
                'privacyWaivers' => $target['privacyWaivers'] ?? [],
                'fileCount'      => count($fileHashes),
                'files'          => $fileHashes,
            ];

            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            if (file_put_contents($outDir . '/deploy-manifest.json', $manifestJson) === false) {
                return $this->fail("Failed writing deploy-manifest.json for '{$id}'");
            }

            echo "[OK]   Built '{$id}' ({$manifest['fileCount']} files + deploy-manifest.json).\n";
        }

        return 0;
    }

    private function cmdVerify(string $targetArg): int
    {
        $targets = $this->resolveTargets($targetArg);
        if ($targets === null) {
            return 1;
        }

        $failed = false;

        foreach ($targets as $id) {
            $target = $this->registry['targets'][$id];
            $outDir = $this->rootPath((string) $target['outputDir']);
            echo "\n=== Verifying target: {$id} ===\n";

            if (!is_dir($outDir) || !is_file($outDir . '/deploy-manifest.json')) {
                echo "[FAIL] Target '{$id}' is not built yet. Run: php tools/deploy-manager.php build {$id}\n";
                $failed = true;
                continue;
            }

            if (!$this->verifyManifestAndExclusions($target, $outDir)) {
                $failed = true;
                continue;
            }

            if ($id === 'php-host') {
                if (!$this->verifyPhpHostRuntime($outDir)) {
                    $failed = true;
                }
            } elseif ($id === 'cf-static') {
                if (!$this->verifyStaticBundle($outDir)) {
                    $failed = true;
                }
            }
        }

        echo "\n" . ($failed ? 'Verification FAILED.' : 'All selected target verifications PASSED.') . "\n";
        return $failed ? 1 : 0;
    }

    private function cmdClean(string $targetArg): int
    {
        $targets = $this->resolveTargets($targetArg);
        if ($targets === null) {
            return 1;
        }

        foreach ($targets as $id) {
            $outDir = $this->rootPath((string) $this->registry['targets'][$id]['outputDir']);
            if (is_dir($outDir)) {
                $this->removeDirectory($outDir);
                echo "[OK]   Removed {$this->registry['targets'][$id]['outputDir']}\n";
            } else {
                echo "[INFO] Already clean: {$this->registry['targets'][$id]['outputDir']}\n";
            }
        }

        return 0;
    }

    private function cmdDeployGuide(string $targetId): int
    {
        if ($targetId === '' || !isset($this->registry['targets'][$targetId])) {
            $valid = implode(', ', array_keys($this->registry['targets']));
            return $this->fail("Specify one target ({$valid}) for deploy-guide.");
        }

        $target = $this->registry['targets'][$targetId];
        echo "=== Manual Deploy Guide: {$targetId} ({$target['role']}) ===\n";
        echo "Bundle directory: {$target['outputDir']}\n";
        echo "Reminder: deploy-manager never publishes or incurs hosting costs automatically.\n\n";

        if ($targetId === 'php-host') {
            echo "1. Local Windows XAMPP:\n";
            echo "   - The repo root runs directly on XAMPP PHP 8.2+ (default mode is php-host).\n";
            echo "   - Or copy {$target['outputDir']}/ into a clean htdocs subfolder (Apache honors .htaccess deny rules).\n\n";
            echo "2. Container PHP Host (Railway / Render / Fly.io):\n";
            echo "   - Option A (GitHub Auto-Deploy): Connect branch 'early-deployment'; the root multi-stage\n";
            echo "     Dockerfile runs 'php tools/deploy-manager.php build php-host' automatically.\n";
            echo "   - Option B (Local Bundle Deploy): Run 'build php-host' + 'verify php-host', then deploy {$target['outputDir']}/.\n";
            echo "   - Persistence note: container disks reset on redeploy. Mount a persistent volume at\n";
            echo "     QUIZITE_DATA_DIR=/var/lib/quizite-data OR set QUIZITE_DB_ENABLED=1 with QUIZITE_DB_*\n";
            echo "     (and run api/sql/schema.sql on your managed MySQL/MariaDB database).\n\n";
            echo "3. Shared PHP Hosting (Apache 2.4+):\n";
            echo "   - Upload the contents of {$target['outputDir']}/ (excluding Dockerfile/entrypoint.sh) to public_html.\n";
            echo "   - Confirm Apache honors .htaccess so /api/data/questions.json returns HTTP 403.\n";
        } elseif ($targetId === 'cf-static') {
            echo "Privacy Waiver Notice (cf-static):\n";
            foreach ((array) ($target['privacyWaivers'] ?? []) as $waiver) {
                echo "  - {$waiver}\n";
            }
            echo "\nSteps to publish static preview on Cloudflare Pages:\n";
            echo "1. Option A (GitHub Auto-Deploy in Cloudflare Pages):\n";
            echo "   - Connect branch 'early-deployment'\n";
            echo "   - Build command:          node tools/build-cf-static.mjs\n";
            echo "   - Build output directory: {$target['outputDir']}\n";
            echo "2. Option B (Direct Upload from your PC):\n";
            echo "   - Run: php tools/deploy-manager.php build cf-static && php tools/deploy-manager.php verify cf-static\n";
            echo "   - Cloudflare Dashboard -> Workers & Pages -> Create -> Pages -> Direct Upload -> '{$target['outputDir']}'.\n";
            echo "3. Option C (Wrangler CLI, if Node/Wrangler is installed):\n";
            echo "   - npx wrangler pages deploy {$target['outputDir']} --project-name=quizite-preview\n";
        }

        return 0;
    }

    /** @param array<string, mixed> $target */
    private function verifyManifestAndExclusions(array $target, string $outDir): bool
    {
        $manifest = json_decode((string) file_get_contents($outDir . '/deploy-manifest.json'), true);
        if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
            echo "[FAIL] Invalid deploy-manifest.json.\n";
            return false;
        }

        foreach ($manifest['files'] as $rel => $expectedHash) {
            $path = $outDir . '/' . ltrim((string) $rel, '/');
            if (!is_file($path)) {
                echo "[FAIL] Missing staged file from manifest: {$rel}\n";
                return false;
            }
            $actual = hash_file('sha256', $path);
            if ($actual !== $expectedHash) {
                echo "[FAIL] Checksum mismatch in staged bundle: {$rel}\n";
                return false;
            }
        }

        foreach ((array) ($target['forbiddenInOutput'] ?? []) as $forbidden) {
            if (file_exists($outDir . '/' . ltrim((string) $forbidden, '/'))) {
                echo "[FAIL] Forbidden path leaked into output: {$forbidden}\n";
                return false;
            }
        }

        echo "[OK]   Manifest checksums verified (" . count($manifest['files']) . " files) and forbidden paths absent.\n";
        return true;
    }

    private function verifyPhpHostRuntime(string $outDir): bool
    {
        // Snapshot repo seed hashes to prove zero mutation during verification
        $seedPaths = [
            'api/data/questions.json',
            'api/data/preferences.json',
            'api/data/runs.json',
        ];
        $preSeedHashes = [];
        foreach ($seedPaths as $rel) {
            $preSeedHashes[$rel] = hash_file('sha256', $this->rootPath($rel));
        }

        // Confirm Apache deny rules exist in staged bundle
        foreach (['.htaccess', 'api/data/.htaccess', 'api/includes/.htaccess', 'api/sql/.htaccess', 'Dockerfile'] as $required) {
            if (!is_file($outDir . '/' . $required)) {
                echo "[FAIL] Missing required php-host packaging file: {$required}\n";
                return false;
            }
        }
        echo "[OK]   php-host packaging and Apache deny rules present.\n";

        $port = $this->findFreePort();
        if ($port === null) {
            echo "[FAIL] Could not allocate a local ephemeral port.\n";
            return false;
        }

        $tempDataDir = sys_get_temp_dir() . '/quizite_verify_php_' . bin2hex(random_bytes(4));
        $this->ensureDirectory($tempDataDir);

        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['QUIZITE_DATA_DIR'] = $tempDataDir;
        $env['QUIZITE_DB_ENABLED'] = '0';
        $env['QUIZITE_ALLOW_TEST_CLOCK'] = '1';
        $env['QUIZITE_ALLOW_TEST_HOOKS'] = '1';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $outDir],
            $descriptors,
            $pipes,
            $outDir,
            $env
        );

        if (!is_resource($proc)) {
            $this->removeDirectory($tempDataDir);
            echo "[FAIL] Could not launch isolated PHP server.\n";
            return false;
        }

        $baseUrl = "http://127.0.0.1:{$port}";
        $cookie = '';

        try {
            if (!$this->waitForPort('127.0.0.1', $port, 3000)) {
                echo "[FAIL] Isolated PHP server did not become ready on port {$port}.\n";
                return false;
            }

            // 1. GET /index.php
            $home = $this->httpRequest('GET', "{$baseUrl}/index.php", null, $cookie);
            if ($home['status'] !== 200 || !str_contains($home['body'], 'SP 301') || !str_contains($home['body'], 'api-client.js')) {
                echo "[FAIL] GET /index.php failed (HTTP {$home['status']}).\n";
                return false;
            }
            if ($home['cookie'] !== '') {
                $cookie = $home['cookie'];
            }
            echo "[OK]   GET /index.php returned HTTP 200 HTML shell.\n";

            // 2. GET /api/preferences.php (pure read must NOT write preferences.json)
            $prefsGet = $this->httpJson('GET', "{$baseUrl}/api/preferences.php", null, $cookie);
            if ($prefsGet['status'] !== 200 || empty($prefsGet['json']['ok'])) {
                echo "[FAIL] GET /api/preferences.php failed (HTTP {$prefsGet['status']}).\n";
                return false;
            }
            if (file_exists($tempDataDir . '/preferences.json')) {
                echo "[FAIL] Pure GET /api/preferences.php unexpectedly created preferences.json on disk.\n";
                return false;
            }
            echo "[OK]   GET /api/preferences.php succeeded without read-side writes.\n";

            // 3. POST /api/preferences.php (explicit write goes ONLY to tempDataDir)
            $prefsPost = $this->httpJson('POST', "{$baseUrl}/api/preferences.php", ['examSecondsPerQuestion' => 45], $cookie);
            if (
                $prefsPost['status'] !== 200
                || empty($prefsPost['json']['ok'])
                || (int) ($prefsPost['json']['preferences']['examSecondsPerQuestion'] ?? 0) !== 45
                || !is_file($tempDataDir . '/preferences.json')
            ) {
                echo "[FAIL] POST /api/preferences.php did not persist cleanly to isolated QUIZITE_DATA_DIR.\n";
                return false;
            }
            echo "[OK]   POST /api/preferences.php persisted to isolated temp store.\n";

            // 4. B07 Authoring: standalone + subject banks, draft exclusion, preview, validation, aliases/strict-case, immutable revision & archiving
            $banks0 = $this->httpJson('GET', "{$baseUrl}/api/banks.php", null, $cookie);
            if ($banks0['status'] !== 200 || empty($banks0['json']['ok']) || (int) ($banks0['json']['banks'][0]['publishedCount'] ?? 0) !== 25) {
                echo "[FAIL] GET /api/banks.php did not return 25-item SP 301 bank.\n";
                return false;
            }

            $standaloneBank = $this->httpJson('POST', "{$baseUrl}/api/banks.php", ['title' => 'Standalone Mixed Bank'], $cookie);
            $subjectBank = $this->httpJson('POST', "{$baseUrl}/api/banks.php", ['title' => 'IT 302 Reviewer', 'subject' => 'IT 302'], $cookie);
            if (
                $standaloneBank['status'] !== 201
                || $subjectBank['status'] !== 201
                || !array_key_exists('subject', $standaloneBank['json']['bank'] ?? [])
                || $standaloneBank['json']['bank']['subject'] !== null
                || ($subjectBank['json']['bank']['subject'] ?? '') !== 'IT 302'
            ) {
                echo "[FAIL] Creating standalone and subject banks failed.\n";
                return false;
            }
            $customBankId = (string) $standaloneBank['json']['bank']['id'];

            // Save incomplete draft -> must be excluded from study eligibility
            $draftRes = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'    => 'save_draft',
                'bankId'    => $customBankId,
                'type'      => 'identification',
                'topic'     => 'Networking',
                'prompt'    => 'Incomplete draft prompt',
                'rationale' => 'Draft rationale',
            ], $cookie);
            $eligAfterDraft = $this->httpJson('GET', "{$baseUrl}/api/start.php?preview=1&bankId=" . rawurlencode($customBankId), null, $cookie);
            if ($draftRes['status'] !== 200 || empty($draftRes['json']['ok']) || (int) ($eligAfterDraft['json']['eligibleCount'] ?? -1) !== 0) {
                echo "[FAIL] Draft save or draft exclusion from study failed.\n";
                return false;
            }

            // Preview must not create any attempt
            $prevRes = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action' => 'preview', 'type' => 'mcq', 'prompt' => 'Preview stem', 'options' => ['Opt A', 'Opt B'],
            ], $cookie);
            if ($prevRes['status'] !== 200 || empty($prevRes['json']['preview']['prompt'])) {
                echo "[FAIL] Question preview failed.\n";
                return false;
            }

            // Validation rejections (blank prompt, duplicate options, 2 keys, empty typed key)
            $invalidCases = [
                ['action' => 'publish', 'bankId' => $customBankId, 'type' => 'mcq', 'prompt' => '', 'options' => ['A', 'B'], 'correctIndices' => [0]],
                ['action' => 'publish', 'bankId' => $customBankId, 'type' => 'mcq', 'prompt' => 'Dup?', 'options' => ['Same', 'same'], 'correctIndices' => [0]],
                ['action' => 'publish', 'bankId' => $customBankId, 'type' => 'mcq', 'prompt' => 'Two keys?', 'options' => ['A', 'B'], 'correctIndices' => [0, 1]],
                ['action' => 'publish', 'bankId' => $customBankId, 'type' => 'identification', 'prompt' => 'Blank key?', 'answer' => '   '],
            ];
            foreach ($invalidCases as $badPayload) {
                $badRes = $this->httpJson('POST', "{$baseUrl}/api/questions.php", $badPayload, $cookie);
                if ($badRes['status'] !== 422 || !empty($badRes['json']['ok']) || empty($badRes['json']['fieldErrors'])) {
                    echo "[FAIL] Invalid question payload was not rejected with 422 fieldErrors.\n";
                    return false;
                }
            }

            // Publish mixed items in custom bank (MCQ + strict-case ID with alias + relaxed ID)
            $pubMcq = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'      => 'publish',
                'bankId'      => $customBankId,
                'type'        => 'mcq',
                'topic'       => 'Mixed Topic',
                'prompt'      => 'Original MCQ stem r1',
                'options'     => ['Correct Key R1', 'Distractor 2', 'Distractor 3', 'Distractor 4'],
                'answerIndex' => 0,
                'rationale'   => 'Original rationale r1',
            ], $cookie);
            $pubStrictId = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'        => 'publish',
                'bankId'        => $customBankId,
                'questionUid'   => $draftRes['json']['question']['questionUid'],
                'type'          => 'identification',
                'topic'         => 'Mixed Topic',
                'prompt'        => 'Acronym for connected sensors?',
                'answer'        => 'IoT',
                'aliases'       => ['Internet of Things'],
                'caseSensitive' => true,
                'rationale'     => 'IoT strict-case check',
            ], $cookie);
            $pubRelaxedId = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'        => 'publish',
                'bankId'        => $customBankId,
                'type'          => 'identification',
                'topic'         => 'Mixed Topic',
                'prompt'        => 'Two-word concept for human control?',
                'answer'        => 'Human agency',
                'caseSensitive' => false,
                'rationale'     => 'Relaxed case & spacing check',
            ], $cookie);
            if (empty($pubMcq['json']['ok']) || empty($pubStrictId['json']['ok']) || empty($pubRelaxedId['json']['ok'])) {
                echo "[FAIL] Publishing mixed custom bank items failed.\n";
                return false;
            }
            echo "[OK]   B07 banks, draft exclusion, preview, validation (422), and mixed publishing verified.\n";

            // 5. B08 Selection: insufficient count, zero matches, Quick Review, 4-position shuffle by choiceId, and refresh/revision pinning
            $insuff = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => $customBankId, 'count' => 15,
            ], $cookie);
            if ($insuff['status'] !== 200 || ($insuff['json']['code'] ?? '') !== 'INSUFFICIENT_ITEMS' || (int) ($insuff['json']['eligibleCount'] ?? 0) !== 3) {
                echo "[FAIL] Insufficient-item response did not report 3 eligible without silent reduction.\n";
                return false;
            }

            $zeroRes = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => $customBankId, 'topic' => 'Nonexistent Topic',
            ], $cookie);
            if (($zeroRes['json']['code'] ?? '') !== 'ZERO_MATCHES') {
                echo "[FAIL] Zero-match filter did not return ZERO_MATCHES.\n";
                return false;
            }

            $quickRes = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'bankId' => 'sp301', 'quickReview' => true,
            ], $cookie);
            if (empty($quickRes['json']['ok']) || $quickRes['json']['mode'] !== 'practice' || count($quickRes['json']['questions'] ?? []) !== 5) {
                echo "[FAIL] Quick Review did not open a 5-item Practice session.\n";
                return false;
            }

            // Controlled 4-position shuffle test (T08 pattern): correct key at display index 0, 1, 2, 3
            for ($pos = 0; $pos < 4; $pos++) {
                $posRun = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                    'mode'             => 'practice',
                    'bankId'           => $customBankId,
                    'type'             => 'mcq',
                    'forceKeyPosition' => $pos,
                ], $cookie);
                $q0 = $posRun['json']['questions'][0] ?? null;
                if (!$q0 || ($q0['choices'][$pos]['text'] ?? '') !== 'Correct Key R1') {
                    echo "[FAIL] Controlled shuffle did not place key at display position {$pos}.\n";
                    return false;
                }
                $gradePos = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId'     => $posRun['json']['attemptId'],
                    'attemptItemId' => $q0['attemptItemId'],
                    'choiceId'      => $q0['choices'][$pos]['id'],
                ], $cookie);
                if ($gradePos['status'] !== 200 || empty($gradePos['json']['isCorrect'])) {
                    echo "[FAIL] Grading by choiceId at display position {$pos} failed.\n";
                    return false;
                }
                // Verify locked Practice response cannot be overwritten (S09)
                $regrade = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId'     => $posRun['json']['attemptId'],
                    'attemptItemId' => $q0['attemptItemId'],
                    'choiceId'      => $q0['choices'][($pos + 1) % 4]['id'],
                ], $cookie);
                if ($regrade['status'] !== 409 || ($regrade['json']['code'] ?? '') !== 'RESPONSE_LOCKED') {
                    echo "[FAIL] Locked practice response was not protected with HTTP 409 RESPONSE_LOCKED.\n";
                    return false;
                }
            }

            // Mid-run edit + refresh pinning check (S06 + S08) + alias/strict-case check (S05)
            $mixRun = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => $customBankId, 'seed' => 42,
            ], $cookie);
            $mixAttemptId = (string) $mixRun['json']['attemptId'];
            $origMcqUid = (string) $pubMcq['json']['question']['questionUid'];

            // Edit published MCQ mid-run (creates r2) and change preference mid-run
            $editR2 = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'      => 'publish',
                'bankId'      => $customBankId,
                'questionUid' => $origMcqUid,
                'type'        => 'mcq',
                'topic'       => 'Mixed Topic',
                'prompt'      => 'Updated MCQ stem r2',
                'options'     => ['Updated Key R2', 'Distractor 2', 'Distractor 3', 'Distractor 4'],
                'answerIndex' => 0,
                'rationale'   => 'Updated rationale r2',
            ], $cookie);
            $this->httpJson('POST', "{$baseUrl}/api/preferences.php", ['examSecondsPerQuestion' => 90], $cookie);

            // Reload active run: must preserve r1 prompt, frozen choice order, and frozen policy (45s, not 90s)
            $reloaded = $this->httpJson('GET', "{$baseUrl}/api/start.php?attemptId=" . rawurlencode($mixAttemptId), null, $cookie);
            $reloadedMcq = null;
            $reloadedStrict = null;
            $reloadedRelaxed = null;
            foreach ($reloaded['json']['activeAttempt']['questions'] ?? [] as $rq) {
                if ($rq['questionUid'] === $origMcqUid) $reloadedMcq = $rq;
                if ($rq['questionUid'] === $pubStrictId['json']['question']['questionUid']) $reloadedStrict = $rq;
                if ($rq['questionUid'] === $pubRelaxedId['json']['question']['questionUid']) $reloadedRelaxed = $rq;
            }
            if (
                (int) ($editR2['json']['question']['revisionNumber'] ?? 0) !== 2
                || !$reloadedMcq
                || $reloadedMcq['prompt'] !== 'Original MCQ stem r1'
                || (int) ($reloaded['json']['activeAttempt']['preferences']['examSecondsPerQuestion'] ?? 0) !== 45
            ) {
                echo "[FAIL] Mid-run revision pinning or frozen policy check failed.\n";
                return false;
            }

            // Grade strict-case ID ("iot" fails) and relaxed ID ("  human   AGENCY " passes) + finish 2/3 -> 67%
            $strictMiss = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $mixAttemptId, 'attemptItemId' => $reloadedStrict['attemptItemId'], 'answerText' => 'iot',
            ], $cookie);
            $relaxedHit = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $mixAttemptId, 'attemptItemId' => $reloadedRelaxed['attemptItemId'], 'answerText' => '  human   AGENCY ',
            ], $cookie);
            $r1KeyChoice = null;
            foreach ($reloadedMcq['choices'] as $ch) {
                if ($ch['text'] === 'Correct Key R1') $r1KeyChoice = $ch['id'];
            }
            $mcqHit = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $mixAttemptId, 'attemptItemId' => $reloadedMcq['attemptItemId'], 'choiceId' => $r1KeyChoice,
            ], $cookie);
            $mixFin = $this->httpJson('POST', "{$baseUrl}/api/finish.php", ['attemptId' => $mixAttemptId, 'secondsElapsed' => 25], $cookie);
            if (
                !empty($strictMiss['json']['isCorrect'])
                || empty($relaxedHit['json']['isCorrect'])
                || empty($mcqHit['json']['isCorrect'])
                || (int) ($mixFin['json']['run']['accuracy'] ?? -1) !== 67
            ) {
                echo "[FAIL] S05/S06/S13 2/3 (67%) mixed practice grading failed.\n";
                return false;
            }

            // Verify alias matching + toggling caseSensitive off allows lowercase "iot" on new revision (S05/R04)
            $aliasRun = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => $customBankId, 'type' => 'identification',
            ], $cookie);
            $aliasItem = null;
            foreach ($aliasRun['json']['questions'] ?? [] as $aq) {
                if ($aq['questionUid'] === $pubStrictId['json']['question']['questionUid']) {
                    $aliasItem = $aq;
                    break;
                }
            }
            $aliasHit = $aliasItem ? $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $aliasRun['json']['attemptId'], 'attemptItemId' => $aliasItem['attemptItemId'], 'answerText' => '  Internet   of Things ',
            ], $cookie) : ['json' => []];
            if (empty($aliasHit['json']['isCorrect'])) {
                echo "[FAIL] Strict-case identification alias ('Internet of Things') was not accepted.\n";
                return false;
            }
            $toggleOff = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'        => 'publish',
                'bankId'        => $customBankId,
                'questionUid'   => $pubStrictId['json']['question']['questionUid'],
                'type'          => 'identification',
                'topic'         => 'Mixed Topic',
                'prompt'        => 'Acronym for connected sensors?',
                'answer'        => 'IoT',
                'aliases'       => ['Internet of Things'],
                'caseSensitive' => false,
                'rationale'     => 'IoT relaxed-case check',
            ], $cookie);
            $relaxedIotRun = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => $customBankId, 'type' => 'identification',
            ], $cookie);
            $relaxedIotItem = null;
            foreach ($relaxedIotRun['json']['questions'] ?? [] as $rq2) {
                if ($rq2['questionUid'] === $pubStrictId['json']['question']['questionUid']) {
                    $relaxedIotItem = $rq2;
                    break;
                }
            }
            $relaxedIotHit = $relaxedIotItem ? $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $relaxedIotRun['json']['attemptId'], 'attemptItemId' => $relaxedIotItem['attemptItemId'], 'answerText' => 'iot',
            ], $cookie) : ['json' => []];
            if (empty($toggleOff['json']['ok']) || empty($relaxedIotHit['json']['isCorrect'])) {
                echo "[FAIL] Disabling case sensitivity on identification item did not accept lowercase input.\n";
                return false;
            }

            // Archive MCQ and verify future selection excludes it (S06)
            $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action' => 'archive', 'bankId' => $customBankId, 'questionUid' => $origMcqUid,
            ], $cookie);
            $afterArchive = $this->httpJson('GET', "{$baseUrl}/api/start.php?preview=1&bankId=" . rawurlencode($customBankId), null, $cookie);
            if ((int) ($afterArchive['json']['eligibleCount'] ?? -1) !== 2) {
                echo "[FAIL] Archiving question did not exclude it from future selection.\n";
                return false;
            }
            echo "[OK]   B08 shuffled choice IDs (positions 0–3), refresh/revision pinning, aliases/case-toggle, Quick Review, insufficient/zero counts, and archiving verified.\n";

            // 6. B09 Standard 10-item S13 Reference Runs: 6/10 (60%), 0/10 (0%), 10/10 (100% cleanSweep), and idempotent finish
            $stdStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 7,
            ], $cookie);
            $stdAttemptId = (string) $stdStart['json']['attemptId'];
            $stdQuestions = $stdStart['json']['questions'] ?? [];
            if (count($stdQuestions) !== 10) {
                echo "[FAIL] Standard 10-item SP 301 run did not return 10 items.\n";
                return false;
            }
            // Load canonical correct choice texts from tracked bank for test harness grading
            $canonicalRows = json_decode((string) file_get_contents($outDir . '/api/data/questions.json'), true);
            $correctTextByPrompt = [];
            foreach ($canonicalRows as $cr) {
                if (($cr['type'] ?? '') === 'mcq') {
                    $correctTextByPrompt[$cr['prompt']] = $cr['options'][$cr['answerIndex']];
                }
            }
            for ($i = 0; $i < 8; $i++) {
                $sq = $stdQuestions[$i];
                $wantCorrect = ($i < 6);
                $expectedText = $correctTextByPrompt[$sq['prompt']] ?? '';
                $pickId = null;
                foreach ($sq['choices'] as $ch) {
                    if ($wantCorrect && $ch['text'] === $expectedText) {
                        $pickId = $ch['id'];
                        break;
                    }
                    if (!$wantCorrect && $ch['text'] !== $expectedText) {
                        $pickId = $ch['id'];
                        break;
                    }
                }
                $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId' => $stdAttemptId, 'attemptItemId' => $sq['attemptItemId'], 'choiceId' => $pickId,
                ], $cookie);
            }
            // Leave items 8 and 9 blank, finish twice to verify idempotency
            $stdFin1 = $this->httpJson('POST', "{$baseUrl}/api/finish.php", ['attemptId' => $stdAttemptId, 'secondsElapsed' => 120], $cookie);
            $stdFin2 = $this->httpJson('POST', "{$baseUrl}/api/finish.php", ['attemptId' => $stdAttemptId, 'secondsElapsed' => 999], $cookie);
            $r = $stdFin1['json']['run'] ?? [];
            if (
                (int) ($r['correctCount'] ?? -1) !== 6
                || (int) ($r['wrongCount'] ?? -1) !== 2
                || (int) ($r['blankCount'] ?? -1) !== 2
                || (int) ($r['total'] ?? -1) !== 10
                || (int) ($r['accuracy'] ?? -1) !== 60
                || count($r['missed'] ?? []) !== 4
                || ($stdFin2['json']['run']['secondsElapsed'] ?? -1) !== 120
            ) {
                echo "[FAIL] S13 6/10 (60%, 2 wrong, 2 blank, 4 review items) or idempotent finish check failed.\n";
                return false;
            }

            // S13 reference: 0/10 (all blank => 0%, 10 review items)
            $zeroBlankStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 8,
            ], $cookie);
            $zeroBlankFin = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $zeroBlankStart['json']['attemptId'], 'secondsElapsed' => 15,
            ], $cookie);
            $zr = $zeroBlankFin['json']['run'] ?? [];
            if ((int) ($zr['correctCount'] ?? -1) !== 0 || (int) ($zr['blankCount'] ?? -1) !== 10 || (int) ($zr['accuracy'] ?? -1) !== 0 || count($zr['missed'] ?? []) !== 10) {
                echo "[FAIL] S13 0/10 (0%, 10 blank, 10 review items) check failed.\n";
                return false;
            }

            // S13 reference: 10/10 (100%, cleanSweep = true, 0 review items)
            $perfectStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 9,
            ], $cookie);
            foreach ($perfectStart['json']['questions'] ?? [] as $pq) {
                $expectedText = $correctTextByPrompt[$pq['prompt']] ?? '';
                $pickId = null;
                foreach ($pq['choices'] as $ch) {
                    if ($ch['text'] === $expectedText) {
                        $pickId = $ch['id'];
                        break;
                    }
                }
                $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId' => $perfectStart['json']['attemptId'], 'attemptItemId' => $pq['attemptItemId'], 'choiceId' => $pickId,
                ], $cookie);
            }
            $perfectFin = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $perfectStart['json']['attemptId'], 'secondsElapsed' => 80,
            ], $cookie);
            $pr = $perfectFin['json']['run'] ?? [];
            if ((int) ($pr['correctCount'] ?? -1) !== 10 || (int) ($pr['accuracy'] ?? -1) !== 100 || empty($pr['cleanSweep']) || count($pr['missed'] ?? []) !== 0) {
                echo "[FAIL] S13 10/10 (100%, cleanSweep=true, 0 review items) check failed.\n";
                return false;
            }

            $cleared = $this->httpJson('POST', "{$baseUrl}/api/finish.php", ['action' => 'clear'], $cookie);
            if ($cleared['status'] !== 200 || empty($cleared['json']['ok']) || count($cleared['json']['runs'] ?? []) !== 0) {
                echo "[FAIL] Clearing isolated runs via POST /api/finish.php failed.\n";
                return false;
            }
            echo "[OK]   B09 locked Practice, S13 reference runs (6/10=60%, 0/10=0%, 10/10=100%, 2/3=67%), idempotent finish, and clear verified.\n";

            // 6b. M3 (B10-B12): Durable saves, receipt replay, stale edit 409, Exam timing/flags/privacy, atomic expiry & resume
            $assertExamPrivacy = static function (string $label, array $resp): bool {
                $body = (string) ($resp['body'] ?? '');
                foreach (['"correctAnswer"', '"correctChoiceId"', '"answerIndex"', '"rationale"', '"isCorrect"', '"acceptedAliases"', '"feedback"', '"score"'] as $forbidden) {
                    if (str_contains($body, $forbidden)) {
                        echo "[FAIL] Live Exam privacy violation ({$label}): leaked field {$forbidden}.\n";
                        return false;
                    }
                }
                return true;
            };

            $this->httpJson('POST', "{$baseUrl}/api/preferences.php", ['examSecondsPerQuestion' => 60], $cookie);
            $tStart = ['X-Quizite-Test-Now: 2026-12-29T09:00:00Z'];
            $examStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'exam', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 11,
            ], $cookie, $tStart);
            if (
                $examStart['status'] !== 200
                || empty($examStart['json']['ok'])
                || ($examStart['json']['deadlineAt'] ?? '') !== '2026-12-29T09:10:00Z'
                || (int) ($examStart['json']['remainingSeconds'] ?? -1) !== 600
                || !$assertExamPrivacy('exam start', $examStart)
            ) {
                echo "[FAIL] B11 Exam start deadline (10x60s = 09:10:00Z) or privacy check failed.\n";
                return false;
            }
            $examId = (string) $examStart['json']['attemptId'];
            $examQs = $examStart['json']['questions'] ?? [];

            // Flag item 0, save choice 0 (v1), revise to choice 1 (v2), save items 1..3 (4 confirmed answers total)
            $flagRes = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'action' => 'flag', 'attemptId' => $examId, 'attemptItemId' => $examQs[0]['attemptItemId'], 'isFlagged' => true, 'operationId' => 'op-flag-0',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:01:00Z']);
            if ($flagRes['status'] !== 200 || empty($flagRes['json']['isFlagged']) || (int) ($flagRes['json']['flaggedCount'] ?? 0) !== 1 || !$assertExamPrivacy('exam flag', $flagRes)) {
                echo "[FAIL] B11 Exam item flag save or privacy check failed.\n";
                return false;
            }

            $saveV1 = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[0]['attemptItemId'], 'choiceId' => $examQs[0]['choices'][0]['id'],
                'expectedVersion' => 0, 'operationId' => 'op-save-v1',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:01:30Z']);
            $saveV2 = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[0]['attemptItemId'], 'choiceId' => $examQs[0]['choices'][1]['id'],
                'expectedVersion' => 1, 'operationId' => 'op-save-v2',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:02:00Z']);
            if (
                $saveV1['status'] !== 200 || (int) ($saveV1['json']['version'] ?? 0) !== 1
                || $saveV2['status'] !== 200 || (int) ($saveV2['json']['version'] ?? 0) !== 2
                || !$assertExamPrivacy('exam save v1', $saveV1)
                || !$assertExamPrivacy('exam save v2', $saveV2)
            ) {
                echo "[FAIL] B10/B11 Exam answer save/revision or privacy check failed.\n";
                return false;
            }

            // 2-Tab stale edit rejected (T17): expectedVersion=1 while confirmed is v2
            $staleRes = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[0]['attemptItemId'], 'choiceId' => $examQs[0]['choices'][2]['id'],
                'expectedVersion' => 1, 'operationId' => 'op-stale-tab2',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:02:30Z']);
            if (
                $staleRes['status'] !== 409
                || ($staleRes['json']['code'] ?? '') !== 'STALE_VERSION'
                || (int) ($staleRes['json']['confirmedVersion'] ?? 0) !== 2
                || ($staleRes['json']['confirmedResponse']['choiceId'] ?? '') !== $examQs[0]['choices'][1]['id']
                || !$assertExamPrivacy('stale version', $staleRes)
            ) {
                echo "[FAIL] B10 stale-version (409 STALE_VERSION) protection failed.\n";
                return false;
            }

            // Save items 1, 2, 3 so 4 answers are confirmed
            for ($k = 1; $k <= 3; $k++) {
                $sk = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId' => $examId, 'attemptItemId' => $examQs[$k]['attemptItemId'], 'choiceId' => $examQs[$k]['choices'][0]['id'],
                    'expectedVersion' => 0, 'operationId' => "op-save-k{$k}",
                ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:03:00Z']);
                if ($sk['status'] !== 200 || !$assertExamPrivacy("exam save k{$k}", $sk)) {
                    echo "[FAIL] Saving confirmed Exam answer {$k} failed.\n";
                    return false;
                }
            }

            // Durable resume without session cookie at 09:05:00Z (T18): exact 4 answers, flag, fixed deadline (300s left), zero key leak
            $emptyCookie = '';
            $resumedExam = $this->httpJson('GET', "{$baseUrl}/api/start.php", null, $emptyCookie, ['X-Quizite-Test-Now: 2026-12-29T09:05:00Z']);
            $ra = $resumedExam['json']['activeAttempt'] ?? null;
            if (
                !$ra
                || ($ra['attemptId'] ?? '') !== $examId
                || (int) ($ra['answeredCount'] ?? -1) !== 4
                || (int) ($ra['flaggedCount'] ?? -1) !== 1
                || ($ra['deadlineAt'] ?? '') !== '2026-12-29T09:10:00Z'
                || (int) ($ra['remainingSeconds'] ?? -1) !== 300
                || empty($ra['questions'][0]['isFlagged'])
                || ($ra['questions'][0]['selectedChoiceId'] ?? '') !== $examQs[0]['choices'][1]['id']
                || !$assertExamPrivacy('exam resume', $resumedExam)
            ) {
                echo "[FAIL] B12 durable Exam resume across fresh session failed.\n";
                return false;
            }

            // Exact clock boundary T11 + lost-reply receipt replay T16:
            // 09:09:59Z accepted; replaying SAME operationId at 09:10:05Z recovers original receipt; NEW edit at 09:10:00Z rejected!
            $edgeOk = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[4]['attemptItemId'], 'choiceId' => $examQs[4]['choices'][0]['id'],
                'expectedVersion' => 0, 'operationId' => 'op-edge-090959',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:09:59Z']);
            if ($edgeOk['status'] !== 200 || (int) ($edgeOk['json']['version'] ?? 0) !== 1 || !$assertExamPrivacy('edge 09:09:59', $edgeOk)) {
                echo "[FAIL] B11 Exam edit at 09:09:59Z (deadline - 1s) was not accepted.\n";
                return false;
            }

            $replayAfterExpiry = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[4]['attemptItemId'], 'choiceId' => $examQs[4]['choices'][0]['id'],
                'expectedVersion' => 0, 'operationId' => 'op-edge-090959',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:10:05Z']);
            if (
                $replayAfterExpiry['status'] !== 200
                || empty($replayAfterExpiry['json']['replayed'])
                || (int) ($replayAfterExpiry['json']['version'] ?? 0) !== 1
            ) {
                echo "[FAIL] B10 lost-reply operationId replay check (before expiry check) failed.\n";
                return false;
            }

            $lateAtDeadline = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[5]['attemptItemId'], 'choiceId' => $examQs[5]['choices'][0]['id'],
                'expectedVersion' => 0, 'operationId' => 'op-late-091000',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:10:00Z']);
            $lateAfterDeadline = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $examId, 'attemptItemId' => $examQs[5]['attemptItemId'], 'choiceId' => $examQs[5]['choices'][0]['id'],
                'expectedVersion' => 0, 'operationId' => 'op-late-091001',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:10:01Z']);
            if (
                $lateAtDeadline['status'] !== 409
                || ($lateAtDeadline['json']['code'] ?? '') !== 'ATTEMPT_EXPIRED'
                || (int) ($lateAtDeadline['json']['run']['blankCount'] ?? -1) !== 5
                || ($lateAtDeadline['json']['run']['recordedAt'] ?? '') !== '2026-12-29T09:10:00Z'
                || $lateAfterDeadline['status'] !== 409
                || ($lateAfterDeadline['json']['run']['resultId'] ?? 'a') !== ($lateAtDeadline['json']['run']['resultId'] ?? 'b')
            ) {
                echo "[FAIL] B11/B12 exact expiry boundary (09:10:00Z / 09:10:01Z) rejection or auto-finalization failed.\n";
                return false;
            }

            // Replay finish & simultaneous manual finish after expiry -> exact same single resultId, recordedAt, and totals (T14)
            $finRace1 = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $examId, 'closeReason' => 'manual', 'operationId' => 'op-fin-race-1',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:10:02Z']);
            $finRace2 = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $examId, 'closeReason' => 'manual', 'operationId' => 'op-fin-race-1',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T09:10:03Z']);
            $matchingExamRuns = array_values(array_filter(
                $finRace2['json']['runs'] ?? [],
                static fn (array $row): bool => ($row['attemptId'] ?? '') === $examId
            ));
            if (
                ($finRace1['json']['run']['resultId'] ?? '') !== ($lateAtDeadline['json']['run']['resultId'] ?? 'x')
                || ($finRace2['json']['run']['resultId'] ?? '') !== ($lateAtDeadline['json']['run']['resultId'] ?? 'x')
                || ($finRace1['json']['run']['closeReason'] ?? '') !== 'expired'
                || ($finRace1['json']['run']['recordedAt'] ?? '') !== '2026-12-29T09:10:00Z'
                || count($matchingExamRuns) !== 1
            ) {
                echo "[FAIL] B12 single-result idempotency across expiry + manual finish + replay failed.\n";
                return false;
            }

            // Untouched 10-item Exam reopened TWICE after expiry -> single 0/10 result, 10 blanks, zero extra time (T19)
            $untouchedStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'exam', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 12,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T10:00:00Z']);
            $untouchedId = (string) ($untouchedStart['json']['attemptId'] ?? '');
            $freshCookie2 = '';
            $reopen1 = $this->httpJson('GET', "{$baseUrl}/api/start.php", null, $freshCookie2, ['X-Quizite-Test-Now: 2026-12-29T10:15:00Z']);
            $reopen2 = $this->httpJson('GET', "{$baseUrl}/api/start.php?attemptId=" . rawurlencode($untouchedId), null, $freshCookie2, ['X-Quizite-Test-Now: 2026-12-29T10:20:00Z']);
            $uRun1 = $reopen1['json']['expiredAttempt']['run'] ?? null;
            $uRun2 = $reopen2['json']['expiredAttempt']['run'] ?? null;
            if (
                !$uRun1 || !$uRun2
                || ($uRun1['attemptId'] ?? '') !== $untouchedId
                || ($uRun1['resultId'] ?? '') !== ($uRun2['resultId'] ?? 'x')
                || (int) ($uRun1['correctCount'] ?? -1) !== 0
                || (int) ($uRun1['blankCount'] ?? -1) !== 10
                || (int) ($uRun1['accuracy'] ?? -1) !== 0
                || ($uRun1['recordedAt'] ?? '') !== '2026-12-29T10:10:00Z'
            ) {
                echo "[FAIL] B12 untouched expired Exam double-reopen (0/10, 10 blanks, single result) failed.\n";
                return false;
            }

            // Guarded Start Over / Abandon + literal HTML plain-text storage check (T18 / T30)
            $abandonRun = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => 'sp301', 'type' => 'identification', 'count' => 1, 'seed' => 13,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T11:00:00Z']);
            $literalGrade = $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                'attemptId' => $abandonRun['json']['attemptId'],
                'attemptItemId' => $abandonRun['json']['questions'][0]['attemptItemId'],
                'answerText' => '<b>sample</b>',
                'expectedVersion' => 0,
                'operationId' => 'op-literal-html',
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T11:00:10Z']);
            $abandonRes = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'action' => 'abandon', 'attemptId' => $abandonRun['json']['attemptId'],
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T11:00:20Z']);
            if (
                ($literalGrade['json']['userAnswer'] ?? '') !== '<b>sample</b>'
                || empty($abandonRes['json']['abandoned'])
            ) {
                echo "[FAIL] B12 abandon or literal HTML plain-text preservation failed.\n";
                return false;
            }

            // Clean isolated M3 runs before M4 B13-B14 verification
            $this->httpJson('POST', "{$baseUrl}/api/finish.php", ['action' => 'clear'], $cookie);
            echo "[OK]   B10-B12 receipts/replay, stale-version 409, Exam flags/privacy/clock boundaries (09:09:59/09:10:00/09:10:01), atomic expiry, 0/10 double-reopen, and abandon verified.\n";

            // 6c. M4 (B13-B14): History filters, pinned revision detail, D05 edited-key retry, 6/10->4/4 retry, archive exclusions & CSV/JSON summary exports
            // Create standard 10-item Practice run (6 correct, 2 wrong, 2 blank = 6/10, 60%) on Dec 29
            $m4SrcStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 21,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T11:55:00Z']);
            $m4SrcId = (string) ($m4SrcStart['json']['attemptId'] ?? '');
            $m4SrcQs = $m4SrcStart['json']['questions'] ?? [];
            for ($i = 0; $i < 8; $i++) {
                $qItem = $m4SrcQs[$i];
                $wantRight = ($i < 6);
                $expectedTxt = $correctTextByPrompt[$qItem['prompt']] ?? '';
                $pick = null;
                foreach ($qItem['choices'] as $ch) {
                    if ($wantRight && $ch['text'] === $expectedTxt) { $pick = $ch['id']; break; }
                    if (!$wantRight && $ch['text'] !== $expectedTxt) { $pick = $ch['id']; break; }
                }
                $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId' => $m4SrcId, 'attemptItemId' => $qItem['attemptItemId'], 'choiceId' => $pick,
                ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T11:57:00Z']);
            }
            $m4SrcFin = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $m4SrcId, 'secondsElapsed' => 180,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-29T12:00:00Z']);
            if ((int) ($m4SrcFin['json']['run']['correctCount'] ?? -1) !== 6 || (int) ($m4SrcFin['json']['run']['accuracy'] ?? -1) !== 60) {
                echo "[FAIL] M4 source 6/10 run creation failed.\n";
                return false;
            }

            // Create a second Exam run on custom bank on Dec 30 for bank/mode/date filtering (T20)
            $m4ExamStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'exam', 'bankId' => $customBankId, 'seed' => 22,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T13:58:00Z']);
            $m4ExamId = (string) ($m4ExamStart['json']['attemptId'] ?? '');
            $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $m4ExamId, 'secondsElapsed' => 45,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T14:00:00Z']);

            // Verify bank, mode, and UTC date filters (T20)
            $fBank = $this->httpJson('GET', "{$baseUrl}/api/finish.php?bankId=sp301", null, $cookie);
            $fMode = $this->httpJson('GET', "{$baseUrl}/api/finish.php?mode=exam", null, $cookie);
            $fDec30 = $this->httpJson('GET', "{$baseUrl}/api/finish.php?dateFrom=2026-12-30&dateTo=2026-12-30", null, $cookie);
            $fDec29 = $this->httpJson('GET', "{$baseUrl}/api/finish.php?dateFrom=2026-12-29&dateTo=2026-12-29", null, $cookie);
            if (
                count($fBank['json']['runs'] ?? []) !== 1 || ($fBank['json']['runs'][0]['attemptId'] ?? '') !== $m4SrcId
                || count($fMode['json']['runs'] ?? []) !== 1 || ($fMode['json']['runs'][0]['attemptId'] ?? '') !== $m4ExamId
                || count($fDec30['json']['runs'] ?? []) !== 1 || ($fDec30['json']['runs'][0]['attemptId'] ?? '') !== $m4ExamId
                || count($fDec29['json']['runs'] ?? []) !== 1 || ($fDec29['json']['runs'][0]['attemptId'] ?? '') !== $m4SrcId
            ) {
                echo "[FAIL] B13 history filtering by bank, mode, and UTC date failed.\n";
                return false;
            }

            // Edit one of the 4 missed items from the 6/10 run (r1 -> r2) and verify History detail keeps r1 verbatim (T20 / D05)
            $editedTarget = $m4SrcQs[6]; // index 6 was answered wrong
            $origPromptR1 = (string) $editedTarget['prompt'];
            $origKeyR1 = (string) ($correctTextByPrompt[$origPromptR1] ?? '');
            $editM4 = $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action'      => 'publish',
                'bankId'      => 'sp301',
                'questionUid' => $editedTarget['questionUid'],
                'type'        => 'mcq',
                'topic'       => $editedTarget['topic'],
                'prompt'      => 'Edited M4 Prompt R2',
                'options'     => ['Edited Key R2', 'Alt B', 'Alt C', 'Alt D'],
                'answerIndex' => 0,
                'rationale'   => 'Edited M4 Rationale R2',
            ], $cookie);
            $detailPinned = $this->httpJson('GET', "{$baseUrl}/api/finish.php?attemptId=" . rawurlencode($m4SrcId), null, $cookie);
            $pinnedEntry = null;
            foreach ($detailPinned['json']['run']['items'] ?? [] as $itRow) {
                if (($itRow['questionUid'] ?? '') === $editedTarget['questionUid']) {
                    $pinnedEntry = $itRow;
                    break;
                }
            }
            if (
                empty($editM4['json']['ok'])
                || !$pinnedEntry
                || ($pinnedEntry['prompt'] ?? '') !== $origPromptR1
                || ($pinnedEntry['correctAnswer'] ?? '') !== $origKeyR1
                || (int) ($pinnedEntry['revisionNumber'] ?? 0) !== 1
            ) {
                echo "[FAIL] B13 pinned history detail did not preserve original r1 wording/key after question edit.\n";
                return false;
            }

            // Retry Preview must disclose the edited item (r1 -> r2) without leaking answer keys (D05 / T21)
            $retryPrev = $this->httpJson('GET', "{$baseUrl}/api/start.php?retryPreview=1&sourceAttemptId=" . rawurlencode($m4SrcId), null, $cookie);
            if (
                $retryPrev['status'] !== 200
                || (int) ($retryPrev['json']['eligibleCount'] ?? -1) !== 4
                || (int) ($retryPrev['json']['editedCount'] ?? -1) !== 1
                || (int) ($retryPrev['json']['editedItems'][0]['sourceRevisionNumber'] ?? 0) !== 1
                || (int) ($retryPrev['json']['editedItems'][0]['currentRevisionNumber'] ?? 0) !== 2
                || str_contains($retryPrev['body'], '"correctAnswer"')
                || str_contains($retryPrev['body'], '"answerIndex"')
            ) {
                echo "[FAIL] B13 retry preview D05 edited-item notice or privacy check failed.\n";
                return false;
            }

            // Start separate 4-item missed retry, answer 4/4 perfectly (using new r2 key for edited item), verify original remains 6/10 (T21)
            $retryStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'sourceAttemptId' => $m4SrcId, 'seed' => 23,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T15:00:00Z']);
            $retryAttemptId = (string) ($retryStart['json']['attemptId'] ?? '');
            $retryQs = $retryStart['json']['questions'] ?? [];
            if (count($retryQs) !== 4 || empty($retryStart['json']['isRetry']) || ($retryStart['json']['sourceAttemptId'] ?? '') !== $m4SrcId) {
                echo "[FAIL] B13 missed-item retry did not start a separate 4-item attempt linked to sourceAttemptId.\n";
                return false;
            }
            $sawR2Prompt = false;
            foreach ($retryQs as $rq) {
                if ($rq['questionUid'] === $editedTarget['questionUid']) {
                    $sawR2Prompt = ($rq['prompt'] === 'Edited M4 Prompt R2');
                    $wantTxt = 'Edited Key R2';
                } else {
                    $wantTxt = $correctTextByPrompt[$rq['prompt']] ?? '';
                }
                $pickId = null;
                foreach ($rq['choices'] as $ch) {
                    if ($ch['text'] === $wantTxt) { $pickId = $ch['id']; break; }
                }
                $this->httpJson('POST', "{$baseUrl}/api/grade.php", [
                    'attemptId' => $retryAttemptId, 'attemptItemId' => $rq['attemptItemId'], 'choiceId' => $pickId,
                ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T15:01:00Z']);
            }
            $retryFin = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $retryAttemptId, 'secondsElapsed' => 50,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T15:02:00Z']);
            $origAfterRetry = $this->httpJson('GET', "{$baseUrl}/api/finish.php?attemptId=" . rawurlencode($m4SrcId), null, $cookie);
            if (
                !$sawR2Prompt
                || (int) ($retryFin['json']['run']['correctCount'] ?? -1) !== 4
                || (int) ($retryFin['json']['run']['total'] ?? -1) !== 4
                || empty($retryFin['json']['run']['cleanSweep'])
                || (int) ($origAfterRetry['json']['run']['correctCount'] ?? -1) !== 6
                || (int) ($origAfterRetry['json']['run']['accuracy'] ?? -1) !== 60
                || count($origAfterRetry['json']['run']['retryAttempts'] ?? []) !== 1
            ) {
                echo "[FAIL] B13 4/4 retry or preservation of original 6/10 run failed.\n";
                return false;
            }

            // Overlapping histories deduplication check (B13 review note)
            $overlapStart = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 21,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T15:10:00Z']);
            $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'attemptId' => $overlapStart['json']['attemptId'], 'secondsElapsed' => 10,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T15:11:00Z']);
            $multiRetryPrev = $this->httpJson('GET', "{$baseUrl}/api/start.php?retryPreview=1&bankId=sp301", null, $cookie);
            $multiUids = $multiRetryPrev['json']['eligibleQuestionUids'] ?? [];
            if (count($multiUids) !== count(array_unique($multiUids)) || count($multiUids) !== 10) {
                echo "[FAIL] B13 overlapping-history retry deduplication by question_uid failed.\n";
                return false;
            }

            // Archived exclusion variants: archive 1 -> offers 3; archive all 4 -> 0 eligible & suggestLibrary=true (T21)
            $missedUids4 = [
                $m4SrcQs[6]['questionUid'],
                $m4SrcQs[7]['questionUid'],
                $m4SrcQs[8]['questionUid'],
                $m4SrcQs[9]['questionUid'],
            ];
            $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                'action' => 'archive', 'bankId' => 'sp301', 'questionUid' => $missedUids4[0],
            ], $cookie);
            $prevAfterArch1 = $this->httpJson('GET', "{$baseUrl}/api/start.php?retryPreview=1&sourceAttemptId=" . rawurlencode($m4SrcId), null, $cookie);
            if ((int) ($prevAfterArch1['json']['eligibleCount'] ?? -1) !== 3 || (int) ($prevAfterArch1['json']['excludedCount'] ?? -1) !== 1) {
                echo "[FAIL] B13 archiving 1 of 4 missed items did not report 3 eligible and 1 excluded.\n";
                return false;
            }
            for ($a = 1; $a < 4; $a++) {
                $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                    'action' => 'archive', 'bankId' => 'sp301', 'questionUid' => $missedUids4[$a],
                ], $cookie);
            }
            $prevAfterArch4 = $this->httpJson('GET', "{$baseUrl}/api/start.php?retryPreview=1&sourceAttemptId=" . rawurlencode($m4SrcId), null, $cookie);
            $startAfterArch4 = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'practice', 'sourceAttemptId' => $m4SrcId,
            ], $cookie);
            if (
                (int) ($prevAfterArch4['json']['eligibleCount'] ?? -1) !== 0
                || (int) ($prevAfterArch4['json']['excludedCount'] ?? -1) !== 4
                || empty($prevAfterArch4['json']['suggestLibrary'])
                || ($startAfterArch4['json']['code'] ?? '') !== 'ZERO_MATCHES'
                || empty($startAfterArch4['json']['suggestLibrary'])
            ) {
                echo "[FAIL] B13 archiving all 4 missed items did not explain exclusion and suggest Library.\n";
                return false;
            }
            // Restore archived items cleanly
            foreach ($missedUids4 as $muid) {
                $this->httpJson('POST', "{$baseUrl}/api/questions.php", [
                    'action' => 'unarchive', 'bankId' => 'sp301', 'questionUid' => $muid,
                ], $cookie);
            }

            // B14 Summary-only JSON & CSV export validation against source 6/10 result (T24)
            $expJson = $this->httpJson('GET', "{$baseUrl}/api/finish.php?export=json&attemptId=" . rawurlencode($m4SrcId), null, $cookie);
            $expCsv = $this->httpRequest('GET', "{$baseUrl}/api/finish.php?export=csv&attemptId=" . rawurlencode($m4SrcId), null, $cookie);
            $jRun = $expJson['json']['runs'][0] ?? null;
            $csvLines = array_values(array_filter(preg_split('/\r?\n/', trim($expCsv['body'])), static fn (string $l): bool => $l !== ''));
            $csvHeaders = isset($csvLines[0]) ? str_getcsv($csvLines[0]) : [];
            $csvValues = isset($csvLines[1]) ? str_getcsv($csvLines[1]) : [];
            $csvRow = (count($csvHeaders) > 0 && count($csvHeaders) === count($csvValues))
                ? array_combine($csvHeaders, $csvValues)
                : [];
            $csvHasContentType = false;
            foreach ($expCsv['headers'] as $h) {
                if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'text/csv') !== false) {
                    $csvHasContentType = true;
                }
            }
            if (
                $expJson['status'] !== 200
                || ($expJson['json']['exportType'] ?? '') !== 'quizite-summary'
                || ($expJson['json']['schemaType'] ?? '') !== 'summary-only'
                || ($expJson['json']['restorableBackup'] ?? true) !== false
                || !$jRun
                || (int) ($jRun['correctCount'] ?? -1) !== 6
                || (int) ($jRun['wrongCount'] ?? -1) !== 2
                || (int) ($jRun['blankCount'] ?? -1) !== 2
                || (int) ($jRun['accuracy'] ?? -1) !== 60
                || ($jRun['recordedAt'] ?? '') !== '2026-12-29T12:00:00Z'
                || $expCsv['status'] !== 200
                || !$csvHasContentType
                || ($csvRow['exportType'] ?? '') !== 'quizite-summary'
                || ($csvRow['restorableBackup'] ?? '') !== 'false'
                || ($csvRow['recordedAt'] ?? '') !== ($jRun['recordedAt'] ?? '')
                || ($csvRow['mode'] ?? '') !== ($jRun['mode'] ?? '')
                || ($csvRow['correctCount'] ?? '') !== '6'
                || ($csvRow['wrongCount'] ?? '') !== '2'
                || ($csvRow['blankCount'] ?? '') !== '2'
                || ($csvRow['accuracyPct'] ?? '') !== '60'
            ) {
                echo "[FAIL] B14 summary-only CSV/JSON export validation or cross-format parity failed.\n";
                return false;
            }

            echo "[OK]   B13-B14 history filters, pinned r1 detail, D05 edited-key retry notice, 6/10->4/4 retry, overlap dedupe, archive exclusions, and CSV/JSON summary export parity verified.\n";

            // 6c. Verify M5 B15 (versioned backups, negative rejections, empty-target restore + expired Exam T19)
            $overlapAttemptId = (string) ($overlapStart['json']['attemptId'] ?? '');
            $statusBeforeM5 = $this->httpJson('GET', "{$baseUrl}/api/backup.php?action=status", null, $cookie);
            if ($statusBeforeM5['status'] !== 200 || empty($statusBeforeM5['json']['ok'])) {
                echo "[FAIL] B15 GET /api/backup.php?action=status failed.\n";
                return false;
            }

            // Start an untouched 10-item Exam at 16:00:00Z (kept active in workspace snapshot for T19 restored-expiry test)
            $this->httpJson('POST', "{$baseUrl}/api/preferences.php", ['examSecondsPerQuestion' => 60, 'confirmIdentification' => false], $cookie);
            $m5ActiveExam = $this->httpJson('POST', "{$baseUrl}/api/start.php", [
                'mode' => 'exam', 'bankId' => 'sp301', 'type' => 'mcq', 'count' => 10, 'seed' => 31,
            ], $cookie, ['X-Quizite-Test-Now: 2026-12-30T16:00:00Z']);
            $m5ExamId = (string) ($m5ActiveExam['json']['attemptId'] ?? '');
            if ($m5ActiveExam['status'] !== 200 || $m5ExamId === '' || ($m5ActiveExam['json']['deadlineAt'] ?? '') !== '2026-12-30T16:10:00Z') {
                echo "[FAIL] B15 active Exam setup for backup/restore T19 check failed.\n";
                return false;
            }

            // Export full versioned workspace backup
            $bakExport = $this->httpRequest('GET', "{$baseUrl}/api/backup.php?action=export", null, $cookie);
            $bakData = json_decode($bakExport['body'], true);
            if (
                $bakExport['status'] !== 200
                || !is_array($bakData)
                || ($bakData['formatType'] ?? '') !== 'quizite-workspace-backup'
                || ($bakData['schemaVersion'] ?? '') !== '1'
                || ($bakData['restorableBackup'] ?? false) !== true
                || ($bakData['containsCredentials'] ?? true) !== false
                || empty($bakData['integritySha256'])
                || str_contains($bakExport['body'], $tempDataDir)
                || str_contains($bakExport['body'], 'QUIZITE_DB_PASS')
                || (int) ($bakData['counts']['activeAttempts'] ?? 0) !== 1
                || (int) ($bakData['counts']['closedResults'] ?? 0) < 3
            ) {
                echo "[FAIL] B15 workspace backup export failed structure, content, or credential-exclusion checks.\n";
                return false;
            }

            // Negative restore rejection checks on live workspace (T23): damaged JSON, tampered hash, unsupported schema, synthetic summary, REAL B14 JSON, REAL B14 CSV, pre-switch failure
            $preRejectStatus = $this->httpJson('GET', "{$baseUrl}/api/backup.php?action=status", null, $cookie);
            $preRejectCounts = $preRejectStatus['json']['counts'] ?? [];

            $rejDamaged = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'damaged.json', 'rawContent' => '{"formatType":"quizite-workspace-backup",',
            ], $cookie);

            $tamperedObj = $bakData;
            $tamperedObj['tables']['banks'][0]['title'] = 'TAMPERED TITLE';
            $rejTampered = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'tampered.json', 'rawContent' => json_encode($tamperedObj),
            ], $cookie);

            $badVerObj = $bakData;
            $badVerObj['schemaVersion'] = '99';
            $rejVer = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'future-v99.json', 'rawContent' => json_encode($badVerObj),
            ], $cookie);

            $rejSynthSum = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'synthetic-summary.json',
                'rawContent' => json_encode(['exportType' => 'quizite-summary', 'restorableBackup' => false, 'runs' => []]),
            ], $cookie);

            $rejRealB14Json = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'quizite-summary-only-run.json', 'rawContent' => $expJson['body'],
            ], $cookie);

            $rejRealB14Csv = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'quizite-summary-only-run.csv', 'rawContent' => $expCsv['body'],
            ], $cookie);

            $validPreview = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'preview', 'filename' => 'valid-backup.json', 'rawContent' => $bakExport['body'],
            ], $cookie);

            $simFailRestore = $this->httpJson('POST', "{$baseUrl}/api/backup.php", [
                'action' => 'restore', 'filename' => 'valid-backup.json', 'rawContent' => $bakExport['body'],
            ], $cookie, ['X-Quizite-Test-Hook: restore_pre_switch_fail']);

            $postRejectStatus = $this->httpJson('GET', "{$baseUrl}/api/backup.php?action=status", null, $cookie);
            if (
                ($rejDamaged['json']['code'] ?? '') !== 'DAMAGED_BACKUP'
                || ($rejTampered['json']['code'] ?? '') !== 'INTEGRITY_MISMATCH'
                || ($rejVer['json']['code'] ?? '') !== 'UNSUPPORTED_SCHEMA_VERSION'
                || ($rejSynthSum['json']['code'] ?? '') !== 'SUMMARY_EXPORT_NOT_RESTORABLE'
                || ($rejRealB14Json['json']['code'] ?? '') !== 'SUMMARY_EXPORT_NOT_RESTORABLE'
                || ($rejRealB14Csv['json']['code'] ?? '') !== 'SUMMARY_EXPORT_NOT_RESTORABLE'
                || $validPreview['status'] !== 200
                || empty($validPreview['json']['valid'])
                || $simFailRestore['status'] !== 500
                || ($simFailRestore['json']['code'] ?? '') !== 'RESTORE_PRE_SWITCH_FAILED'
                || ($postRejectStatus['json']['counts'] ?? []) !== $preRejectCounts
            ) {
                echo "[FAIL] B15 negative restore rejection, preview cancel, or pre-switch failure guard failed.\n";
                return false;
            }

            // Restore exported backup into a BRAND-NEW EMPTY isolated workspace and verify full parity + expired Exam T19!
            if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                $emptyRestoreDir = $tempDataDir . '/b15_empty_restore';
                $this->ensureDirectory($emptyRestoreDir);
                $bakFilePath = $tempDataDir . '/exported_workspace_backup.json';
                file_put_contents($bakFilePath, $bakExport['body']);

                $b15IsolatedScript = <<<'PHP'
$outDir = $argv[1];
$emptyDir = $argv[2];
$bakFile = $argv[3];
$srcAttemptId = $argv[4];
$retryAttemptId = $argv[5];
$examAttemptId = $argv[6];

putenv("QUIZITE_DATA_DIR={$emptyDir}");
putenv("QUIZITE_DB_DRIVER=sqlite");
putenv("QUIZITE_DB_ENABLED=0");
putenv("QUIZITE_ALLOW_TEST_CLOCK=1");
putenv("QUIZITE_TEST_NOW=2026-12-30T16:02:00Z");

require_once "{$outDir}/api/includes/storage.php";
require_once "{$outDir}/api/includes/helper.php";
require_once "{$outDir}/api/includes/schema_v1.php";
require_once "{$outDir}/api/includes/db.php";
require_once "{$outDir}/api/includes/starter_loader.php";
require_once "{$outDir}/api/includes/content_repository.php";
require_once "{$outDir}/api/includes/attempt_repository.php";
require_once "{$outDir}/api/includes/backup_repository.php";

$raw = (string) file_get_contents($bakFile);
$origBak = json_decode($raw, true);
$restored = quizite_restore_workspace_backup($raw, "exported_workspace_backup.json");
if (empty($restored["ok"]) || empty($restored["restored"])) {
    fwrite(STDERR, "Empty workspace restore failed: " . json_encode($restored) . "\n");
    exit(1);
}

$pdo = quizite_open_store_pdo(false);
if (!$pdo) {
    fwrite(STDERR, "Restored DB failed to open\n");
    exit(1);
}

$reExport = quizite_export_workspace_backup($pdo);
if (($reExport["integritySha256"] ?? "") !== ($origBak["integritySha256"] ?? "")) {
    fwrite(STDERR, "Restored empty workspace SHA-256 mismatch\n");
    exit(1);
}

$prefs = load_preferences_with_fallback(["confirmIdentification" => true, "examSecondsPerQuestion" => 60]);
if ($prefs["confirmIdentification"] !== false || $prefs["examSecondsPerQuestion"] !== 60) {
    fwrite(STDERR, "Restored preferences mismatch: " . json_encode($prefs) . "\n");
    exit(1);
}

$srcDetail = quizite_get_result_detail($pdo, $srcAttemptId);
if (!$srcDetail || (int) $srcDetail["correctCount"] !== 6 || count($srcDetail["retryAttempts"] ?? []) !== 1 || ($srcDetail["retryAttempts"][0]["attemptId"] ?? "") !== $retryAttemptId) {
    fwrite(STDERR, "Restored history or linked retry parity mismatch\n");
    exit(1);
}

// Advance clock past restored Exam deadline (16:10:00Z -> 16:15:00Z) and reopen TWICE (T19)
putenv("QUIZITE_TEST_NOW=2026-12-30T16:15:00Z");
$reopen1 = quizite_load_attempt($pdo, $examAttemptId);
$reopen2 = quizite_load_attempt($pdo, $examAttemptId);
$resCount = (int) $pdo->query("SELECT COUNT(*) FROM attempt_results WHERE attempt_id = " . $pdo->quote($examAttemptId))->fetchColumn();
if (
    empty($reopen1["expired"])
    || ($reopen1["run"]["correctCount"] ?? -1) !== 0
    || ($reopen1["run"]["blankCount"] ?? -1) !== 10
    || ($reopen1["run"]["closeReason"] ?? "") !== "expired"
    || ($reopen2["run"]["resultId"] ?? "") !== ($reopen1["run"]["resultId"] ?? "")
    || $resCount !== 1
) {
    fwrite(STDERR, "Restored expired Exam T19 check failed: " . json_encode([$reopen1, $reopen2, $resCount]) . "\n");
    exit(1);
}

echo "B15_ISOLATED_RESTORE_OK";
PHP;
                $b15Res = $this->runProcess([PHP_BINARY, '-r', $b15IsolatedScript, $outDir, $emptyRestoreDir, $bakFilePath, $m4SrcId, $retryAttemptId, $m5ExamId]);
                if ($b15Res['exitCode'] !== 0 || !str_contains($b15Res['output'], 'B15_ISOLATED_RESTORE_OK')) {
                    echo "[FAIL] B15 empty-workspace restore or expired-Exam T19 check failed:\n{$b15Res['output']}\n";
                    return false;
                }
            }
            echo "[OK]   B15 versioned backup export, damaged/version/real-B14-summary rejections, pre-switch failure guard, empty-workspace SHA-256 restore, and expired-Exam T19 verified.\n";

            // 6d. Verify M5 B16 Confirmed Scoped History Deletion (preview/cancel, interrupted delete rollback, selective delete preserving banks & unselected runs, T25)
            $banksBeforeDel = $this->httpJson('GET', "{$baseUrl}/api/banks.php", null, $cookie);
            $runsBeforeDel = $this->httpJson('GET', "{$baseUrl}/api/finish.php", null, $cookie);
            $beforeDelCount = count($runsBeforeDel['json']['runs'] ?? []);

            $delPreview = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'action'     => 'delete_preview',
                'scope'      => 'selected',
                'attemptIds' => [$overlapAttemptId],
            ], $cookie);
            if (
                $delPreview['status'] !== 200
                || (int) ($delPreview['json']['affectedCount'] ?? -1) !== 1
                || (int) ($delPreview['json']['remainingCount'] ?? -1) !== ($beforeDelCount - 1)
            ) {
                echo "[FAIL] B16 scoped deletion preview returned unexpected scope or counts.\n";
                return false;
            }

            // Simulate interrupted deletion -> must return HTTP 500 error and preserve ALL rows!
            $delFail = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'action'     => 'delete_selected',
                'scope'      => 'selected',
                'attemptIds' => [$overlapAttemptId],
            ], $cookie, ['X-Quizite-Test-Hook: delete_write_fail']);
            $runsAfterFail = $this->httpJson('GET', "{$baseUrl}/api/finish.php", null, $cookie);
            if (
                $delFail['status'] !== 500
                || ($delFail['json']['ok'] ?? true) !== false
                || ($delFail['json']['code'] ?? '') !== 'DELETE_FAILED'
                || count($runsAfterFail['json']['runs'] ?? []) !== $beforeDelCount
            ) {
                echo "[FAIL] B16 interrupted history deletion did not fail safely or dropped records.\n";
                return false;
            }

            // Confirm selective deletion of ONLY $overlapAttemptId -> must preserve $m4SrcId, $retryAttemptId, and all banks/questions!
            $delOk = $this->httpJson('POST', "{$baseUrl}/api/finish.php", [
                'action'     => 'delete_selected',
                'scope'      => 'selected',
                'attemptIds' => [$overlapAttemptId],
            ], $cookie);
            $remainingIds = array_map(static fn (array $r): string => (string) ($r['attemptId'] ?? ''), $delOk['json']['runs'] ?? []);
            $banksAfterDel = $this->httpJson('GET', "{$baseUrl}/api/banks.php", null, $cookie);
            if (
                $delOk['status'] !== 200
                || empty($delOk['json']['ok'])
                || (int) ($delOk['json']['deletedCount'] ?? 0) !== 1
                || in_array($overlapAttemptId, $remainingIds, true)
                || !in_array($m4SrcId, $remainingIds, true)
                || !in_array($retryAttemptId, $remainingIds, true)
                || count($banksAfterDel['json']['banks'] ?? []) !== count($banksBeforeDel['json']['banks'] ?? [])
            ) {
                echo "[FAIL] B16 selective history deletion failed to isolate deleted run or preserve banks/unselected runs.\n";
                return false;
            }
            echo "[OK]   B16 scoped history deletion verified (preview/cancel, interrupted-delete rollback, selective delete preserving banks & unselected runs).\n";

            // 6e. Verify M5 B17 Legacy Migration Rehearsal (overlapping IDs, conflicting keys, repeat idempotency, real B14 rejection, paired rollback)
            $rehearsalScript = $this->rootPath('tools/migration-rehearsal.php');
            if (is_file($rehearsalScript) && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                $b17Res = $this->runProcess([PHP_BINARY, $rehearsalScript, '--json']);
                $b17Json = json_decode($b17Res['output'], true);
                if (
                    $b17Res['exitCode'] !== 0
                    || !is_array($b17Json)
                    || empty($b17Json['ok'])
                    || (int) ($b17Json['pass1']['fabricatedResponses'] ?? -1) !== 0
                    || (int) ($b17Json['pass2Idempotency']['questionsInserted'] ?? -1) !== 0
                    || (int) ($b17Json['pass2Idempotency']['conflictsRecordedNew'] ?? -1) !== 0
                    || (int) ($b17Json['pass2Idempotency']['legacySummariesInserted'] ?? -1) !== 0
                    || empty($b17Json['pairedRollback']['exactParityVerified'])
                ) {
                    echo "[FAIL] B17 legacy migration & paired rollback rehearsal failed:\n{$b17Res['output']}\n";
                    return false;
                }
                echo "[OK]   B17 legacy migration rehearsal verified (JSON+DB conflict preservation, 0 fabricated responses, repeat idempotency, 100% paired rollback parity).\n";
            }

            $this->httpJson('POST', "{$baseUrl}/api/finish.php", ['action' => 'clear'], $cookie);

            // 7. Verify B06 idempotent starter bank loading, provenance reconciliation, and SQLite backup in clean subdir
            if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                $b06Dir = $tempDataDir . '/b06_isolated';
                $this->ensureDirectory($b06Dir);
                $b06Check = <<<'PHP'
$outDir = $argv[1];
$tempDir = $argv[2];
putenv("QUIZITE_DATA_DIR={$tempDir}");
putenv("QUIZITE_DB_DRIVER=sqlite");
putenv("QUIZITE_DB_ENABLED=0");
require_once "{$outDir}/api/includes/storage.php";
require_once "{$outDir}/api/includes/helper.php";
require_once "{$outDir}/api/includes/schema_v1.php";
require_once "{$outDir}/api/includes/db.php";
require_once "{$outDir}/api/includes/starter_loader.php";

$r1 = quizite_initialize_starter_store();
$r2 = quizite_initialize_starter_store();

if ($r1["inserted"] !== 25 || $r1["skippedExisting"] !== 0 || $r1["totalActive"] !== 25 || $r1["mcqCount"] !== 20 || $r1["identificationCount"] !== 5) {
    fwrite(STDERR, "First load mismatch: " . json_encode($r1) . "\n");
    exit(1);
}
if ($r2["inserted"] !== 0 || $r2["skippedExisting"] !== 25 || $r2["totalActive"] !== 25 || $r2["openConflicts"] !== 3) {
    fwrite(STDERR, "Second idempotent load mismatch: " . json_encode($r2) . "\n");
    exit(1);
}

$mapped = [];
foreach ($r1["reconciledSeedMatches"] as $m) {
    $mapped[$m["fallbackId"]] = $m["matchedTrackedId"];
}
if ($mapped !== [1 => 3, 2 => 21, 3 => 22]) {
    fwrite(STDERR, "Fallback reconciliation mismatch: " . json_encode($mapped) . "\n");
    exit(1);
}

$pdo = quizite_open_store_pdo(false);
$pub = quizite_fetch_published_questions($pdo, "sp301");
if (count($pub) !== 25 || empty($pub[0]["questionUid"]) || empty($pub[0]["revisionId"]) || count($pub[0]["choices"] ?? []) !== 4) {
    fwrite(STDERR, "Published v1 fetch mismatch\n");
    exit(1);
}

$bak = quizite_create_sqlite_backup($pdo, "{$tempDir}/verified_backup.sqlite");
if (empty($bak["ok"]) || $bak["integrity"] !== "ok") {
    fwrite(STDERR, "SQLite backup verification failed\n");
    exit(1);
}
echo "B06_SQLITE_OK";
PHP;
                $b06Res = $this->runProcess([PHP_BINARY, '-r', $b06Check, $outDir, $b06Dir]);
                if ($b06Res['exitCode'] !== 0 || !str_contains($b06Res['output'], 'B06_SQLITE_OK')) {
                    echo "[FAIL] B06 versioned starter loader check failed:\n{$b06Res['output']}\n";
                    return false;
                }
                echo "[OK]   B06 versioned SQLite loader verified (25 items twice, 0 duplicates, fallback 1->3/2->21/3->22 reconciled, backup ok).\n";
            }

            // 8. Confirm repo seed files untouched
            foreach ($seedPaths as $rel) {
                if (hash_file('sha256', $this->rootPath($rel)) !== $preSeedHashes[$rel]) {
                    echo "[FAIL] Tracked seed file was modified during verification: {$rel}\n";
                    return false;
                }
            }
            echo "[OK]   Tracked api/data/* seed files verified 100% unchanged.\n";

            return true;
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            @proc_terminate($proc);
            @proc_close($proc);
            $this->removeDirectory($tempDataDir);
        }
    }

    private function verifyStaticBundle(string $outDir): bool
    {
        // Confirm zero PHP files anywhere inside dist/cf-static
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with(strtolower($file->getFilename()), '.php')) {
                echo "[FAIL] PHP file found inside static bundle: {$file->getFilename()}\n";
                return false;
            }
        }
        echo "[OK]   Zero .php files present in dist/cf-static.\n";

        $bankCheck = $this->validateQuestionBank($outDir . '/data/questions.json');
        if (!$bankCheck['ok'] || $bankCheck['total'] !== 25) {
            echo "[FAIL] Static data/questions.json validation failed.\n";
            return false;
        }
        echo "[OK]   Static data/questions.json valid ({$bankCheck['total']} items: {$bankCheck['mcq']} MCQ, {$bankCheck['identification']} identification).\n";

        $runtimeJs = (string) file_get_contents($outDir . '/assets/js/runtime-config.js');
        if (!str_contains($runtimeJs, '"mode": "static"')) {
            echo "[FAIL] Generated runtime-config.js is not configured for static mode.\n";
            return false;
        }
        echo "[OK]   Generated runtime-config.js targets static mode.\n";

        $nodeBin = $this->findExecutable('node');
        if ($nodeBin === null) {
            echo "[WARN] Node.js not available on PATH; skipped automated JS engine parity execution (static bundle structure verified).\n";
            return true;
        }

        $enginePath = $outDir . '/assets/js/static-engine.js';
        $bankPath = $outDir . '/data/questions.json';

        $jsTest = <<<'JS'
const fs = require("fs");
const assert = require("assert");
const enginePath = process.argv[1];
const bankPath = process.argv[2];
const StaticEngine = require(enginePath);
const bank = JSON.parse(fs.readFileSync(bankPath, "utf8"));

(async () => {
  const mem = new Map();
  const storage = {
    getItem: (k) => (mem.has(k) ? mem.get(k) : null),
    setItem: (k, v) => mem.set(k, String(v)),
    removeItem: (k) => mem.delete(k)
  };
  const fixedNow = () => new Date("2026-12-29T00:00:00.000Z");
  const engine = StaticEngine.create(
    { staticDataUrl: "data/questions.json" },
    { storage, now: fixedNow, rng: () => 0.5, loadBank: async () => bank }
  );

  // Preferences & clamping
  const p0 = await engine.getPreferences();
  assert.strictEqual(p0.ok, true);
  assert.strictEqual(p0.preferences.confirmIdentification, true);
  assert.strictEqual(p0.preferences.examSecondsPerQuestion, 60);

  const p1 = await engine.savePreferences({ examSecondsPerQuestion: 999, confirmIdentification: false });
  assert.strictEqual(p1.preferences.examSecondsPerQuestion, 300);
  assert.strictEqual(p1.preferences.confirmIdentification, false);

  // Eligibility, insufficient count & Quick Review
  const elig = await engine.checkEligibility({ type: "identification" });
  assert.strictEqual(elig.eligibleCount, 5);
  const insuff = await engine.startRun({ mode: "practice", type: "identification", count: 10 });
  assert.strictEqual(insuff.ok, false);
  assert.strictEqual(insuff.code, "INSUFFICIENT_ITEMS");
  const qr = await engine.startRun({ quickReview: true });
  assert.strictEqual(qr.ok, true);
  assert.strictEqual(qr.mode, "practice");
  assert.strictEqual(qr.total, 5);

  // Start full 25-item run: zero leaked keys, shuffled choices carry choiceId
  const run = await engine.startRun({ mode: "practice", topic: "all" });
  assert.strictEqual(run.ok, true);
  assert.strictEqual(run.total, 25);
  for (const q of run.questions) {
    assert.strictEqual("answerIndex" in q, false);
    assert.strictEqual("answer" in q, false);
    assert.strictEqual("rationale" in q, false);
  }

  // Grade MCQ by choiceId matching canonical key + verify Practice lock rejects re-grade
  const mcq = run.questions.find((q) => q.type === "mcq");
  const origMcq = bank.find((b) => b.id === mcq.id);
  const keyChoice = mcq.choices.find((c) => c.text === origMcq.options[origMcq.answerIndex]);
  assert.ok(keyChoice);
  const g1 = await engine.gradeAnswer({ attemptItemId: mcq.attemptItemId, choiceId: keyChoice.id });
  assert.strictEqual(g1.isCorrect, true);
  assert.strictEqual(g1.isLocked, true);
  assert.strictEqual(g1.score, 1);

  let lockThrown = false;
  try {
    await engine.gradeAnswer({ attemptItemId: mcq.attemptItemId, choiceId: keyChoice.id });
  } catch (err) {
    lockThrown = (err.code === "RESPONSE_LOCKED");
  }
  assert.strictEqual(lockThrown, true);

  // Strict-case identification (IoT, id 24)
  const iot = run.questions.find((q) => q.id === 24);
  assert.ok(iot && iot.caseSensitive === true);
  const gStrictWrong = await engine.gradeAnswer({ attemptItemId: iot.attemptItemId, answerText: "iot" });
  assert.strictEqual(gStrictWrong.isCorrect, false);

  // Case-insensitive identification with extra whitespace (Human agency, id 25)
  const human = run.questions.find((q) => q.id === 25);
  const gInsensitive = await engine.gradeAnswer({ attemptItemId: human.attemptItemId, answerText: "  human   AGENCY " });
  assert.strictEqual(gInsensitive.isCorrect, true);
  assert.strictEqual(gInsensitive.score, 2);

  // Finish: 2 correct, 1 wrong, 22 blank => 23 review items, accuracy 8%
  const finished = await engine.finishRun({ secondsElapsed: 33 });
  assert.strictEqual(finished.ok, true);
  assert.strictEqual(finished.run.correctCount, 2);
  assert.strictEqual(finished.run.wrongCount, 1);
  assert.strictEqual(finished.run.blankCount, 22);
  assert.strictEqual(finished.run.missed.length, 23);
  assert.strictEqual(finished.run.recordedAt, "2026-12-29T00:00:00.000Z");

  // M3 Exam parity: live Exam omits keys/score, allows flag + revision, rejects stale expectedVersion, replays operationId
  const examRun = await engine.startRun({ mode: "exam", type: "mcq", count: 5 });
  assert.strictEqual(examRun.ok, true);
  assert.strictEqual("score" in examRun, false);
  const exItem = examRun.questions[0];
  const exFlag = await engine.toggleFlag({ attemptItemId: exItem.attemptItemId, isFlagged: true, operationId: "st-flg-1" });
  assert.strictEqual(exFlag.isFlagged, true);
  const exV1 = await engine.gradeAnswer({ attemptItemId: exItem.attemptItemId, choiceId: exItem.choices[0].id, expectedVersion: 0, operationId: "st-op-1" });
  assert.strictEqual(exV1.version, 1);
  assert.strictEqual("isCorrect" in exV1, false);
  assert.strictEqual("correctAnswer" in exV1, false);
  assert.strictEqual("score" in exV1, false);
  const exReplay = await engine.gradeAnswer({ attemptItemId: exItem.attemptItemId, choiceId: exItem.choices[0].id, expectedVersion: 0, operationId: "st-op-1" });
  assert.strictEqual(exReplay.replayed, true);
  const exV2 = await engine.gradeAnswer({ attemptItemId: exItem.attemptItemId, choiceId: exItem.choices[1].id, expectedVersion: 1, operationId: "st-op-2" });
  assert.strictEqual(exV2.version, 2);
  let staleHit = false;
  try {
    await engine.gradeAnswer({ attemptItemId: exItem.attemptItemId, choiceId: exItem.choices[0].id, expectedVersion: 1, operationId: "st-op-stale" });
  } catch (err) {
    staleHit = err.code === "STALE_VERSION";
  }
  assert.strictEqual(staleHit, true);
  const exFin = await engine.finishRun({ secondsElapsed: 40, operationId: "st-fin-1" });
  assert.strictEqual(exFin.ok, true);
  assert.strictEqual(exFin.run.total, 5);

  // M4 parity: history filters, pinned detail, separate retry preserving original run, and CSV/JSON summary export parity
  const examOnlyRuns = await engine.getPastRuns({ mode: "exam" });
  assert.strictEqual(examOnlyRuns.runs.length, 1);
  assert.strictEqual(examOnlyRuns.runs[0].attemptId, exFin.run.attemptId);

  const detRes = await engine.getRunDetail(exFin.run.attemptId);
  assert.strictEqual(detRes.ok, true);
  assert.strictEqual(Array.isArray(detRes.run.items), true);
  assert.strictEqual(detRes.run.items.length, 5);

  const retryPlan = await engine.previewRetry({ sourceAttemptId: exFin.run.attemptId });
  assert.strictEqual(retryPlan.ok, true);
  assert.strictEqual(retryPlan.eligibleCount, exFin.run.missed.length);

  if (retryPlan.eligibleCount > 0) {
    const retryRun = await engine.startRun({ mode: "practice", sourceAttemptId: exFin.run.attemptId });
    assert.strictEqual(retryRun.ok, true);
    assert.strictEqual(retryRun.isRetry, true);
    assert.strictEqual(retryRun.sourceAttemptId, exFin.run.attemptId);
    assert.strictEqual(retryRun.total, retryPlan.eligibleCount);
    const retryFin = await engine.finishRun({ secondsElapsed: 20 });
    assert.strictEqual(retryFin.ok, true);
    const srcStill = await engine.getRunDetail(exFin.run.attemptId);
    assert.strictEqual(srcStill.run.score, exFin.run.score);
    assert.strictEqual(srcStill.run.retryAttempts.length, 1);
  }

  const expJ = await engine.exportSummary({ format: "json", params: { attemptId: exFin.run.attemptId } });
  const expC = await engine.exportSummary({ format: "csv", params: { attemptId: exFin.run.attemptId } });
  const parsedJ = JSON.parse(expJ.content);
  assert.strictEqual(parsedJ.exportType, "quizite-summary");
  assert.strictEqual(parsedJ.restorableBackup, false);
  assert.strictEqual(parsedJ.runs.length, 1);
  assert.ok(expC.content.includes('"quizite-summary","false"'));
  assert.ok(expC.content.includes(parsedJ.runs[0].recordedAt));

  // M5 parity: scoped selective history deletion & summary-export restore rejection
  const beforeScoped = await engine.getPastRuns();
  const prevDel = await engine.previewDeleteHistory({ scope: "selected", attemptIds: [exFin.run.attemptId] });
  assert.strictEqual(prevDel.ok, true);
  assert.strictEqual(prevDel.affectedCount, 1);
  const doneDel = await engine.deleteHistory({ scope: "selected", attemptIds: [exFin.run.attemptId] });
  assert.strictEqual(doneDel.ok, true);
  assert.strictEqual(doneDel.deletedCount, 1);
  assert.strictEqual(doneDel.runs.length, beforeScoped.runs.length - 1);
  assert.strictEqual(doneDel.runs.some((r) => r.attemptId === exFin.run.attemptId), false);

  const staticRejSum = await engine.previewBackupRestore({ rawContent: expC.content, filename: "summary.csv" });
  assert.strictEqual(staticRejSum.ok, false);
  assert.strictEqual(staticRejSum.code, "SUMMARY_EXPORT_NOT_RESTORABLE");

  const cleared = await engine.clearPastRuns();
  assert.strictEqual(cleared.ok, true);
  assert.strictEqual(cleared.runs.length, 0);
  console.log("STATIC_PARITY_OK");
})().catch((err) => {
  console.error(err);
  process.exit(1);
});
JS;

        $res = $this->runProcess([$nodeBin, '-e', $jsTest, $enginePath, $bankPath]);
        if ($res['exitCode'] !== 0 || !str_contains($res['output'], 'STATIC_PARITY_OK')) {
            echo "[FAIL] Static engine parity verification failed:\n{$res['output']}\n";
            return false;
        }

        echo "[OK]   Static engine contract parity verified via Node (Practice, Exam privacy/flags/versions, History filters/detail, Retry, Summary exports, Scoped delete).\n";
        return true;
    }

    /** @return array{ok:bool,error?:string,total?:int,mcq?:int,identification?:int} */
    private function validateQuestionBank(string $path): array
    {
        if (!is_file($path)) {
            return ['ok' => false, 'error' => 'File not found'];
        }
        $rows = json_decode((string) file_get_contents($path), true);
        if (!is_array($rows) || empty($rows)) {
            return ['ok' => false, 'error' => 'Invalid or empty JSON array'];
        }

        $seenIds = [];
        $mcq = 0;
        $identification = 0;

        foreach ($rows as $idx => $row) {
            if (!is_array($row)) {
                return ['ok' => false, 'error' => "Row {$idx} is not an object"];
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || isset($seenIds[$id])) {
                return ['ok' => false, 'error' => "Invalid or duplicate question ID at row {$idx}"];
            }
            $seenIds[$id] = true;

            $type = (string) ($row['type'] ?? '');
            if ($type === 'mcq') {
                $opts = $row['options'] ?? null;
                $ansIdx = $row['answerIndex'] ?? null;
                if (!is_array($opts) || count($opts) < 2 || !is_int($ansIdx) || !isset($opts[$ansIdx])) {
                    return ['ok' => false, 'error' => "Invalid MCQ options/answerIndex for ID {$id}"];
                }
                $mcq++;
            } elseif ($type === 'identification') {
                if (trim((string) ($row['answer'] ?? '')) === '') {
                    return ['ok' => false, 'error' => "Empty identification answer for ID {$id}"];
                }
                $identification++;
            } else {
                return ['ok' => false, 'error' => "Unsupported question type '{$type}' for ID {$id}"];
            }
        }

        return [
            'ok'             => true,
            'total'          => count($rows),
            'mcq'            => $mcq,
            'identification' => $identification,
        ];
    }

    /** @param array<string, mixed> $runtime */
    private function renderRuntimeConfigJs(string $targetId, array $runtime): string
    {
        $json = json_encode($runtime, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return "/**\n * Generated by tools/deploy-manager.php for target: {$targetId}\n */\n"
            . "window.QUIZITE_RUNTIME = Object.freeze({$json});\n";
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $manifest
     */
    private function isBuildFresh(array $target, string $outDir, array $manifest): bool
    {
        $files = $manifest['files'] ?? null;
        if (!is_array($files)) {
            return false;
        }

        foreach ($target['copyMap'] as $entry) {
            $src = $this->rootPath((string) $entry['from']);
            $relDest = ltrim(str_replace('\\', '/', (string) $entry['to']), '/');
            if (!is_file($src) || !isset($files[$relDest])) {
                return false;
            }
            $bytes = (string) file_get_contents($src);
            if (($entry['eol'] ?? null) === 'lf') {
                $bytes = str_replace("\r\n", "\n", $bytes);
            }
            if (hash('sha256', $bytes) !== $files[$relDest]) {
                return false;
            }
        }

        $runtimeRel = ltrim(str_replace('\\', '/', (string) $target['generatedRuntimeConfig']), '/');
        $expectedRuntime = $this->renderRuntimeConfigJs((string) $manifest['target'], (array) $target['runtime']);
        if (($files[$runtimeRel] ?? '') !== hash('sha256', $expectedRuntime)) {
            return false;
        }

        return is_file($outDir . '/' . $runtimeRel);
    }

    /** @return list<string>|null */
    private function resolveTargets(string $arg): ?array
    {
        $allIds = array_keys($this->registry['targets']);
        if ($arg === 'all') {
            return $allIds;
        }
        if (isset($this->registry['targets'][$arg])) {
            return [$arg];
        }
        $valid = implode(', ', $allIds);
        $this->fail("Unknown target '{$arg}'. Valid targets: {$valid}, all");
        return null;
    }

    /** @return array{branch:string,sha:string} */
    private function getGitInfo(): array
    {
        $branchRes = $this->runProcess(['git', '-C', $this->rootDir, 'rev-parse', '--abbrev-ref', 'HEAD']);
        $shaRes = $this->runProcess(['git', '-C', $this->rootDir, 'rev-parse', 'HEAD']);
        $branch = $branchRes['exitCode'] === 0 ? trim($branchRes['output']) : '';
        $sha = $shaRes['exitCode'] === 0 ? trim($shaRes['output']) : '';
        return [
            'branch' => $branch !== '' ? $branch : 'unknown',
            'sha'    => $sha !== '' ? $sha : 'unknown',
        ];
    }

    /**
     * @param list<string> $cmd
     * @return array{exitCode:int,output:string}
     */
    private function runProcess(array $cmd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmd, $descriptors, $pipes, $this->rootDir);
        if (!is_resource($proc)) {
            return ['exitCode' => 1, 'output' => 'Failed to execute process'];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return ['exitCode' => $code, 'output' => trim($stdout . "\n" . $stderr)];
    }

    private function findExecutable(string $name): ?string
    {
        $cmd = PHP_OS_FAMILY === 'Windows' ? ['where', $name] : ['which', $name];
        $res = $this->runProcess($cmd);
        if ($res['exitCode'] !== 0 || $res['output'] === '') {
            return null;
        }
        $lines = preg_split('/\r?\n/', $res['output']);
        return !empty($lines[0]) ? trim($lines[0]) : null;
    }

    private function findFreePort(): ?int
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            return null;
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if (!is_string($name) || !str_contains($name, ':')) {
            return null;
        }
        $parts = explode(':', $name);
        return (int) end($parts);
    }

    private function waitForPort(string $host, int $port, int $timeoutMs): bool
    {
        $deadline = microtime(true) + ($timeoutMs / 1000);
        while (microtime(true) < $deadline) {
            $conn = @fsockopen($host, $port, $errno, $errstr, 0.1);
            if (is_resource($conn)) {
                fclose($conn);
                return true;
            }
            usleep(50000);
        }
        return false;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<string> $extraHeaders
     * @return array{status:int,body:string,cookie:string,headers:list<string>}
     */
    private function httpRequest(string $method, string $url, ?array $payload, string $cookie, array $extraHeaders = []): array
    {
        $headers = ['Accept: application/json, text/html'];
        $content = '';

        if ($cookie !== '') {
            $headers[] = 'Cookie: ' . $cookie;
        }
        foreach ($extraHeaders as $eh) {
            if (is_string($eh) && trim($eh) !== '') {
                $headers[] = trim($eh);
            }
        }
        if ($payload !== null) {
            $content = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Content-Length: ' . strlen($content);
        }

        $context = stream_context_create([
            'http' => [
                'method'        => $method,
                'header'        => implode("\r\n", $headers) . "\r\n",
                'content'       => $content,
                'ignore_errors' => true,
                'timeout'       => 5,
            ],
        ]);

        $body = (string) @file_get_contents($url, false, $context);
        $respHeaders = isset($http_response_header) && is_array($http_response_header)
            ? array_values($http_response_header)
            : [];

        $status = 0;
        if (!empty($respHeaders[0]) && preg_match('/HTTP\/\S+\s+(\d{3})/', $respHeaders[0], $m)) {
            $status = (int) $m[1];
        }

        $newCookie = '';
        foreach ($respHeaders as $h) {
            if (stripos($h, 'Set-Cookie:') === 0) {
                $cookieVal = trim(substr($h, strlen('Set-Cookie:')));
                $semi = strpos($cookieVal, ';');
                $newCookie = $semi !== false ? substr($cookieVal, 0, $semi) : $cookieVal;
            }
        }

        return [
            'status'  => $status,
            'body'    => $body,
            'cookie'  => $newCookie,
            'headers' => $respHeaders,
        ];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<string> $extraHeaders
     * @return array{status:int,json:array<string,mixed>|null,body:string,cookie:string}
     */
    private function httpJson(string $method, string $url, ?array $payload, string &$cookie, array $extraHeaders = []): array
    {
        $res = $this->httpRequest($method, $url, $payload, $cookie, $extraHeaders);
        if ($res['cookie'] !== '') {
            $cookie = $res['cookie'];
        }
        $decoded = json_decode($res['body'], true);
        return [
            'status' => $res['status'],
            'json'   => is_array($decoded) ? $decoded : null,
            'body'   => $res['body'],
            'cookie' => $res['cookie'],
        ];
    }

    private function rootPath(string $rel): string
    {
        return $this->rootDir . '/' . ltrim(str_replace('\\', '/', $rel), '/');
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create directory: {$dir}");
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, "[ERROR] {$message}\n");
        return 1;
    }
}

try {
    $manager = new QuiziteDeployManager(dirname(__DIR__));
    exit($manager->run($argv));
} catch (Throwable $e) {
    fwrite(STDERR, "[FATAL] {$e->getMessage()}\n");
    exit(1);
}

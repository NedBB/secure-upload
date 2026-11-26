<?php

declare(strict_types=1);

if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/../src/UploadException.php';
    require __DIR__ . '/../src/Uploader.php';
}

use SecureUpload\Uploader;
use SecureUpload\UploadException;

// Track any unexpected PHP warnings/notices (ignoring suppressed @ calls)
$phpWarnings = [];
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$phpWarnings): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    $phpWarnings[] = "{$message} ({$file}:{$line})";
    return true;
});

/**
 * Generate sample file bytes whose magic header matches the requested realContent.
 */
function buildPayload(string $realContent, ?int $sizeMB = null): string
{
    $header = match ($realContent) {
        'jpg', 'jpeg' => "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xDB\x00\x43\x00"
            . str_repeat("\x08", 64) . "\xFF\xD9",
        'png' => "\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x02\x00\x00\x00\x90wS\xDE"
            . "\x00\x00\x00\x00IEND\xAEB`\x82",
        'gif' => "GIF89a\x01\x00\x01\x00\x00\x00\x00;",
        'webp' => "RIFF\x1A\x00\x00\x00WEBPVP8 \x0E\x00\x00\x00\x30\x01\x00\x9D\x01\x2A\x01\x00\x01\x00\x01\x40\x25\xA4\x00\x03\x70\x00\xFE\xFB\x94\x00\x00",
        'pdf' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n",
        'php-script' => "<?php echo 'hello'; ?>\n",
        'exe' => "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00" . str_repeat("\x00", 64),
        'empty' => '',
        default => throw new RuntimeException("Unknown realContent fixture: {$realContent}"),
    };

    if ($sizeMB !== null) {
        $targetBytes = $sizeMB * 1024 * 1024;
        if (strlen($header) < $targetBytes) {
            return $header . str_repeat("\x00", $targetBytes - strlen($header));
        }
    }

    return $header;
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    @chmod($dir, 0750);
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            removeDirRecursive($path);
        } else {
            @chmod($path, 0640);
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$passed = 0;
$failed = 0;

function recordResult(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

/**
 * Assert that a callable throws UploadException with the expected code and no path leaks.
 *
 * @param list<string> $forbiddenSubstrings
 */
function assertThrowsCode(string $label, string $expectedCode, callable $fn, array $forbiddenSubstrings = []): void
{
    try {
        $fn();
        recordResult($label, false, "Expected {$expectedCode}, no exception thrown");
    } catch (UploadException $e) {
        $actual = $e->getErrorCode();
        if ($actual !== $expectedCode) {
            recordResult($label, false, "Expected {$expectedCode}, got {$actual}");
            return;
        }
        if ($e->getMessage() !== $expectedCode) {
            recordResult($label, false, "Message '{$e->getMessage()}' does not match error code");
            return;
        }
        foreach ($forbiddenSubstrings as $secret) {
            if ($secret !== '' && str_contains($e->getMessage(), $secret)) {
                recordResult($label, false, 'Error message leaked sensitive path/detail');
                return;
            }
        }
        recordResult($label, true);
    } catch (Throwable $e) {
        recordResult($label, false, 'Unexpected ' . get_class($e) . ': ' . $e->getMessage());
    }
}

function makeTempFile(string $dir, string $prefix, string $content): string
{
    $path = $dir . DIRECTORY_SEPARATOR . $prefix . '_' . bin2hex(random_bytes(4));
    file_put_contents($path, $content);
    return $path;
}

function cleanDirFiles(string $dir): void
{
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $existing) {
        @unlink($dir . DIRECTORY_SEPARATOR . $existing);
    }
}

$workRoot   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secure_upload_test_' . bin2hex(random_bytes(6));
$storageDir = $workRoot . DIRECTORY_SEPARATOR . 'storage';
$tmpUploads = $workRoot . DIRECTORY_SEPARATOR . 'tmp';

mkdir($storageDir, 0750, true);
mkdir($tmpUploads, 0750, true);

try {
    $casesJson = file_get_contents(__DIR__ . '/../test-case.json');
    if ($casesJson === false) {
        throw new RuntimeException('Could not read test-case.json');
    }
    /** @var list<array<string,mixed>> $cases */
    $cases = json_decode($casesJson, true, 512, JSON_THROW_ON_ERROR);

    $uploader = new Uploader([
        'storageDir'        => $storageDir,
        'requireHttpUpload' => false,
    ]);

    $realStorageDir = realpath($storageDir);

    echo "=== Running test-case.json ===\n";

    foreach ($cases as $idx => $case) {
        $name        = (string) $case['name'];
        $filename    = (string) $case['filename'];
        $realContent = (string) $case['realContent'];
        $expect      = (string) $case['expect'];
        $sizeMB      = isset($case['sizeMB']) ? (int) $case['sizeMB'] : null;

        cleanDirFiles($storageDir);

        $payload = buildPayload($realContent, $sizeMB);
        $tmpFile = makeTempFile($tmpUploads, "case_{$idx}", $payload);

        $fileEntry = [
            'name'     => $filename,
            'tmp_name' => $tmpFile,
            'error'    => UPLOAD_ERR_OK,
            'size'     => strlen($payload),
        ];

        try {
            $result = $uploader->handle($fileEntry);

            if ($expect !== 'ACCEPT') {
                recordResult($name, false, "Expected {$expect}, but upload was ACCEPTED as {$result['storedName']}");
                continue;
            }

            $storedPath  = $realStorageDir . DIRECTORY_SEPARATOR . $result['storedName'];
            $nameValid   = preg_match('/^[0-9a-f]{32}\.[a-z0-9]+$/', $result['storedName']) === 1;
            $exists      = is_file($storedPath);
            $contained   = dirname(realpath($storedPath) ?: '') === $realStorageDir;
            $perms       = $exists ? (fileperms($storedPath) & 0777) : -1;
            $notExec     = $exists && (($perms & 0111) === 0);
            $noOrigMeta  = !array_key_exists('originalName', $result);

            $ok = $nameValid && $exists && $contained && $perms === 0640 && $notExec && $noOrigMeta;
            $detail = $ok ? '' : sprintf(
                'nameValid=%s exists=%s contained=%s perms=%04o noOrigMeta=%s',
                $nameValid ? 'true' : 'false',
                $exists ? 'true' : 'false',
                $contained ? 'true' : 'false',
                $perms,
                $noOrigMeta ? 'true' : 'false'
            );
            recordResult($name, $ok, $detail);
        } catch (UploadException $e) {
            $actual = $e->getErrorCode();
            $leakedPath = str_contains($e->getMessage(), $storageDir)
                || ($realStorageDir !== false && str_contains($e->getMessage(), $realStorageDir))
                || str_contains($e->getMessage(), $tmpFile);
            $leftovers = array_values(array_diff(scandir($storageDir) ?: [], ['.', '..']));

            if ($expect === 'ACCEPT') {
                recordResult($name, false, "Expected ACCEPT, got {$actual}");
            } elseif ($actual !== $expect) {
                recordResult($name, false, "Expected {$expect}, got {$actual}");
            } elseif ($leakedPath) {
                recordResult($name, false, 'Error message leaked a file path');
            } elseif ($leftovers !== []) {
                recordResult($name, false, 'Leftover files in storageDir: ' . implode(', ', $leftovers));
            } else {
                recordResult($name, true);
            }
        }
    }

    echo "\n=== Running configuration checks ===\n";

    $sensitive = array_filter([$storageDir, $realStorageDir ?: '', $workRoot]);

    assertThrowsCode('missing storageDir throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function (): void {
        new Uploader([]);
    }, $sensitive);

    assertThrowsCode('non-existent storageDir throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($workRoot): void {
        new Uploader(['storageDir' => $workRoot . '/does_not_exist']);
    }, $sensitive);

    $notADir = makeTempFile($workRoot, 'not_a_dir', 'x');
    assertThrowsCode('file path as storageDir throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($notADir): void {
        new Uploader(['storageDir' => $notADir]);
    }, array_merge($sensitive, [$notADir]));

    $readOnlyDir = $workRoot . DIRECTORY_SEPARATOR . 'readonly';
    mkdir($readOnlyDir, 0500, true);
    if (!is_writable($readOnlyDir)) {
        assertThrowsCode('unwritable storageDir throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($readOnlyDir): void {
            new Uploader(['storageDir' => $readOnlyDir]);
        }, array_merge($sensitive, [$readOnlyDir]));
    }
    @chmod($readOnlyDir, 0750);

    assertThrowsCode('null byte in storageDir throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir . "\0"]);
    }, $sensitive);

    assertThrowsCode('empty allowedTypes throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'allowedTypes' => []]);
    }, $sensitive);

    assertThrowsCode('blocked-only allowedTypes throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'allowedTypes' => ['php', 'exe']]);
    }, $sensitive);

    assertThrowsCode('unknown extension in allowedTypes throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'allowedTypes' => ['jpg', 'svg']]);
    }, $sensitive);

    assertThrowsCode('non-string entry in allowedTypes throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'allowedTypes' => [['jpg']]]);
    }, $sensitive);

    assertThrowsCode('zero maxFileSize throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'maxFileSize' => 0]);
    }, $sensitive);

    assertThrowsCode('negative maxFileSize throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'maxFileSize' => -1024]);
    }, $sensitive);

    assertThrowsCode('non-int maxFileSize throws CONFIG_ERROR', UploadException::CONFIG_ERROR, static function () use ($storageDir): void {
        new Uploader(['storageDir' => $storageDir, 'maxFileSize' => '5MB']);
    }, $sensitive);

    echo "\n=== Running always-blocked extension checks ===\n";

    $allBlocked = ['php', 'phtml', 'phar', 'php5', 'jsp', 'asp', 'aspx', 'exe', 'sh', 'bat', 'htaccess'];
    $mixedUploader = new Uploader([
        'storageDir'        => $storageDir,
        'allowedTypes'      => array_merge(['jpg'], $allBlocked),
        'requireHttpUpload' => false,
    ]);
    $jpgTmp = makeTempFile($tmpUploads, 'blocked_check', buildPayload('jpg'));
    $allBlockedRejected = true;
    $blockedFailDetail  = '';
    foreach ($allBlocked as $blockedExt) {
        $testName = $blockedExt === 'htaccess' ? '.htaccess' : "evil.{$blockedExt}";
        try {
            $mixedUploader->handle([
                'name'     => $testName,
                'tmp_name' => $jpgTmp,
                'error'    => UPLOAD_ERR_OK,
                'size'     => filesize($jpgTmp),
            ]);
            $allBlockedRejected = false;
            $blockedFailDetail  = "Accepted {$testName}";
            break;
        } catch (UploadException $e) {
            if ($e->getErrorCode() !== UploadException::TYPE_NOT_ALLOWED) {
                $allBlockedRejected = false;
                $blockedFailDetail  = "{$testName} threw {$e->getErrorCode()} instead of TYPE_NOT_ALLOWED";
                break;
            }
        }
    }
    recordResult('all 11 always-blocked extensions rejected even when in allowedTypes', $allBlockedRejected, $blockedFailDetail);

    echo "\n=== Running validation order & content checks ===\n";

    // Step 1 before Step 2: oversized blocked extension must fail with FILE_TOO_LARGE
    $smallLimitUploader = new Uploader([
        'storageDir'        => $storageDir,
        'maxFileSize'       => 64,
        'requireHttpUpload' => false,
    ]);
    $oversizedPhp = makeTempFile($tmpUploads, 'big_php', str_repeat('A', 128));
    assertThrowsCode('oversized blocked file fails with FILE_TOO_LARGE first', UploadException::FILE_TOO_LARGE, static function () use ($smallLimitUploader, $oversizedPhp): void {
        $smallLimitUploader->handle([
            'name'     => 'huge.php',
            'tmp_name' => $oversizedPhp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($oversizedPhp),
        ]);
    }, $sensitive);

    // Step 2 before Step 3: disallowed extension with real PDF bytes fails with TYPE_NOT_ALLOWED
    $pdfTmp = makeTempFile($tmpUploads, 'disallowed_pdf', buildPayload('pdf'));
    assertThrowsCode('disallowed extension fails with TYPE_NOT_ALLOWED before MIME check', UploadException::TYPE_NOT_ALLOWED, static function () use ($uploader, $pdfTmp): void {
        $uploader->handle([
            'name'     => 'doc.pdf',
            'tmp_name' => $pdfTmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($pdfTmp),
        ]);
    }, $sensitive);

    // Step 3: real PNG disguised as .jpg fails with MIME_MISMATCH
    $pngTmp = makeTempFile($tmpUploads, 'png_as_jpg', buildPayload('png'));
    assertThrowsCode('PNG disguised as .jpg fails with MIME_MISMATCH', UploadException::MIME_MISMATCH, static function () use ($uploader, $pngTmp): void {
        $uploader->handle([
            'name'     => 'fake.jpg',
            'tmp_name' => $pngTmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($pngTmp),
        ]);
    }, $sensitive);

    // Step 3: empty 0-byte file fails with MIME_MISMATCH
    $emptyTmp = makeTempFile($tmpUploads, 'empty', buildPayload('empty'));
    assertThrowsCode('empty 0-byte file fails with MIME_MISMATCH', UploadException::MIME_MISMATCH, static function () use ($uploader, $emptyTmp): void {
        $uploader->handle([
            'name'     => 'empty.jpg',
            'tmp_name' => $emptyTmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => 0,
        ]);
    }, $sensitive);

    // Null byte, no extension, trailing dot => TYPE_NOT_ALLOWED
    assertThrowsCode('null byte in filename fails with TYPE_NOT_ALLOWED', UploadException::TYPE_NOT_ALLOWED, static function () use ($uploader, $jpgTmp): void {
        $uploader->handle([
            'name'     => "shell.php\0.jpg",
            'tmp_name' => $jpgTmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($jpgTmp),
        ]);
    }, $sensitive);

    assertThrowsCode('filename without extension fails with TYPE_NOT_ALLOWED', UploadException::TYPE_NOT_ALLOWED, static function () use ($uploader, $jpgTmp): void {
        $uploader->handle([
            'name'     => 'photo',
            'tmp_name' => $jpgTmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($jpgTmp),
        ]);
    }, $sensitive);

    assertThrowsCode('filename with trailing dot fails with TYPE_NOT_ALLOWED', UploadException::TYPE_NOT_ALLOWED, static function () use ($uploader, $jpgTmp): void {
        $uploader->handle([
            'name'     => 'photo.jpg.',
            'tmp_name' => $jpgTmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($jpgTmp),
        ]);
    }, $sensitive);

    echo "\n=== Running supported MIME types & metadata checks ===\n";

    $allTypesUploader = new Uploader([
        'storageDir'        => $storageDir,
        'allowedTypes'      => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'],
        'requireHttpUpload' => false,
    ]);
    $supportedMatrix = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'pdf'  => 'application/pdf',
    ];
    foreach ($supportedMatrix as $ext => $expectedMime) {
        cleanDirFiles($storageDir);
        $bytes = buildPayload($ext);
        $tmp   = makeTempFile($tmpUploads, "type_{$ext}", $bytes);
        try {
            $res = $allTypesUploader->handle([
                'name'     => "sample.{$ext}",
                'tmp_name' => $tmp,
                'error'    => UPLOAD_ERR_OK,
                'size'     => strlen($bytes),
            ]);
            $savedPath = $realStorageDir . DIRECTORY_SEPARATOR . $res['storedName'];
            $perms     = is_file($savedPath) ? (fileperms($savedPath) & 0777) : -1;
            $ok = $res['mime'] === $expectedMime
                && $res['size'] === strlen($bytes)
                && preg_match('/^[0-9a-f]{32}\.' . preg_quote($ext, '/') . '$/', $res['storedName']) === 1
                && $perms === 0640;
            recordResult("accepts supported type .{$ext} ({$expectedMime})", $ok, $ok ? '' : json_encode($res));
        } catch (Throwable $e) {
            recordResult("accepts supported type .{$ext} ({$expectedMime})", false, $e->getMessage());
        }
    }

    // keepOriginalName sanitizes Unix and Windows paths and keeps random storedName
    $metaUploader = new Uploader([
        'storageDir'        => $storageDir,
        'keepOriginalName'  => true,
        'requireHttpUpload' => false,
    ]);
    $metaResult = $metaUploader->handle([
        'name'     => '../../etc/my photo!@#.jpg',
        'tmp_name' => $jpgTmp,
        'error'    => UPLOAD_ERR_OK,
        'size'     => filesize($jpgTmp),
    ]);
    $metaOk = ($metaResult['originalName'] ?? '') === 'my_photo___.jpg'
        && preg_match('/^[0-9a-f]{32}\.jpg$/', $metaResult['storedName']) === 1;
    recordResult('keepOriginalName sanitizes Unix path metadata only', $metaOk, $metaOk ? '' : json_encode($metaResult));

    $winResult = $metaUploader->handle([
        'name'     => '..\\..\\Windows\\evil file?.jpg',
        'tmp_name' => $jpgTmp,
        'error'    => UPLOAD_ERR_OK,
        'size'     => filesize($jpgTmp),
    ]);
    $winOk = ($winResult['originalName'] ?? '') === 'evil_file_.jpg'
        && $winResult['storedName'] !== $metaResult['storedName'];
    recordResult('keepOriginalName sanitizes Windows path & generates unique storedName', $winOk, $winOk ? '' : json_encode($winResult));

    echo "\n=== Running PHP upload & transfer error checks ===\n";

    assertThrowsCode('UPLOAD_ERR_INI_SIZE throws FILE_TOO_LARGE', UploadException::FILE_TOO_LARGE, static function () use ($uploader): void {
        $uploader->handle(['error' => UPLOAD_ERR_INI_SIZE, 'name' => 'a.jpg', 'tmp_name' => '']);
    }, $sensitive);

    assertThrowsCode('UPLOAD_ERR_FORM_SIZE throws FILE_TOO_LARGE', UploadException::FILE_TOO_LARGE, static function () use ($uploader): void {
        $uploader->handle(['error' => UPLOAD_ERR_FORM_SIZE, 'name' => 'a.jpg', 'tmp_name' => '']);
    }, $sensitive);

    assertThrowsCode('UPLOAD_ERR_NO_FILE throws UPLOAD_FAILED', UploadException::UPLOAD_FAILED, static function () use ($uploader): void {
        $uploader->handle(['error' => UPLOAD_ERR_NO_FILE, 'name' => '', 'tmp_name' => '']);
    }, $sensitive);

    assertThrowsCode('multi-file error array throws UPLOAD_FAILED', UploadException::UPLOAD_FAILED, static function () use ($uploader): void {
        $uploader->handle(['error' => [UPLOAD_ERR_OK], 'name' => ['a.jpg'], 'tmp_name' => ['/tmp/a']]);
    }, $sensitive);

    assertThrowsCode('missing tmp_name file throws UPLOAD_FAILED cleanly', UploadException::UPLOAD_FAILED, static function () use ($uploader, $tmpUploads): void {
        $uploader->handle([
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'a.jpg',
            'tmp_name' => $tmpUploads . '/does_not_exist',
        ]);
    }, $sensitive);

    assertThrowsCode('directory as tmp_name throws UPLOAD_FAILED cleanly', UploadException::UPLOAD_FAILED, static function () use ($uploader, $tmpUploads): void {
        $uploader->handle([
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'a.jpg',
            'tmp_name' => $tmpUploads,
        ]);
    }, $sensitive);

    assertThrowsCode('null byte in tmp_name throws UPLOAD_FAILED cleanly', UploadException::UPLOAD_FAILED, static function () use ($uploader, $jpgTmp): void {
        $uploader->handle([
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'a.jpg',
            'tmp_name' => $jpgTmp . "\0",
        ]);
    }, $sensitive);

    // Default requireHttpUpload=true rejects non-HTTP local files
    $strictUploader = new Uploader(['storageDir' => $storageDir]);
    assertThrowsCode('default requireHttpUpload rejects non-HTTP local file', UploadException::UPLOAD_FAILED, static function () use ($strictUploader, $jpgTmp): void {
        $strictUploader->handle([
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'photo.jpg',
            'tmp_name' => $jpgTmp,
            'size'     => filesize($jpgTmp),
        ]);
    }, $sensitive);

    // Confirm zero PHP warnings were emitted across all tests
    recordResult(
        'zero PHP warnings emitted across entire test run',
        $phpWarnings === [],
        $phpWarnings === [] ? '' : implode('; ', $phpWarnings)
    );
} finally {
    restore_error_handler();
    removeDirRecursive($workRoot);
}

echo "\nSummary: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

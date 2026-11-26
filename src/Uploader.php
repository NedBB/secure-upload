<?php

declare(strict_types=1);

namespace SecureUpload;

final class Uploader
{
    /** Always rejected, even if the developer adds them to allowedTypes. */
    private const BLOCKED = [
        'php', 'phtml', 'phar', 'php5', 'jsp', 'asp', 'aspx',
        'exe', 'sh', 'bat', 'htaccess',
    ];

    /** Extension => MIME types that the real content must match. */
    private const MIME_MAP = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
    ];

    private string $storageDir;
    private array $allowedTypes;
    private int $maxFileSize;
    private bool $keepOriginalName;
    private bool $requireHttpUpload;

    /**
     * Options:
     *  storageDir        (required) folder where files are saved
     *  allowedTypes      default ['jpg', 'png']
     *  maxFileSize       default 5 MB (in bytes)
     *  keepOriginalName  default false (only affects the returned metadata)
     *  requireHttpUpload default true. Set false ONLY in automated tests.
     */
    public function __construct(array $options)
    {
        // 1. storageDir must exist and be writable. Never guess a folder.
        if (
            empty($options['storageDir'])
            || !is_string($options['storageDir'])
            || str_contains($options['storageDir'], "\0")
        ) {
            throw new UploadException(UploadException::CONFIG_ERROR);
        }
        $real = realpath($options['storageDir']);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            throw new UploadException(UploadException::CONFIG_ERROR);
        }
        $this->storageDir = $real;

        // 2. allowedTypes: lowercase, remove blocked, reject unknown types.
        $types = $options['allowedTypes'] ?? ['jpg', 'png'];
        if (!is_array($types) || $types === []) {
            throw new UploadException(UploadException::CONFIG_ERROR);
        }
        $clean = [];
        foreach ($types as $type) {
            if (!is_string($type)) {
                throw new UploadException(UploadException::CONFIG_ERROR);
            }
            $type = strtolower(ltrim($type, '.'));
            if (in_array($type, self::BLOCKED, true)) {
                continue; // silently ignored, as the spec says
            }
            if (!isset(self::MIME_MAP[$type])) {
                throw new UploadException(UploadException::CONFIG_ERROR);
            }
            $clean[] = $type;
        }
        if ($clean === []) {
            throw new UploadException(UploadException::CONFIG_ERROR);
        }
        $this->allowedTypes = array_values(array_unique($clean));

        // 3. Size and flags
        $max = $options['maxFileSize'] ?? 5 * 1024 * 1024;
        if (!is_int($max) || $max <= 0) {
            throw new UploadException(UploadException::CONFIG_ERROR);
        }
        $this->maxFileSize       = $max;
        $this->keepOriginalName  = (bool) ($options['keepOriginalName'] ?? false);
        $this->requireHttpUpload = (bool) ($options['requireHttpUpload'] ?? true);
    }

    /**
     * Handle ONE entry from $_FILES, e.g. $_FILES['photo'].
     *
     * @return array{storedName:string,size:int,mime:string,originalName?:string}
     * @throws UploadException
     */
    public function handle(array $file): array
    {
        // --- PHP's own upload errors -------------------------------------
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (is_array($error)) {
            // Multiple-file fields must be handled one file at a time.
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new UploadException(UploadException::FILE_TOO_LARGE);
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }

        $tmp  = $file['tmp_name'] ?? '';
        $name = $file['name'] ?? '';
        if (!is_string($tmp) || !is_string($name) || $tmp === '' || str_contains($tmp, "\0")) {
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }

        // Make sure PHP really received this file via HTTP upload.
        if ($this->requireHttpUpload && !is_uploaded_file($tmp)) {
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }

        if (!is_file($tmp) || !is_readable($tmp)) {
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }

        // --- Step 1: size ------------------------------------------------
        $size = @filesize($tmp);
        if ($size === false) {
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }
        if ($size > $this->maxFileSize) {
            throw new UploadException(UploadException::FILE_TOO_LARGE);
        }

        // --- Step 2: extension (text after the LAST dot, lowercased) -----
        if (str_contains($name, "\0")) {
            throw new UploadException(UploadException::TYPE_NOT_ALLOWED);
        }
        $baseName = basename(str_replace('\\', '/', $name));
        $ext      = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
        if (
            $ext === ''
            || in_array($ext, self::BLOCKED, true)
            || !in_array($ext, $this->allowedTypes, true)
        ) {
            throw new UploadException(UploadException::TYPE_NOT_ALLOWED);
        }

        // --- Step 3: real content type (looks at the file's first bytes) -
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = @$finfo->file($tmp);
        if ($mime === false || !in_array($mime, self::MIME_MAP[$ext], true)) {
            throw new UploadException(UploadException::MIME_MISMATCH);
        }

        // --- Step 4: build the final path and confirm it is inside storageDir
        // The name is generated by us, so traversal can't happen by design.
        // The check below is defense in depth.
        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $target     = $this->storageDir . DIRECTORY_SEPARATOR . $storedName;
        if (dirname($target) !== $this->storageDir || basename($target) !== $storedName) {
            throw new UploadException(UploadException::INVALID_PATH);
        }

        // --- Step 5: save to a temp name, then rename (atomic) -----------
        $partial = $this->storageDir . DIRECTORY_SEPARATOR . '.part_' . bin2hex(random_bytes(8));
        $moved = $this->requireHttpUpload
            ? @move_uploaded_file($tmp, $partial)
            : @copy($tmp, $partial);
        if (!$moved) {
            @unlink($partial);
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }

        // Never executable: 0640
        if (!@chmod($partial, 0640) || !@rename($partial, $target)) {
            @unlink($partial);
            throw new UploadException(UploadException::UPLOAD_FAILED);
        }

        $result = [
            'storedName' => $storedName,
            'size'       => (int) $size,
            'mime'       => $mime,
        ];
        if ($this->keepOriginalName) {
            $result['originalName'] = $this->sanitizeName($name);
        }
        return $result;
    }

    /** For metadata only. Never use this value to build a file path. */
    private function sanitizeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? '';
        return substr($name, 0, 100);
    }
}

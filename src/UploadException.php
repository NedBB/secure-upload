<?php

declare(strict_types=1);

namespace SecureUpload;

/**
 * Every failure uses one of the error codes from SPEC.md.
 * Messages never contain file paths or system details.
 */
final class UploadException extends \RuntimeException
{
    public const FILE_TOO_LARGE   = 'FILE_TOO_LARGE';
    public const TYPE_NOT_ALLOWED = 'TYPE_NOT_ALLOWED';
    public const MIME_MISMATCH    = 'MIME_MISMATCH';
    public const INVALID_PATH     = 'INVALID_PATH';
    public const CONFIG_ERROR     = 'CONFIG_ERROR';
    public const UPLOAD_FAILED    = 'UPLOAD_FAILED';

    private string $errorCode;

    public function __construct(string $errorCode)
    {
        parent::__construct($errorCode);
        $this->errorCode = $errorCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

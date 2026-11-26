<?php

declare(strict_types=1);

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
} else {
    require __DIR__ . '/src/UploadException.php';
    require __DIR__ . '/src/Uploader.php';
}

use SecureUpload\Uploader;
use SecureUpload\UploadException;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $uploader = new Uploader([
            // Create this directory OUTSIDE the web root with 0750 permissions:
            //   mkdir -m 0750 ../private_uploads
            'storageDir'   => __DIR__ . '/../private_uploads',
            'allowedTypes' => ['jpg', 'png', 'pdf'],
            'maxFileSize'  => 2 * 1024 * 1024, // 2 MB
        ]);

        $result = $uploader->handle($_FILES['photo'] ?? []);
        echo 'Saved as: ' . htmlspecialchars($result['storedName']);
    } catch (UploadException $e) {
        http_response_code(400);
        echo 'Upload failed: ' . htmlspecialchars($e->getErrorCode());
    }
    exit;
}
?>
<form method="post" enctype="multipart/form-data">
    <input type="file" name="photo">
    <button type="submit">Upload</button>
</form>
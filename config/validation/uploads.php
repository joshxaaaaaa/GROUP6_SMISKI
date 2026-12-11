<?php

const UPLOAD_MAX_BYTES = 5242880;

function allowedImageTypes($includeGif = true) {
    $types = [
        'image/jpeg'     => 'jpg',
        'image/png'      => 'png',
        'image/webp'     => 'webp',
        'image/heic'     => 'heic',
        'image/heif'     => 'heif',
        'image/avif'     => 'avif',
        'image/bmp'      => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/tiff'     => 'tiff',
    ];
    if ($includeGif) {
        $types['image/gif'] = 'gif';
    }
    return $types;
}

function detectMimeType($path) {
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        if ($mime) return strtolower($mime);
    }
    if (function_exists('mime_content_type')) {
        $mime = @mime_content_type($path);
        if ($mime) return strtolower($mime);
    }
    $info = @getimagesize($path);
    return $info ? strtolower($info['mime']) : '';
}

function checkImageUpload($field, array $allowedTypes, $maxBytes = UPLOAD_MAX_BYTES, $required = false) {
    $acceptedList = strtoupper(implode(', ', array_unique(array_values($allowedTypes))));
    $typeError = MSG_FILE_TYPE . ' (Accepted: ' . $acceptedList . '.)';
    $result = ['present' => false, 'error' => null, 'tmp' => null, 'ext' => null];
    $file = $_FILES[$field] ?? null;

    if (!$file || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            $result['error'] = MSG_REQUIRED;
        }
        return $result;
    }
    $result['present'] = true;

    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int)$file['size'] > $maxBytes) {
        $result['error'] = MSG_FILE_SIZE . ' (Maximum ' . round($maxBytes / 1048576) . ' MB.)';
        return $result;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        logAppError('Upload failed', 'PHP upload error code ' . $file['error']);
        $result['error'] = 'The file could not be uploaded. Please try again.';
        return $result;
    }
    if ((int)$file['size'] <= 0) {
        $result['error'] = $typeError;
        return $result;
    }

    $mime = detectMimeType($file['tmp_name']);
    if (!isset($allowedTypes[$mime])) {
        $result['error'] = $typeError;
        return $result;
    }
    $parsable = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp', 'image/tiff'];
    if (in_array($mime, $parsable, true)) {
        $size = @getimagesize($file['tmp_name']);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            $result['error'] = $typeError;
            return $result;
        }
        $gdTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];
        if (in_array($mime, $gdTypes, true) && function_exists('imagecreatefromstring') && (int)$file['size'] <= $maxBytes) {
            $image = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
            if ($image === false) {
                $result['error'] = $typeError;
                return $result;
            }
            imagedestroy($image);
        }
    }

    $result['tmp'] = $file['tmp_name'];
    $result['ext'] = $allowedTypes[$mime];
    return $result;
}

function receiptUploadDirectory() {
    return __DIR__ . '/../../assets/uploads/receipts';
}

function pathIsWithinDirectory($path, $directory) {
    $normalizedPath = rtrim(str_replace('\\', '/', $path), '/') . '/';
    $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/') . '/';
    $position = DIRECTORY_SEPARATOR === '\\'
        ? stripos($normalizedPath, $normalizedDirectory)
        : strpos($normalizedPath, $normalizedDirectory);

    return $position === 0;
}

function resolveStoredUploadPath($relativePath, $migrateLegacyPublicUpload = true) {
    $prefix = 'assets/uploads/';
    if (
        !is_string($relativePath)
        || strpos($relativePath, $prefix) !== 0
        || strpos($relativePath, '..') !== false
        || strpos($relativePath, '\\') !== false
    ) {
        return null;
    }

    $relativeFile = substr($relativePath, strlen($prefix));
    if ($relativeFile === '') {
        return null;
    }

    $locations = [
        [__DIR__ . '/../../assets/uploads', $prefix],
        [__DIR__ . '/../assets/uploads', 'config/' . $prefix],
    ];
    foreach ($locations as [$uploadDirectory, $publicPrefix]) {
        $realDirectory = realpath($uploadDirectory);
        if ($realDirectory === false || is_link($uploadDirectory)) {
            continue;
        }

        $candidate = $realDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeFile);
        $realCandidate = realpath($candidate);
        if (
            $realCandidate !== false
            && is_file($realCandidate)
            && !is_link($candidate)
            && pathIsWithinDirectory($realCandidate, $realDirectory)
        ) {
            if ($publicPrefix !== $prefix && strpos($relativeFile, 'profile-pictures/') === 0) {
                if (!$migrateLegacyPublicUpload) {
                    return $publicPrefix . $relativeFile;
                }

                $publicPath = __DIR__ . '/../../assets/uploads/' . str_replace('/', DIRECTORY_SEPARATOR, $relativeFile);
                $publicFileDirectory = dirname($publicPath);
                if (!is_dir($publicFileDirectory) && !@mkdir($publicFileDirectory, 0755, true) && !is_dir($publicFileDirectory)) {
                    logAppError('Legacy profile picture migration failed', $publicFileDirectory);
                    return null;
                }
                if (is_link($publicPath) || (!is_file($publicPath) && !@copy($realCandidate, $publicPath))) {
                    logAppError('Legacy profile picture migration failed', $publicPath);
                    return null;
                }
                @chmod($publicPath, 0644);
                return $prefix . $relativeFile;
            }

            return $publicPrefix . $relativeFile;
        }
    }

    return null;
}

function ensureReceiptUploadDirectory() {
    $directory = receiptUploadDirectory();
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        logAppError('Receipt upload directory is not writable', $directory);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }

    $realDirectory = realpath($directory);
    $appRoot = realpath(__DIR__ . '/../..');
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (
        $realDirectory === false
        || $appRoot === false
        || is_link($directory)
        || !pathIsWithinDirectory($realDirectory, $appRoot)
        || ($documentRoot !== false && !pathIsWithinDirectory($realDirectory, $documentRoot))
    ) {
        logAppError('Receipt upload directory is invalid', $directory);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }

    return $realDirectory;
}

function receiptFilenameFromStoredPath($storedPath) {
    $prefix = 'assets/uploads/receipts/';
    if (!is_string($storedPath) || strpos($storedPath, $prefix) !== 0) {
        return null;
    }

    $filename = substr($storedPath, strlen($prefix));
    if (!preg_match('/\Agcash_[A-Za-z0-9_-]{1,120}\.(?:jpe?g|png|webp|heic|heif|avif|bmp|tiff)\z/i', $filename)) {
        return null;
    }

    return $filename;
}

function storeCheckedUpload(array $checked, $subDir, $prefix) {
    $relativeDir = 'assets/uploads/' . $subDir . '/';
    $isReceipt = $subDir === 'receipts';
    $absoluteDir = $isReceipt
        ? ensureReceiptUploadDirectory()
        : __DIR__ . '/../../' . $relativeDir;
    $directoryMode = 0755;
    if (!is_dir($absoluteDir) && !@mkdir($absoluteDir, $directoryMode, true)) {
        logAppError('Upload directory not writable', $absoluteDir);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }
    $filename = $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $checked['ext'];
    $absolutePath = rtrim($absoluteDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($checked['tmp'], $absolutePath)) {
        logAppError('move_uploaded_file failed', $absolutePath);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }
    @chmod($absolutePath, 0644);
    return $relativeDir . $filename;
}

function deleteStoredUpload($relativePath) {
    $receiptFilename = receiptFilenameFromStoredPath($relativePath);
    if ($receiptFilename !== null) {
        $resolvedPath = resolveStoredUploadPath($relativePath, false);
        if ($resolvedPath === null) {
            return;
        }

        $absoluteReceiptPath = __DIR__ . '/../../' . str_replace('/', DIRECTORY_SEPARATOR, $resolvedPath);
        if (is_file($absoluteReceiptPath) && !is_link($absoluteReceiptPath)) {
            @unlink($absoluteReceiptPath);
        }
        return;
    }

    if ($relativePath && strpos($relativePath, 'assets/uploads/') === 0 && strpos($relativePath, '..') === false) {
        $resolvedPath = resolveStoredUploadPath($relativePath, false);
        if ($resolvedPath === null) {
            return;
        }
        $absolute = __DIR__ . '/../../' . str_replace('/', DIRECTORY_SEPARATOR, $resolvedPath);
        if (is_file($absolute) && !is_link($absolute)) {
            @unlink($absolute);
        }
    }
}

const LOGIN_MAX_ATTEMPTS   = 5;
const LOGIN_WINDOW_MINUTES = 15;

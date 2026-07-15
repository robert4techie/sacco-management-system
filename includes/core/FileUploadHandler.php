<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use RuntimeException;

/**
 * FileUploadHandler
 *
 * Validates and stores uploaded images (member photos, ID document scans)
 * with several layers of defense, because "unrestricted file upload" is
 * one of the more consequential things to get wrong:
 *
 *   1. Never trusts the client-supplied filename or MIME type — both are
 *      attacker-controlled. The real type is determined server-side via
 *      finfo (magic-byte sniffing) and again by attempting to decode the
 *      file as an image with GD; a file that isn't genuinely a JPEG/PNG
 *      fails at the decode step even if its header was spoofed well
 *      enough to fool finfo.
 *   2. Re-encodes every image through GD rather than storing the
 *      uploaded bytes verbatim. This is the single most effective
 *      mitigation here: a polyglot file (valid image header, malicious
 *      payload appended, or an embedded PHP tag hoping for a
 *      misconfigured server to execute it) does not survive being
 *      decoded and freshly re-encoded, and EXIF metadata (which can
 *      include a member's photo GPS location) is dropped as a side
 *      effect, since GD doesn't read or preserve it.
 *   3. Filenames are never derived from user input — always a fresh
 *      UUID/fixed name chosen server-side, closing off path traversal
 *      and null-byte tricks via a crafted original filename entirely.
 *   4. Files are stored under storage/uploads/, which is OUTSIDE
 *      public/ (the only web-servable directory) — even a file that
 *      somehow slipped through validation cannot be directly requested
 *      and executed by a browser. Access happens only via an
 *      authenticated, tenant-scoped streaming action (see
 *      src/members/file.php).
 */
final class FileUploadHandler
{
    private const MAX_SIZE_BYTES = 5 * 1024 * 1024; // 5 MB
    private const MAX_DIMENSION_PX = 4000; // guards against decompression-bomb-style huge images
    private const ALLOWED_MIME_TO_EXTENSION = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /**
     * @param array $fileUpload one entry from $_FILES, e.g. $_FILES['photo']
     * @param string $storageSubdirectory relative path under storage/uploads, e.g. "{tenant_uuid}/members/{member_uuid}"
     * @param string $baseFilename filename without extension, e.g. "photo" or "id_document"
     * @return string relative path (subdirectory/filename.ext) to store in the database
     *
     * @throws InvalidArgumentException on any validation failure — the
     *         message is safe to show directly to the end user.
     */
    public static function storeImage(array $fileUpload, string $storageSubdirectory, string $baseFilename): string
    {
        self::assertUploadSucceeded($fileUpload);
        self::assertSizeWithinLimit($fileUpload);
        self::assertIsGenuineUpload($fileUpload['tmp_name']);

        $realMimeType = self::detectRealMimeType($fileUpload['tmp_name']);
        if (!isset(self::ALLOWED_MIME_TO_EXTENSION[$realMimeType])) {
            throw new InvalidArgumentException('Only JPEG and PNG images are allowed.');
        }

        $dimensions = @getimagesize($fileUpload['tmp_name']);
        if ($dimensions === false) {
            throw new InvalidArgumentException('The uploaded file is not a valid image.');
        }
        [$width, $height] = $dimensions;
        if ($width <= 0 || $height <= 0 || $width > self::MAX_DIMENSION_PX || $height > self::MAX_DIMENSION_PX) {
            throw new InvalidArgumentException('Image dimensions are invalid or too large.');
        }

        $image = $realMimeType === 'image/png'
            ? @imagecreatefrompng($fileUpload['tmp_name'])
            : @imagecreatefromjpeg($fileUpload['tmp_name']);

        if ($image === false) {
            // Passed the finfo and getimagesize checks but still isn't a
            // decodable image — treat as invalid rather than trust it further.
            throw new InvalidArgumentException('The uploaded file could not be processed as an image.');
        }

        $extension = self::ALLOWED_MIME_TO_EXTENSION[$realMimeType];
        $targetDirectory = self::storageRoot() . '/' . trim($storageSubdirectory, '/');

        if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0750, true) && !is_dir($targetDirectory)) {
            imagedestroy($image);
            throw new RuntimeException('Failed to prepare storage directory for upload.');
        }

        $relativePath = trim($storageSubdirectory, '/') . '/' . $baseFilename . '.' . $extension;
        $absolutePath = self::storageRoot() . '/' . $relativePath;

        $saved = $extension === 'png'
            ? imagepng($image, $absolutePath, 6)
            : imagejpeg($image, $absolutePath, 85);

        imagedestroy($image);

        if (!$saved) {
            throw new RuntimeException('Failed to save the uploaded image.');
        }

        chmod($absolutePath, 0640);

        return $relativePath;
    }

    /**
     * Document (non-image) allowlist: PDFs and common office formats. Unlike
     * images we can't re-encode these, so we rely on a strict real-MIME check
     * (via finfo, not the client-supplied type), a size cap, and storing the
     * file with a generated name and no execute bit under storage/uploads
     * (which is never web-servable). The stored path/original name/mime are
     * returned for the caller to persist.
     *
     * @return array{path:string, original_name:string, mime_type:string, size_bytes:int}
     * @throws InvalidArgumentException on any validation failure (safe to show)
     */
    private const ALLOWED_DOCUMENT_MIME_TO_EXTENSION = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain' => 'txt',
    ];
    private const MAX_DOCUMENT_SIZE_BYTES = 10 * 1024 * 1024; // 10 MB

    public static function storeDocument(array $fileUpload, string $storageSubdirectory, string $baseFilename): array
    {
        self::assertUploadSucceeded($fileUpload);

        if (($fileUpload['size'] ?? 0) > self::MAX_DOCUMENT_SIZE_BYTES) {
            throw new \InvalidArgumentException('The file is too large (maximum 10 MB).');
        }

        $tmpPath = $fileUpload['tmp_name'];
        if (!is_uploaded_file($tmpPath)) {
            throw new \InvalidArgumentException('Invalid upload.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = (string) $finfo->file($tmpPath);
        if (!isset(self::ALLOWED_DOCUMENT_MIME_TO_EXTENSION[$realMime])) {
            throw new \InvalidArgumentException('Unsupported file type. Allowed: PDF, Word, Excel, images, or text.');
        }
        $extension = self::ALLOWED_DOCUMENT_MIME_TO_EXTENSION[$realMime];

        $directory = self::storageRoot() . '/' . trim($storageSubdirectory, '/');
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new \RuntimeException('Failed to prepare storage directory.');
        }

        $filename = $baseFilename . '-' . bin2hex(random_bytes(6)) . '.' . $extension;
        $relativePath = trim($storageSubdirectory, '/') . '/' . $filename;
        $absolutePath = $directory . '/' . $filename;

        if (!move_uploaded_file($tmpPath, $absolutePath)) {
            throw new \RuntimeException('Failed to store the uploaded file.');
        }
        chmod($absolutePath, 0640);

        $originalName = (string) ($fileUpload['name'] ?? $filename);
        // Keep a clean, bounded original name for display.
        $originalName = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?? $filename, 0, 255);

        return [
            'path' => $relativePath,
            'original_name' => $originalName,
            'mime_type' => $realMime,
            'size_bytes' => (int) ($fileUpload['size'] ?? 0),
        ];
    }

    public static function delete(string $relativePath): void
    {
        $absolutePath = self::absolutePathFor($relativePath);
        if ($absolutePath !== null && is_file($absolutePath)) {
            unlink($absolutePath);
        }
    }

    /**
     * Resolves a relative path (as stored in the database) to an absolute
     * path, guaranteed to still be inside storage/uploads/ — used by the
     * streaming action before reading any file from disk, since the
     * relative path ultimately traces back to a database row that a bug
     * elsewhere could theoretically populate incorrectly.
     */
    public static function absolutePathFor(string $relativePath): ?string
    {
        $root = self::storageRoot();
        $candidate = realpath($root . '/' . ltrim($relativePath, '/'));

        if ($candidate === false || !str_starts_with($candidate, $root)) {
            return null;
        }

        return $candidate;
    }

    public static function storageRoot(): string
    {
        $root = __DIR__ . '/../../storage/uploads';
        if (!is_dir($root)) {
            mkdir($root, 0750, true);
        }
        return realpath($root);
    }

    private static function assertUploadSucceeded(array $fileUpload): void
    {
        if (!isset($fileUpload['error']) || $fileUpload['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(self::uploadErrorMessage($fileUpload['error'] ?? UPLOAD_ERR_NO_FILE));
        }
    }

    private static function assertSizeWithinLimit(array $fileUpload): void
    {
        if (($fileUpload['size'] ?? 0) > self::MAX_SIZE_BYTES) {
            throw new InvalidArgumentException('File is too large. Maximum size is 5 MB.');
        }
    }

    /**
     * Confirms the file at $tmpPath genuinely arrived via an HTTP upload
     * in this request, rather than being some other path that ended up
     * in the $_FILES-shaped array — defense in depth against any code
     * path that might construct a similar array from untrusted input.
     */
    private static function assertIsGenuineUpload(string $tmpPath): void
    {
        if (!is_uploaded_file($tmpPath)) {
            throw new InvalidArgumentException('Invalid upload.');
        }
    }

    private static function detectRealMimeType(string $tmpPath): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);

        return $mimeType ?: 'application/octet-stream';
    }

    private static function uploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File is too large.',
            UPLOAD_ERR_PARTIAL => 'File upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'Server error while receiving the file. Please try again.',
            default => 'File upload failed.',
        };
    }
}

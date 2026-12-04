<?php

namespace App\Services\CMS;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

final class FormSubmissionDownloadService
{
    private const CONTENT_TYPE_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/zip' => 'zip',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'text/csv' => 'csv',
        'application/json' => 'json',
        'text/plain' => 'txt',
    ];

    public function prepare(int $submissionItemId): array
    {
        $directory = Storage::disk('public')->path('downloads');

        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        $fileName = (string) Str::ulid() . '_' . $submissionItemId . '_response.bin';

        return [
            'directory' => $directory,
            'file_name' => $fileName,
            'path' => $directory . DIRECTORY_SEPARATOR . $fileName,
        ];
    }

    public function finalize(array $download, ResponseInterface $response): array
    {
        $directory = (string) ($download['directory'] ?? '');
        $path = (string) ($download['path'] ?? '');
        $fileName = (string) ($download['file_name'] ?? '');
        $contentType = $response->getHeaderLine('Content-Type');
        $remoteName = $this->remoteName($response->getHeaderLine('Content-Disposition'));

        if ($remoteName !== null) {
            $newFileName = (string) Str::ulid() . '_' . $this->safeName($remoteName);
        } else {
            $extension = $this->extensionFromContentType($contentType)
                ?? $this->extensionFromMagicBytes($path)
                ?? 'bin';
            $newFileName = pathinfo($fileName, PATHINFO_FILENAME) . '.' . $extension;
        }

        if ($newFileName !== $fileName && @rename($path, $directory . DIRECTORY_SEPARATOR . $newFileName)) {
            $fileName = $newFileName;
        }

        $finalPath = $directory . DIRECTORY_SEPARATOR . $fileName;

        return [
            'file_name' => $fileName,
            'file_path' => $this->url($fileName),
            'content_type' => $contentType,
            'size' => is_file($finalPath) ? (int) @filesize($finalPath) : null,
        ];
    }

    public function discard(array $download): void
    {
        $path = (string) ($download['path'] ?? '');

        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }

    private function url(string $fileName): string
    {
        $base = rtrim((string) env('APP_URL_DOWNLOAD', config('app.url') . '/storage/'), '/');

        return $base . '/downloads/' . rawurlencode($fileName);
    }

    private function remoteName(string $disposition): ?string
    {
        if ($disposition === '') {
            return null;
        }

        if (!preg_match('/filename\*?=(?:UTF-8\'\')?"?([^\";]+)"?/i', $disposition, $matches)) {
            return null;
        }

        $name = basename(urldecode(trim($matches[1])));

        return $name === '' ? null : $name;
    }

    private function safeName(string $name): string
    {
        $name = basename($name);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'download';
        $name = trim($name, '._-');

        return $name === '' ? 'download' : $name;
    }

    private function extensionFromContentType(?string $contentType): ?string
    {
        $contentType = strtolower((string) $contentType);

        foreach (self::CONTENT_TYPE_EXTENSIONS as $mime => $extension) {
            if (strpos($contentType, $mime) !== false) {
                return $extension;
            }
        }

        return null;
    }

    private function extensionFromMagicBytes(?string $path): ?string
    {
        if (!$path || !is_file($path)) {
            return null;
        }

        if (class_exists(\finfo::class)) {
            try {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
                if (!empty($mime)) {
                    $extension = $this->extensionFromContentType($mime);
                    if ($extension) {
                        return $extension;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return null;
        }

        $bytes = fread($handle, 16);
        fclose($handle);

        if ($bytes === false || $bytes === '') {
            return null;
        }

        $signatures = [
            '%PDF' => 'pdf',
            "\x89PNG" => 'png',
            "\xFF\xD8\xFF" => 'jpg',
            'GIF8' => 'gif',
            "PK\x03\x04" => 'zip',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" => 'doc',
        ];

        foreach ($signatures as $signature => $extension) {
            if (strncmp($bytes, $signature, strlen($signature)) === 0) {
                return $extension;
            }
        }

        return null;
    }
}

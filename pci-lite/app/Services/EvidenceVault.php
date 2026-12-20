<?php

namespace App\Services;

use App\Models\Evidence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class EvidenceVault
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_ENCRYPTED = 24 * 1024 * 1024;
    public const TYPES = ['pdf' => 'application/pdf', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'txt' => 'text/plain'];

    public function validate(UploadedFile $file): array
    {
        $original = $file->getClientOriginalName();
        $ext = strtolower($file->getClientOriginalExtension());
        $bytes = file_get_contents($file->getRealPath(), false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES
            || ! isset(self::TYPES[$ext]) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9 _.-]{0,150}\z/', $original)
            || str_contains($original, '..')) {
            $this->reject();
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime !== self::TYPES[$ext]) {
            $this->reject();
        }
        if ($ext === 'pdf' && (! str_starts_with($bytes, '%PDF-') || ! preg_match('/%%EOF[\x09\x0a\x0c\x0d\x20]*\z/', substr($bytes, -2048)))) {
            $this->reject();
        }
        if (in_array($ext, ['png', 'jpg', 'jpeg'], true)) {
            $info = @getimagesizefromstring($bytes);
            if (! $info || $info['mime'] !== $mime || $info[0] < 1 || $info[1] < 1
                || $info[0] > 10000 || $info[1] > 10000 || $info[0] * $info[1] > 40000000) {
                $this->reject();
            }
        }
        if ($ext === 'txt' && (! mb_check_encoding($bytes, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $bytes))) {
            $this->reject();
        }
        return [$bytes, $mime, $original];
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['file' => 'Unsupported filename, file type, size or content.']);
    }

    public function store(string $bytes): string
    {
        $path = 'evidence/'.Str::uuid().'.enc';
        abort_unless(Storage::disk('local')->put($path, Crypt::encryptString($bytes), ['visibility' => 'private']), 503, 'Evidence storage unavailable.');
        return $path;
    }

    public function safePath(string $path): bool
    {
        return preg_match('/\Aevidence\/[A-Za-z0-9_-]+\.enc\z/', $path) === 1;
    }

    // Decrypt and verify a bounded snapshot; caller serves/scans these exact bytes.
    public function read(Evidence $evidence): string
    {
        abort_unless($this->safePath($evidence->file_path) && $evidence->sha256 !== null
            && $evidence->byte_size > 0 && $evidence->byte_size <= self::MAX_BYTES
            && in_array($evidence->content_type, self::TYPES, true), 409, 'Evidence integrity check failed.');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence->file_path), 404, 'Evidence unavailable.');
        $stream = $disk->readStream($evidence->file_path);
        abort_unless(is_resource($stream), 503, 'Evidence storage unavailable.');
        try {
            $payload = stream_get_contents($stream, self::MAX_ENCRYPTED + 1);
        } finally {
            fclose($stream);
        }
        abort_unless(is_string($payload) && strlen($payload) <= self::MAX_ENCRYPTED, 409, 'Evidence integrity check failed.');
        try {
            $bytes = Crypt::decryptString($payload);
        } catch (Throwable) {
            throw new HttpException(409, 'Evidence integrity check failed.');
        }
        abort_unless(strlen($bytes) === $evidence->byte_size
            && hash_equals($evidence->sha256, hash('sha256', $bytes)), 409, 'Evidence integrity check failed.');
        return $bytes;
    }

    public function extension(Evidence $evidence): string
    {
        return match ($evidence->content_type) {
            'application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'text/plain' => 'txt',
            default => 'bin',
        };
    }
}

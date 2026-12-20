<?php

namespace App\Services\Library;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Built-in upload virus scanner (no external PHP dependency).
 * Uses signature heuristics + optional ClamAV binary when configured
 * via config('library.clamav_path') / LIBRARY_CLAMAV_PATH.
 */
class LibraryVirusScanService
{
    private const EICAR = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    private const SUSPICIOUS_PDF_PATTERN = '/\/(JavaScript|JS|Launch|EmbeddedFile)\b/';

    /**
     * @return array{status: string, details: string, scanned_at: string}
     */
    public function scan(UploadedFile $file, bool $enabled = true): array
    {
        $now = now()->toIso8601String();

        if (! $enabled) {
            return [
                'status' => 'skipped',
                'details' => 'Virus scanning is disabled in library settings.',
                'scanned_at' => $now,
            ];
        }

        $path = $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());

        // 1) Optional ClamAV scan
        $clamav = $this->runClamAv($path);
        if ($clamav !== null) {
            if ($clamav['status'] === 'infected') {
                return ['status' => 'infected', 'details' => $clamav['details'], 'scanned_at' => $now];
            }
            if ($clamav['status'] === 'failed') {
                return ['status' => 'failed', 'details' => $clamav['details'], 'scanned_at' => $now];
            }
        }

        // 2) Built-in heuristic checks
        $heuristic = $this->heuristics($path, $extension);
        if ($heuristic !== null) {
            return ['status' => 'infected', 'details' => $heuristic, 'scanned_at' => $now];
        }

        return [
            'status' => 'clean',
            'details' => $clamav !== null ? 'ClamAV: clean; heuristic scan: clean.' : 'Heuristic scan: clean.',
            'scanned_at' => $now,
        ];
    }

    /**
     * @return array{status: string, details: string}|null
     */
    private function runClamAv(string $path): ?array
    {
        $binary = config('library.clamav_path');

        if (! $binary || ! is_file($binary)) {
            return null;
        }

        $command = escapeshellarg($binary).' --no-summary '.escapeshellarg($path);
        $output = [];
        $code = 0;
        @exec($command, $output, $code);

        if ($code === 0) {
            return ['status' => 'clean', 'details' => 'ClamAV scan clean.'];
        }

        if ($code === 1) {
            return ['status' => 'infected', 'details' => 'ClamAV detected threat: '.trim(implode(' ', $output))];
        }

        return ['status' => 'failed', 'details' => 'ClamAV scan failed (exit code '.$code.').'];
    }

    private function heuristics(string $path, string $extension): ?string
    {
        if (! is_file($path)) {
            return 'Uploaded file is missing.';
        }

        $size = filesize($path) ?: 0;
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 'Unable to read uploaded file for scanning.';
        }

        $chunk = $size <= 20 * 1024 * 1024 ? (string) fread($handle, 20 * 1024 * 1024) : (string) fread($handle, 2 * 1024 * 1024);
        fclose($handle);

        if ($chunk === '') {
            return null;
        }

        if (str_contains($chunk, self::EICAR)) {
            return 'EICAR antivirus test signature detected.';
        }

        // Executables are not valid library document/media formats.
        if (str_starts_with($chunk, 'MZ') || str_starts_with($chunk, "\x7FELF") || str_starts_with($chunk, '#!')) {
            return 'Executable file signature detected.';
        }

        if (in_array($extension, ['pdf'], true) && preg_match(self::SUSPICIOUS_PDF_PATTERN, $chunk)) {
            return 'Suspicious embedded script / launch action detected in PDF.';
        }

        if (in_array($extension, ['docx', 'ppt', 'pptx', 'xlsx', 'epub'], true) && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive;
            if (@$zip->open($path) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    $lower = strtolower($name);
                    if (str_contains($lower, 'vbaproject.bin') || str_ends_with($lower, '.exe') || str_ends_with($lower, '.scr')) {
                        $zip->close();

                        return 'Suspicious embedded macro/executable found inside archive ('.$name.').';
                    }
                }
                $zip->close();
            }
        }

        return null;
    }
}

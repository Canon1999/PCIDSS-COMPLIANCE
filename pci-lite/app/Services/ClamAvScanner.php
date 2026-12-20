<?php

namespace App\Services;

use Symfony\Component\Process\Process;
use Throwable;

final class ClamAvScanner implements EvidenceScanner
{
    public function scan(string $bytes): string
    {
        $binary = config('evidence.clamav_binary');
        if (! is_string($binary) || ! is_file($binary) || ! is_executable($binary)) {
            return 'error';
        }
        try {
            // No shell, no user-controlled arguments; scan plaintext via stdin.
            $process = new Process([$binary, '--no-summary', '--stdout', '--alert-encrypted=yes',
                '--alert-exceeds-max=yes', '--max-filesize=10M', '--max-scansize=50M', '-']);
            $process->setInput($bytes)->setTimeout(90)->disableOutput();
            return match ($process->run()) {
                0 => 'clean', 1 => 'blocked', default => 'error',
            };
        } catch (Throwable) {
            return 'error';
        }
    }
}

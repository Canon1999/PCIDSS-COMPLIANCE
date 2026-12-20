<?php

namespace App\Services;

/** RFC 6238, SHA-1, 6 digits, 30-second time step; no external service. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(): string
    {
        // 160 random bits expressed as 32 unpadded Base32 characters.
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::ALPHABET[bindec($chunk)];
        }
        return $encoded;
    }

    public function code(string $secret, int $step, int $digits = 6): string
    {
        if (! preg_match('/\A[A-Z2-7]{32}\z/', $secret) || $step < 0 || ! in_array($digits, [6, 8], true)) {
            throw new \InvalidArgumentException('Invalid TOTP parameters.');
        }
        $bits = '';
        foreach (str_split($secret) as $character) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $chunk) {
            $key .= chr(bindec($chunk));
        }
        // Network-order 64-bit counter (two 32-bit words).
        $digest = hash_hmac('sha1', pack('N2', intdiv($step, 4294967296), $step % 4294967296), $key, true);
        $offset = ord($digest[19]) & 15;
        $number = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;
        return str_pad((string) ($number % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public function matchingStep(string $secret, string $code, int $now, ?int $lastStep): ?int
    {
        if (! preg_match('/\A[0-9]{6}\z/', $code)) {
            return null;
        }
        $step = intdiv($now, 30);
        // Only current and immediately previous step; never accept replay.
        foreach ([$step, $step - 1] as $candidate) {
            if ($candidate >= 0 && ($lastStep === null || $candidate > $lastStep)
                && hash_equals($this->code($secret, $candidate), $code)) {
                return $candidate;
            }
        }
        return null;
    }
}

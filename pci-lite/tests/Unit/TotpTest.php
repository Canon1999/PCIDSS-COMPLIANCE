<?php

namespace Tests\Unit;

use App\Services\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    public static function vectors(): array
    {
        // Public RFC 6238 Appendix B test vectors (not application secrets).
        return [[59, '94287082'], [1111111109, '07081804'], [1111111111, '14050471'],
            [1234567890, '89005924'], [2000000000, '69279037'], [20000000000, '65353130']];
    }

    #[DataProvider('vectors')]
    public function test_rfc_sha1_vectors(int $time, string $expected): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame($expected, (new Totp)->code($secret, intdiv($time, 30), 8));
    }

    public function test_window_and_replay_policy(): void
    {
        $totp = new Totp;
        $secret = $totp->generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertSame(99, $totp->matchingStep($secret, $totp->code($secret, 99), 3000, null));
        $this->assertNull($totp->matchingStep($secret, $totp->code($secret, 99), 3000, 99));
        $this->assertNull($totp->matchingStep($secret, 'invalid', 3000, null));
    }
}

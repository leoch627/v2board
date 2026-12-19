<?php

namespace Tests\Feature\Auth;

use App\Ext\TwoFactor\Totp;
use Tests\DatabaseTestCase;

class TotpTest extends DatabaseTestCase
{
    /** RFC 6238 appendix B, SHA1, 8 digits, key "12345678901234567890". */
    public function testRfc6238Vectors()
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $vectors = [
            59 => '94287082',
            1111111109 => '07081804',
            1111111111 => '14050471',
            1234567890 => '89005924',
            2000000000 => '69279037',
            20000000000 => '65353130',
        ];
        foreach ($vectors as $time => $expected) {
            $this->assertSame($expected, Totp::code($secret, Totp::step($time), 8), "T=$time");
        }
    }

    /** RFC 4226 appendix D (HOTP, 6 digits). */
    public function testRfc4226Vectors()
    {
        $expected = ['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'];
        foreach ($expected as $counter => $code) {
            $this->assertSame($code, Totp::hotp('12345678901234567890', $counter));
        }
    }

    public function testBase32RoundTrip()
    {
        for ($i = 0; $i < 20; $i++) {
            $raw = random_bytes(random_int(1, 40));
            $this->assertSame($raw, Totp::base32Decode(Totp::base32Encode($raw)));
        }
        $this->assertSame('foobar', Totp::base32Decode('mzxw6ytboi======'));
        $this->assertNull(Totp::base32Decode('not base32!'));
        $this->assertNull(Totp::base32Decode(''));
        $secret = Totp::generateSecret();
        $this->assertSame(32, strlen($secret));
        $this->assertSame(20, strlen(Totp::base32Decode($secret)));
    }

    public function testMatchWindowAndReplayGuard()
    {
        $secret = Totp::generateSecret();
        $now = 1700000000;
        $step = Totp::step($now);
        $this->assertSame($step, Totp::match($secret, Totp::code($secret, $step), $now));
        $this->assertSame($step - 1, Totp::match($secret, Totp::code($secret, $step - 1), $now));
        $this->assertSame($step + 1, Totp::match($secret, Totp::code($secret, $step + 1), $now));
        $this->assertNull(Totp::match($secret, Totp::code($secret, $step + 2), $now));
        $this->assertNull(Totp::match($secret, Totp::code($secret, $step - 2), $now));
        // steps at or before the last used one never match
        $this->assertNull(Totp::match($secret, Totp::code($secret, $step), $now, 1, $step));
        $this->assertSame($step + 1, Totp::match($secret, Totp::code($secret, $step + 1), $now, 1, $step));
        // spaces are ignored, junk is rejected
        $code = Totp::code($secret, $step);
        $this->assertSame($step, Totp::match($secret, substr($code, 0, 3) . ' ' . substr($code, 3), $now));
        $this->assertNull(Totp::match($secret, 'abcdef', $now));
        $this->assertNull(Totp::match($secret, '12345', $now));
    }

    public function testUri()
    {
        $uri = Totp::uri('JBSWY3DPEHPK3PXP', 'alice@example.com', 'My VPN');
        $this->assertSame('otpauth://totp/My%20VPN:alice%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=My%20VPN&algorithm=SHA1&digits=6&period=30', $uri);
    }
}

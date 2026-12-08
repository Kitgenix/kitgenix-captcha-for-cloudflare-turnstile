<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\TwoFactor;

defined('ABSPATH') || exit;

/**
 * RFC 6238 TOTP / RFC 4226 HOTP with RFC 4648 base32 – compatible with Google
 * Authenticator, Authy, 1Password, Bitwarden, Microsoft Authenticator, etc.
 * (SHA-1, 6 digits, 30-second period).
 */
class Totp {

    public const PERIOD = 30;
    public const DIGITS = 6;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generate_secret(int $bytes = 20): string {
        return self::base32_encode(random_bytes($bytes));
    }

    public static function base32_encode(string $bin): string {
        $out    = '';
        $buffer = 0;
        $bits   = 0;
        $len    = strlen($bin);
        for ($i = 0; $i < $len; $i++) {
            $buffer = ($buffer << 8) | ord($bin[$i]);
            $bits  += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out  .= self::ALPHABET[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $out .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }
        return $out;
    }

    public static function base32_decode(string $b32): string {
        $b32    = strtoupper(preg_replace('/[\s=-]+/', '', $b32));
        $out    = '';
        $buffer = 0;
        $bits   = 0;
        $len    = strlen($b32);
        for ($i = 0; $i < $len; $i++) {
            $v = strpos(self::ALPHABET, $b32[$i]);
            if ($v === false) {
                return '';
            }
            $buffer = ($buffer << 5) | $v;
            $bits  += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out  .= chr(($buffer >> $bits) & 0xFF);
            }
            $buffer &= (1 << $bits) - 1;
        }
        return $out;
    }

    /**
     * HOTP value for a counter.
     */
    public static function hotp(string $key, int $counter, int $digits = self::DIGITS, string $algo = 'sha1'): string {
        $msg  = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hash = hash_hmac($algo, $msg, $key, true);
        $off  = ord($hash[strlen($hash) - 1]) & 0x0F;
        $bin  = ((ord($hash[$off]) & 0x7F) << 24)
              | ((ord($hash[$off + 1]) & 0xFF) << 16)
              | ((ord($hash[$off + 2]) & 0xFF) << 8)
              | (ord($hash[$off + 3]) & 0xFF);
        return str_pad((string) ($bin % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function step(?int $time = null): int {
        return intdiv($time ?? time(), self::PERIOD);
    }

    public static function code(string $key, ?int $time = null, int $digits = self::DIGITS, string $algo = 'sha1'): string {
        return self::hotp($key, self::step($time), $digits, $algo);
    }

    /**
     * Verify a code within ±$window steps, refusing steps at or before $last_step
     * (so a code can't be replayed).
     *
     * @return int|false The matched time step, or false.
     */
    public static function verify(string $key, string $code, int $last_step = 0, int $window = 1, ?int $time = null) {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', (string) $code)) {
            return false;
        }
        $now = self::step($time);
        for ($i = -$window; $i <= $window; $i++) {
            $step = $now + $i;
            if ($step <= $last_step) {
                continue;
            }
            if (hash_equals(self::hotp($key, $step), $code)) {
                return $step;
            }
        }
        return false;
    }

    public static function provisioning_uri(string $issuer, string $account, string $secret_b32): string {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret'    => $secret_b32,
            'issuer'    => $issuer,
            'algorithm' => 'SHA1',
            'digits'    => self::DIGITS,
            'period'    => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}

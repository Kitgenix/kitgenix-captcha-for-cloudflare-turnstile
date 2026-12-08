<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\TwoFactor;

defined('ABSPATH') || exit;

/**
 * Self-contained WebAuthn (passkey) relying-party verification.
 *
 * Supports ES256 (P-256), RS256 and EdDSA (Ed25519) credentials – what every
 * platform authenticator and security key in use today produces. Attestation is
 * requested as "none" (we only need the public key, not proof of the device
 * model), so attestation statements are accepted without being verified.
 *
 * Everything here is pure functions that throw \RuntimeException on any
 * failure, so the login/profile code can't accidentally treat a half-verified
 * response as valid.
 */
class Webauthn {

    public const ALG_ES256 = -7;
    public const ALG_RS256 = -257;
    public const ALG_EDDSA = -8;

    private const FLAG_UP = 0x01;
    private const FLAG_UV = 0x04;
    private const FLAG_AT = 0x40;
    private const FLAG_ED = 0x80;

    /* =========================================================
     * Encoding helpers
     * ======================================================= */

    public static function b64url_encode(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64url_decode(string $s): string {
        $s   = strtr(trim($s), '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($s, true);
        if ($out === false) {
            throw new \RuntimeException('bad_base64');
        }
        return $out;
    }

    public static function new_challenge(): string {
        return self::b64url_encode(random_bytes(32));
    }

    /* =========================================================
     * CBOR (RFC 8949) – the subset WebAuthn uses
     * ======================================================= */

    /**
     * @return mixed
     */
    public static function cbor_decode(string $data, int &$offset = 0, int $depth = 0) {
        if ($depth > 16) {
            throw new \RuntimeException('cbor_too_deep');
        }
        $len = strlen($data);
        if ($offset >= $len) {
            throw new \RuntimeException('cbor_truncated');
        }
        $ib    = ord($data[$offset++]);
        $major = $ib >> 5;
        $info  = $ib & 0x1F;

        if ($major === 7) {
            switch ($info) {
                case 20: return false;
                case 21: return true;
                case 22: return null;
                case 23: return null; // undefined
                case 25: $offset += 2; return 0.0; // half float – not used by WebAuthn
                case 26: $f = unpack('G', self::take($data, $offset, 4)); return $f[1];
                case 27: $f = unpack('E', self::take($data, $offset, 8)); return $f[1];
                default: throw new \RuntimeException('cbor_simple_unsupported');
            }
        }

        $arg = self::cbor_arg($data, $offset, $info);

        switch ($major) {
            case 0:
                return $arg;
            case 1:
                return -1 - $arg;
            case 2:
                return self::take($data, $offset, $arg);
            case 3:
                return self::take($data, $offset, $arg);
            case 4:
                $out = [];
                for ($i = 0; $i < $arg; $i++) {
                    $out[] = self::cbor_decode($data, $offset, $depth + 1);
                }
                return $out;
            case 5:
                $out = [];
                for ($i = 0; $i < $arg; $i++) {
                    $k = self::cbor_decode($data, $offset, $depth + 1);
                    if (!is_int($k) && !is_string($k)) {
                        throw new \RuntimeException('cbor_bad_map_key');
                    }
                    $out[$k] = self::cbor_decode($data, $offset, $depth + 1);
                }
                return $out;
            case 6:
                return self::cbor_decode($data, $offset, $depth + 1); // ignore tags
        }
        throw new \RuntimeException('cbor_bad_major');
    }

    private static function cbor_arg(string $data, int &$offset, int $info): int {
        if ($info < 24) {
            return $info;
        }
        switch ($info) {
            case 24: return ord(self::take($data, $offset, 1));
            case 25: return unpack('n', self::take($data, $offset, 2))[1];
            case 26: return unpack('N', self::take($data, $offset, 4))[1];
            case 27:
                $v = unpack('J', self::take($data, $offset, 8))[1];
                if ($v < 0) {
                    throw new \RuntimeException('cbor_int_overflow');
                }
                return $v;
        }
        throw new \RuntimeException('cbor_indefinite_unsupported');
    }

    private static function take(string $data, int &$offset, int $n): string {
        if ($n < 0 || $offset + $n > strlen($data)) {
            throw new \RuntimeException('cbor_truncated');
        }
        $out     = substr($data, $offset, $n);
        $offset += $n;
        return $out;
    }

    /* =========================================================
     * Authenticator data
     * ======================================================= */

    /**
     * @return array{rp_id_hash:string,flags:int,sign_count:int,aaguid?:string,credential_id?:string,cose_key?:array,cose_raw?:string}
     */
    public static function parse_auth_data(string $auth): array {
        if (strlen($auth) < 37) {
            throw new \RuntimeException('auth_data_short');
        }
        $out = [
            'rp_id_hash' => substr($auth, 0, 32),
            'flags'      => ord($auth[32]),
            'sign_count' => unpack('N', substr($auth, 33, 4))[1],
        ];
        $offset = 37;
        if ($out['flags'] & self::FLAG_AT) {
            if (strlen($auth) < $offset + 18) {
                throw new \RuntimeException('auth_data_short');
            }
            $out['aaguid'] = substr($auth, $offset, 16);
            $offset       += 16;
            $id_len        = unpack('n', substr($auth, $offset, 2))[1];
            $offset       += 2;
            if (strlen($auth) < $offset + $id_len) {
                throw new \RuntimeException('auth_data_short');
            }
            $out['credential_id'] = substr($auth, $offset, $id_len);
            $offset              += $id_len;
            $start                = $offset;
            $key                  = self::cbor_decode($auth, $offset);
            if (!is_array($key)) {
                throw new \RuntimeException('bad_cose_key');
            }
            $out['cose_key'] = $key;
            $out['cose_raw'] = substr($auth, $start, $offset - $start);
        }
        if ($out['flags'] & self::FLAG_ED) {
            self::cbor_decode($auth, $offset); // extensions – parsed only to validate
        }
        if ($offset !== strlen($auth)) {
            throw new \RuntimeException('auth_data_trailing_bytes');
        }
        return $out;
    }

    /* =========================================================
     * COSE key → verifiable public key
     * ======================================================= */

    /**
     * @param array<int,mixed> $cose
     * @return array{alg:int,key:string} key is a PEM for ES256/RS256, "ed25519:<b64>" for EdDSA.
     */
    public static function cose_to_public_key(array $cose): array {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;

        if ($kty === 2 && $alg === self::ALG_ES256) {
            $x = $cose[-2] ?? '';
            $y = $cose[-3] ?? '';
            if (($cose[-1] ?? null) !== 1 || !is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new \RuntimeException('bad_ec2_key');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
            return [ 'alg' => self::ALG_ES256, 'key' => self::pem($der) ];
        }
        if ($kty === 3 && $alg === self::ALG_RS256) {
            $n = $cose[-1] ?? '';
            $e = $cose[-2] ?? '';
            if (!is_string($n) || !is_string($e) || strlen($n) < 256 || $e === '') {
                throw new \RuntimeException('bad_rsa_key');
            }
            $rsa  = self::der_seq(self::der_int($n) . self::der_int($e));
            $algo = self::der_seq(hex2bin('06092a864886f70d010101') . "\x05\x00");
            $der  = self::der_seq($algo . self::der_tlv(0x03, "\x00" . $rsa));
            return [ 'alg' => self::ALG_RS256, 'key' => self::pem($der) ];
        }
        if ($kty === 1 && $alg === self::ALG_EDDSA) {
            $x = $cose[-2] ?? '';
            if (($cose[-1] ?? null) !== 6 || !is_string($x) || strlen($x) !== 32) {
                throw new \RuntimeException('bad_okp_key');
            }
            return [ 'alg' => self::ALG_EDDSA, 'key' => 'ed25519:' . base64_encode($x) ];
        }
        throw new \RuntimeException('unsupported_algorithm');
    }

    private static function der_len(int $len): string {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function der_tlv(int $tag, string $value): string {
        return chr($tag) . self::der_len(strlen($value)) . $value;
    }

    private static function der_seq(string $inner): string {
        return self::der_tlv(0x30, $inner);
    }

    private static function der_int(string $unsigned_be): string {
        $v = ltrim($unsigned_be, "\x00");
        if ($v === '' || (ord($v[0]) & 0x80)) {
            $v = "\x00" . $v;
        }
        return self::der_tlv(0x02, $v);
    }

    private static function pem(string $der): string {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function verify_signature(int $alg, string $key, string $data, string $sig): bool {
        if ($alg === self::ALG_EDDSA) {
            if (strpos($key, 'ed25519:') !== 0 || !function_exists('sodium_crypto_sign_verify_detached') || strlen($sig) !== 64) {
                return false;
            }
            $pk = base64_decode(substr($key, 8), true);
            return $pk !== false && strlen($pk) === 32 && sodium_crypto_sign_verify_detached($sig, $data, $pk);
        }
        if (!in_array($alg, [ self::ALG_ES256, self::ALG_RS256 ], true) || !function_exists('openssl_verify')) {
            return false;
        }
        $res = openssl_pkey_get_public($key);
        if ($res === false) {
            return false;
        }
        return openssl_verify($data, $sig, $res, OPENSSL_ALGO_SHA256) === 1;
    }

    /* =========================================================
     * Ceremonies
     * ======================================================= */

    /**
     * @param string[] $origins Allowed origins (scheme://host[:port]).
     * @return array<string,mixed>
     */
    private static function check_client_data(string $client_json, string $type, string $challenge, array $origins): array {
        $cd = json_decode($client_json, true);
        if (!is_array($cd)) {
            throw new \RuntimeException('bad_client_data');
        }
        if (($cd['type'] ?? '') !== $type) {
            throw new \RuntimeException('wrong_type');
        }
        if (!is_string($cd['challenge'] ?? null) || $challenge === '' || !hash_equals($challenge, (string) $cd['challenge'])) {
            throw new \RuntimeException('challenge_mismatch');
        }
        if (!in_array((string) ($cd['origin'] ?? ''), $origins, true)) {
            throw new \RuntimeException('origin_mismatch');
        }
        if (!empty($cd['crossOrigin'])) {
            throw new \RuntimeException('cross_origin');
        }
        return $cd;
    }

    /**
     * Verify a navigator.credentials.create() response.
     *
     * @param string[] $origins
     * @return array{id:string,key:string,alg:int,sign_count:int,aaguid:string,uv:bool,backup:bool}
     */
    public static function verify_registration(string $client_data_b64, string $attestation_b64, string $challenge, string $rp_id, array $origins, bool $require_uv = true): array {
        $client_json = self::b64url_decode($client_data_b64);
        self::check_client_data($client_json, 'webauthn.create', $challenge, $origins);

        $offset = 0;
        $att    = self::cbor_decode(self::b64url_decode($attestation_b64), $offset);
        if (!is_array($att) || !isset($att['authData'], $att['fmt']) || !is_string($att['authData'])) {
            throw new \RuntimeException('bad_attestation_object');
        }
        $auth = self::parse_auth_data($att['authData']);
        if (!hash_equals(hash('sha256', $rp_id, true), $auth['rp_id_hash'])) {
            throw new \RuntimeException('rp_id_mismatch');
        }
        if (!($auth['flags'] & self::FLAG_UP)) {
            throw new \RuntimeException('user_not_present');
        }
        if ($require_uv && !($auth['flags'] & self::FLAG_UV)) {
            throw new \RuntimeException('user_not_verified');
        }
        if (empty($auth['credential_id']) || empty($auth['cose_key'])) {
            throw new \RuntimeException('no_credential');
        }
        $pk = self::cose_to_public_key($auth['cose_key']);

        return [
            'id'         => self::b64url_encode($auth['credential_id']),
            'key'        => $pk['key'],
            'alg'        => $pk['alg'],
            'sign_count' => (int) $auth['sign_count'],
            'aaguid'     => bin2hex((string) ($auth['aaguid'] ?? '')),
            'uv'         => (bool) ($auth['flags'] & self::FLAG_UV),
            'backup'     => (bool) ($auth['flags'] & 0x08),
        ];
    }

    /**
     * Verify a navigator.credentials.get() response against a stored credential.
     *
     * @param array{key:string,alg:int,sign_count:int} $credential
     * @param string[] $origins
     * @return int The new signature counter to store.
     */
    public static function verify_assertion(array $credential, string $client_data_b64, string $auth_data_b64, string $signature_b64, string $challenge, string $rp_id, array $origins, bool $require_uv = true): int {
        $client_json = self::b64url_decode($client_data_b64);
        self::check_client_data($client_json, 'webauthn.get', $challenge, $origins);

        $auth_raw = self::b64url_decode($auth_data_b64);
        $auth     = self::parse_auth_data($auth_raw);
        if (!hash_equals(hash('sha256', $rp_id, true), $auth['rp_id_hash'])) {
            throw new \RuntimeException('rp_id_mismatch');
        }
        if (!($auth['flags'] & self::FLAG_UP)) {
            throw new \RuntimeException('user_not_present');
        }
        if ($require_uv && !($auth['flags'] & self::FLAG_UV)) {
            throw new \RuntimeException('user_not_verified');
        }
        $signed = $auth_raw . hash('sha256', $client_json, true);
        if (!self::verify_signature((int) $credential['alg'], (string) $credential['key'], $signed, self::b64url_decode($signature_b64))) {
            throw new \RuntimeException('bad_signature');
        }
        $stored = (int) ($credential['sign_count'] ?? 0);
        $new    = (int) $auth['sign_count'];
        if (($stored > 0 || $new > 0) && $new <= $stored) {
            throw new \RuntimeException('sign_count_regressed'); // possible cloned authenticator
        }
        return $new;
    }
}

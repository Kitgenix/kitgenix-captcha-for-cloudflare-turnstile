<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\TwoFactor;

defined('ABSPATH') || exit;

/**
 * Minimal QR Code (ISO/IEC 18004) encoder: byte mode, error-correction level M,
 * versions 1–20 (up to 331 bytes) – plenty for an otpauth:// URI. Renders SVG.
 *
 * Generating the authenticator QR code locally means the TOTP secret never
 * leaves the site (no third-party QR image service).
 */
class Qr_Code {

    /** [ec codewords per block, g1 blocks, g1 data cw, g2 blocks, g2 data cw] for level M */
    private const EC_M = [
        1 => [10, 1, 16, 0, 0], 2 => [16, 1, 28, 0, 0], 3 => [26, 1, 44, 0, 0], 4 => [18, 2, 32, 0, 0],
        5 => [24, 2, 43, 0, 0], 6 => [16, 4, 27, 0, 0], 7 => [18, 4, 31, 0, 0], 8 => [22, 2, 38, 2, 39],
        9 => [22, 3, 36, 2, 37], 10 => [26, 4, 43, 1, 44], 11 => [30, 1, 50, 4, 51], 12 => [22, 6, 36, 2, 37],
        13 => [22, 8, 37, 1, 38], 14 => [24, 4, 40, 5, 41], 15 => [24, 5, 41, 5, 42], 16 => [28, 7, 45, 3, 46],
        17 => [28, 10, 46, 1, 47], 18 => [26, 9, 43, 4, 44], 19 => [26, 3, 44, 11, 45], 20 => [26, 3, 41, 13, 42],
    ];

    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38],
        8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50], 11 => [6, 30, 54], 12 => [6, 32, 58],
        13 => [6, 34, 62], 14 => [6, 26, 46, 66], 15 => [6, 26, 48, 70], 16 => [6, 26, 50, 74],
        17 => [6, 30, 54, 78], 18 => [6, 30, 56, 82], 19 => [6, 30, 58, 86], 20 => [6, 34, 62, 90],
    ];

    /** @var int */
    private $version;
    /** @var int */
    private $size;
    /** @var array<int,array<int,bool>> [y][x] */
    private $modules = [];
    /** @var array<int,array<int,bool>> */
    private $is_function = [];
    /** @var int */
    public $mask = 0;

    /**
     * @param string   $data  Bytes to encode.
     * @param int|null $mask  Force a mask pattern (0–7); null picks the best.
     * @param int|null $version Force a version; null picks the smallest that fits.
     */
    public static function encode(string $data, ?int $mask = null, ?int $version = null): self {
        $len = strlen($data);
        if ($version === null) {
            for ($v = 1; $v <= 20; $v++) {
                if ($len <= self::capacity_bytes($v)) {
                    $version = $v;
                    break;
                }
            }
        }
        if ($version === null || $len > self::capacity_bytes($version)) {
            throw new \InvalidArgumentException('Data too long for a QR code');
        }
        $qr = new self();
        $qr->version = $version;
        $qr->size    = $version * 4 + 17;
        $qr->build(self::codewords($data, $version), $mask);
        return $qr;
    }

    private static function data_codewords(int $v): int {
        [, $b1, $d1, $b2, $d2] = self::EC_M[$v];
        return $b1 * $d1 + $b2 * $d2;
    }

    private static function capacity_bytes(int $v): int {
        $count_bits = $v <= 9 ? 8 : 16;
        return intdiv(self::data_codewords($v) * 8 - 4 - $count_bits, 8);
    }

    /**
     * @return int[] Final interleaved codewords (data + EC).
     */
    private static function codewords(string $data, int $v): array {
        $bits = [];
        $push = static function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $push(0b0100, 4);
        $push(strlen($data), $v <= 9 ? 8 : 16);
        foreach (str_split($data) as $ch) {
            if ($ch !== '') {
                $push(ord($ch), 8);
            }
        }
        $capacity = self::data_codewords($v) * 8;
        $push(0, min(4, $capacity - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $bytes = [];
        foreach (array_chunk($bits, 8) as $chunk) {
            $b = 0;
            foreach ($chunk as $bit) {
                $b = ($b << 1) | $bit;
            }
            $bytes[] = $b;
        }
        for ($pad = 0xEC; count($bytes) < self::data_codewords($v); $pad ^= 0xEC ^ 0x11) {
            $bytes[] = $pad;
        }

        [$ec_len, $b1, $d1, $b2, $d2] = self::EC_M[$v];
        $blocks = [];
        $offset = 0;
        foreach ([[$b1, $d1], [$b2, $d2]] as [$count, $dlen]) {
            for ($i = 0; $i < $count; $i++) {
                $blocks[] = array_slice($bytes, $offset, $dlen);
                $offset  += $dlen;
            }
        }
        $divisor = self::rs_divisor($ec_len);
        $ecs     = array_map(static function ($blk) use ($divisor) {
            return self::rs_remainder($blk, $divisor);
        }, $blocks);

        $out    = [];
        $max_d  = max($d1, $d2);
        for ($i = 0; $i < $max_d; $i++) {
            foreach ($blocks as $blk) {
                if (isset($blk[$i])) {
                    $out[] = $blk[$i];
                }
            }
        }
        for ($i = 0; $i < $ec_len; $i++) {
            foreach ($ecs as $ec) {
                $out[] = $ec[$i];
            }
        }
        return $out;
    }

    private static function gf_mul(int $x, int $y): int {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z & 0xFF;
    }

    /**
     * @return int[]
     */
    private static function rs_divisor(int $degree): array {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gf_mul($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gf_mul($root, 0x02);
        }
        return $result;
    }

    /**
     * @param int[] $data
     * @param int[] $divisor
     * @return int[]
     */
    private static function rs_remainder(array $data, array $divisor): array {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) {
                $result[$i] ^= self::gf_mul($coef, $factor);
            }
        }
        return $result;
    }

    /**
     * @param int[] $codewords
     */
    private function build(array $codewords, ?int $mask): void {
        $n = $this->size;
        $this->modules     = array_fill(0, $n, array_fill(0, $n, false));
        $this->is_function = array_fill(0, $n, array_fill(0, $n, false));

        // Timing patterns
        for ($i = 0; $i < $n; $i++) {
            $this->set_fn(6, $i, $i % 2 === 0);
            $this->set_fn($i, 6, $i % 2 === 0);
        }
        // Finder patterns (+ separators)
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $dist = max(abs($dx), abs($dy));
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $this->set_fn($x, $y, $dist !== 2 && $dist !== 4);
                    }
                }
            }
        }
        // Alignment patterns
        $pos = self::ALIGN[$this->version];
        $cnt = count($pos);
        for ($i = 0; $i < $cnt; $i++) {
            for ($j = 0; $j < $cnt; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $cnt - 1) || ($i === $cnt - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set_fn($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // Reserve format area (drawn for real once the mask is known) + version info
        $this->draw_format(0);
        $this->draw_version();

        // Data, zigzag
        $total_bits = count($codewords) * 8;
        $i = 0;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $n; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x      = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y      = $upward ? $n - 1 - $vert : $vert;
                    if (!$this->is_function[$y][$x] && $i < $total_bits) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }

        if ($mask === null) {
            $best = PHP_INT_MAX;
            $mask = 0;
            for ($m = 0; $m < 8; $m++) {
                $this->apply_mask($m);
                $this->draw_format($m);
                $p = $this->penalty();
                if ($p < $best) {
                    $best = $p;
                    $mask = $m;
                }
                $this->apply_mask($m); // undo (XOR)
            }
        }
        $this->mask = $mask;
        $this->apply_mask($mask);
        $this->draw_format($mask);
    }

    private function set_fn(int $x, int $y, bool $dark): void {
        $this->modules[$y][$x]     = $dark;
        $this->is_function[$y][$x] = true;
    }

    private function draw_format(int $mask): void {
        $data = (0 << 3) | $mask; // level M = 00
        $rem  = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $n    = $this->size;
        $bit  = static function (int $i) use ($bits): bool {
            return (($bits >> $i) & 1) === 1;
        };
        for ($i = 0; $i <= 5; $i++) {
            $this->set_fn(8, $i, $bit($i));
        }
        $this->set_fn(8, 7, $bit(6));
        $this->set_fn(8, 8, $bit(7));
        $this->set_fn(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set_fn(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set_fn($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set_fn(8, $n - 15 + $i, $bit($i));
        }
        $this->set_fn(8, $n - 8, true); // dark module
    }

    private function draw_version(): void {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($this->version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a    = $this->size - 11 + $i % 3;
            $b    = intdiv($i, 3);
            $this->set_fn($a, $b, $dark);
            $this->set_fn($b, $a, $dark);
        }
    }

    private function apply_mask(int $mask): void {
        $n = $this->size;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($this->is_function[$y][$x]) {
                    continue;
                }
                switch ($mask) {
                    case 0: $inv = ($x + $y) % 2 === 0; break;
                    case 1: $inv = $y % 2 === 0; break;
                    case 2: $inv = $x % 3 === 0; break;
                    case 3: $inv = ($x + $y) % 3 === 0; break;
                    case 4: $inv = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                    case 5: $inv = ($x * $y) % 2 + ($x * $y) % 3 === 0; break;
                    case 6: $inv = (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
                    default: $inv = ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0; break;
                }
                if ($inv) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /**
     * Standard penalty rules N1 (runs), N2 (2×2 blocks), N3 (finder-like
     * patterns) and N4 (dark/light balance).
     */
    private function penalty(): int {
        $n = $this->size;
        $p = 0;
        $lines = [];
        for ($y = 0; $y < $n; $y++) {
            $lines[] = $this->modules[$y];
        }
        for ($x = 0; $x < $n; $x++) {
            $col = [];
            for ($y = 0; $y < $n; $y++) {
                $col[] = $this->modules[$y][$x];
            }
            $lines[] = $col;
        }
        foreach ($lines as $line) {
            $run = 1;
            for ($i = 1; $i <= $n; $i++) {
                if ($i < $n && $line[$i] === $line[$i - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $p += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            $s = implode('', array_map(static function ($b) {
                return $b ? '1' : '0';
            }, $line));
            $p += 40 * (substr_count($s, '10111010000') + substr_count($s, '00001011101'));
        }
        $dark = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $c = $this->modules[$y][$x];
                if ($c) {
                    $dark++;
                }
                if ($x < $n - 1 && $y < $n - 1 && $c === $this->modules[$y][$x + 1] && $c === $this->modules[$y + 1][$x] && $c === $this->modules[$y + 1][$x + 1]) {
                    $p += 3;
                }
            }
        }
        $total = $n * $n;
        $p += 10 * max(0, intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1);
        return $p;
    }

    public function size(): int {
        return $this->size;
    }

    public function version(): int {
        return $this->version;
    }

    public function is_dark(int $x, int $y): bool {
        return $this->modules[$y][$x];
    }

    /**
     * Module matrix as rows of '1'/'0' strings (tests).
     *
     * @return string[]
     */
    public function rows(): array {
        return array_map(static function ($row) {
            return implode('', array_map(static function ($b) {
                return $b ? '1' : '0';
            }, $row));
        }, $this->modules);
    }

    public function to_svg(int $pixel_size = 200, string $label = ''): string {
        $quiet = 4;
        $dim   = $this->size + 2 * $quiet;
        $path  = '';
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->modules[$y][$x]) {
                    $path .= 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . 'h1v1h-1z';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" width="' . $pixel_size . '" height="' . $pixel_size . '" shape-rendering="crispEdges" role="img"'
            . ($label !== '' ? ' aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '"' : '') . '>'
            . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
    }
}

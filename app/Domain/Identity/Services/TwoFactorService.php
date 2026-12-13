<?php

namespace App\Domain\Identity\Services;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class TwoFactorService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $length = 32): string
    {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = Str::upper(Str::random(5)).'-'.Str::upper(Str::random(5));
        }

        return $codes;
    }

    /**
     * @param  list<string>  $codes
     */
    public function hashRecoveryCodes(array $codes): string
    {
        return json_encode(array_map(fn (string $code): string => Hash::make($code), $codes), JSON_THROW_ON_ERROR);
    }

    public function verifyCode(string $secret, string $code, ?int $timestamp = null): bool
    {
        $normalized = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{6}$/', $normalized)) {
            return false;
        }
        $slice = (int) floor(($timestamp ?? time()) / 30);
        for ($offset = -1; $offset <= 1; $offset++) {
            if (hash_equals($this->totp($secret, $slice + $offset), $normalized)) {
                return true;
            }
        }

        return false;
    }

    public function currentCode(string $secret, ?int $timestamp = null): string
    {
        return $this->totp($secret, (int) floor(($timestamp ?? time()) / 30));
    }

    public function consumeRecoveryCode(string $encodedHashes, string $code): ?string
    {
        $hashes = json_decode($encodedHashes, true);
        if (! is_array($hashes)) {
            return null;
        }
        $normalized = Str::upper(trim($code));
        foreach ($hashes as $index => $hash) {
            if (is_string($hash) && Hash::check($normalized, $hash)) {
                unset($hashes[$index]);

                return json_encode(array_values($hashes), JSON_THROW_ON_ERROR);
            }
        }

        return null;
    }

    public function provisioningUri(string $email, string $secret, string $issuer = 'SanCore POS'): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&digits=6&period=30',
            rawurlencode($issuer),
            rawurlencode($email),
            $secret,
            rawurlencode($issuer),
        );
    }

    private function totp(string $secret, int $slice): string
    {
        $key = $this->base32Decode($secret);
        $time = pack('N*', 0).pack('N*', $slice);
        $hash = hash_hmac('sha1', $time, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';
        for ($i = 0, $len = strlen($secret); $i < $len; $i++) {
            $val = strpos(self::BASE32_ALPHABET, $secret[$i]);
            if ($val === false) {
                continue;
            }
            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}

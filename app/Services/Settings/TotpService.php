<?php

namespace App\Services\Settings;

/**
 * TOTP (RFC 6238) implementation — Google Authenticator compatible.
 * No external packages required.
 */
class TotpService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30; // seconds

    private const DIGITS = 6;

    /**
     * Generate a new random Base32 secret.
     */
    public function generateSecret(int $length = 32): string
    {
        $secret = '';

        for ($i = 0; $i < $length; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    /**
     * otpauth:// URI for QR code scanning (frontend renders the QR).
     */
    public function otpauthUri(string $secret, string $accountName, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($accountName)
            .'?secret='.$secret
            .'&issuer='.rawurlencode($issuer)
            .'&algorithm=SHA1&digits='.self::DIGITS
            .'&period='.self::PERIOD;
    }

    /**
     * Current TOTP code.
     */
    public function currentCode(string $secret, ?int $timestamp = null): string
    {
        return $this->code($secret, intdiv($timestamp ?? time(), self::PERIOD));
    }

    /**
     * Verify a code with a ±1 time-step window.
     */
    public function verify(string $secret, string $code): bool
    {
        $counter = intdiv(time(), self::PERIOD);

        foreach ([$counter - 1, $counter, $counter + 1] as $step) {
            if (hash_equals($this->code($secret, $step), $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate hashed backup codes (single-use).
     *
     * @return array<int, string> plain-text codes (shown once to the user)
     */
    public function generateBackupCodes(int $count = 10): array
    {
        $codes = [];

        for ($i = 0; $i < $count; $i++) {
            $codes[] = strtoupper(bin2hex(random_bytes(5))); // 10-char code
        }

        return $codes;
    }

    protected function code(string $base32Secret, int $counter): string
    {
        $key = $this->base32Decode($base32Secret);

        // 8-byte big-endian counter
        $binaryCounter = pack('N2', intdiv($counter, 0x100000000), $counter % 0x100000000);

        $hash = hash_hmac('sha1', $binaryCounter, $key, true);

        // Dynamic truncation (RFC 4226)
        $offset = ord(substr($hash, -1)) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    protected function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32));

        $bits = '';
        foreach (str_split($b32) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char) ?: 0), 5, '0', STR_PAD_LEFT);
        }

        $binary = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $binary .= chr(bindec($byte));
            }
        }

        return $binary;
    }
}

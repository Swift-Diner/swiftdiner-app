<?php

namespace App\Platform;

/** Time-based one-time passwords as defined by RFC 6238: SHA-1, six digits, 30 seconds. */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    public function newSecret(): string
    {
        return $this->encode(random_bytes(20));
    }

    /** Returns the matching time step, or null. Steps up to and including $lastStep were already used. */
    public function match(string $secret, string $code, ?int $lastStep, ?int $time = null): ?int
    {
        $now = intdiv($time ?? now()->getTimestamp(), self::PERIOD);
        $matched = null;
        // One step either way allows for a phone clock that is slightly off.
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (hash_equals($this->code($secret, $step), $code) && ($lastStep === null || $step > $lastStep)) {
                $matched = $step;
            }
        }

        return $matched;
    }

    public function code(string $secret, ?int $step = null): string
    {
        $step ??= intdiv(now()->getTimestamp(), self::PERIOD);
        $hash = hash_hmac('sha1', pack('J', $step), $this->decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public function uri(string $secret, string $issuer, string $account): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?'.http_build_query(
            ['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => self::PERIOD], '', '&', PHP_QUERY_RFC3986);
    }

    private function encode(string $bytes): string
    {
        $bits = implode('', array_map(fn ($byte) => str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT), str_split($bytes)));

        return implode('', array_map(fn ($group) => self::ALPHABET[bindec(str_pad($group, 5, '0'))], str_split($bits, 5)));
    }

    private function decode(string $secret): string
    {
        $bits = implode('', array_map(fn ($letter) => str_pad(decbin(strpos(self::ALPHABET, $letter)), 5, '0', STR_PAD_LEFT), str_split($secret)));

        return implode('', array_map(fn ($byte) => chr(bindec($byte)), array_filter(str_split($bits, 8), fn ($byte) => strlen($byte) === 8)));
    }
}

<?php

namespace App\Auth\Zalo;

/**
 * Normalized Zalo profile. The raw payload is kept for debugging but must
 * never be logged or rendered in full.
 */
final readonly class ZaloProfile
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $externalSubject,
        public string $displayName,
        public ?string $pictureUrl = null,
        public ?string $phone = null,
        public array $raw = [],
    ) {}

    public function maskedPhone(): ?string
    {
        if ($this->phone === null || $this->phone === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $this->phone) ?? '';
        $tail = substr($digits, -3);

        return $tail === '' ? null : '••••••'.$tail;
    }
}

<?php

namespace App\Services\Prospecting;

/**
 * One establishment as one source reported it, before merging: a CNPJ office
 * or an Overture place. Phones are already in ProspectPhone's spelling and
 * links already sorted into websites, social profiles and WhatsApp numbers.
 */
final class FoundPlace
{
    /**
     * @param  'cnpj'|'overture'  $source
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @param  list<string>  $websites
     * @param  list<string>  $socials
     * @param  list<string>  $whatsapps  numbers the source itself links as WhatsApp
     */
    public function __construct(
        public readonly string $source,
        public readonly string $sourceId,
        public readonly string $name,
        public readonly ?string $legalName = null,
        public readonly ?string $cnpj = null,
        public readonly ?bool $head = null,
        public readonly ?string $category = null,
        public readonly ?string $size = null,
        public readonly ?bool $mei = null,
        public readonly ?string $address = null,
        public readonly ?string $city = null,
        public readonly ?string $uf = null,
        public readonly ?string $postcode = null,
        public readonly ?float $lat = null,
        public readonly ?float $lng = null,
        public readonly array $phones = [],
        public readonly array $emails = [],
        public readonly array $websites = [],
        public readonly array $socials = [],
        public readonly array $whatsapps = [],
        public readonly ?string $brand = null,
        public readonly ?float $confidence = null,
    ) {}

    public function cnpjRoot(): ?string
    {
        return $this->cnpj !== null ? substr($this->cnpj, 0, 8) : null;
    }

    /** Postcode as digits, for comparing two sources' spellings. */
    public function postcodeDigits(): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $this->postcode);

        return $digits !== '' ? $digits : null;
    }
}

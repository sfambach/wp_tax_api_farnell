<?php declare(strict_types=1);

namespace TaxApiFarnell\WordPress;

use Taxmod\WordPress\Import\StoredSecret;

/**
 * The Farnell (element14) API key from the tab «Farnell», in the modeller's sealed store (D-951, D-1409). A constant in wp-config.php
 * goes first (D-944). element14 gives it at partner.element14.com (free, 2 calls a second, 1000 a day).
 */
final class StoredKey
{
    private readonly StoredSecret $secret;

    public function __construct()
    {
        $this->secret = new StoredSecret('taxmod_farnell_key', 'farnell', 'TAXFARNELL_API_KEY');
    }

    public function fromConstant(): bool
    {
        return $this->secret->slot()->fromConstant();
    }

    public function key(): ?string
    {
        return $this->secret->value();
    }

    public function isStored(): bool
    {
        return $this->secret->slot()->isStored();
    }

    /** true when a key is stored but no longer opens — the salts in wp-config.php changed */
    public function broken(): bool
    {
        return $this->secret->slot()->broken();
    }

    /** An empty key keeps the stored one. Caller has checked capability and nonce and sanitized. */
    public function save(#[\SensitiveParameter] string $key): void
    {
        $this->secret->save($key);
    }

    public function forget(): void
    {
        $this->secret->forget();
    }
}

<?php declare(strict_types=1);

namespace TaxApiFarnell\Core;

/**
 * Farnell's (element14) Product Search API: the request for words, a Farnell order code or a maker number, and its
 * answer read into offers for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6).
 *
 * A Farnell order code is digits only (e.g. 1574381) and is looked up exactly (`id:`); anything else is a keyword
 * search (`any:`), which also finds maker numbers. The store decides language and currency (de.farnell.com: euro).
 *
 * ```mermaid
 * flowchart LR
 *   Q["Bezeichnung / Bestellnr."] --> R["GET catalog/products?term=any:… | id:…"] --> P["products"] --> O["Angebote: Nr., Preis für Menge, Lager"]
 * ```
 *
 * @see https://partner.element14.com/docs/Product_Search_API_REST__Description
 */
final class FarnellSearch
{
    public const MERCHANT = 'Farnell';
    public const BASE     = 'https://api.element14.com/catalog/products';
    public const STORE    = 'de.farnell.com';

    /** Offers shown per keyword search. */
    private const RECORDS = 10;

    /** The query string of a search; the key goes along as a parameter, as element14 asks. */
    public static function url(string $query, #[\SensitiveParameter] string $key, string $store = self::STORE): string
    {
        return self::BASE . '?' . http_build_query(self::parameters($query, $key, $store), '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, string|int> */
    public static function parameters(string $query, #[\SensitiveParameter] string $key, string $store = self::STORE): array
    {
        $query = trim($query);

        if ($query === '') {
            throw FarnellApiError::emptyQuery();
        }

        $exact      = preg_match('/^\d{6,8}$/', $query) === 1;
        $parameters = [
            'term'                           => ($exact ? 'id:' : 'any:') . $query,
            'storeInfo.id'                   => $store,
            'resultsSettings.responseGroup'  => 'medium',
            'callInfo.responseDataFormat'    => 'JSON',
            'callInfo.apiKey'                => $key,
        ];

        return $exact ? $parameters : $parameters + ['resultsSettings.offset' => 0, 'resultsSettings.numberOfResults' => self::RECORDS];
    }

    /**
     * The currency of a store: euro for the stores of the euro countries, otherwise what the setting says.
     */
    public static function currencyOf(string $store): string
    {
        return match (true) {
            str_starts_with($store, 'uk.'), str_contains($store, 'cpc.') => 'GBP',
            str_starts_with($store, 'ch.')                                => 'CHF',
            str_contains($store, 'newark.')                               => 'USD',
            default                                                       => 'EUR',
        };
    }

    /**
     * @param array<string, mixed> $answer the decoded JSON; keyword, order code and maker number searches name their
     *                                     result differently, each with `products`
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, breaks: list<array{0: int, 1: float|int|string}>, currency: string, min: int, mult: int, url: string}>
     */
    public static function offers(array $answer, string $store = self::STORE): array
    {
        if (($error = self::errorText($answer)) !== null) {
            throw FarnellApiError::refused($error);
        }

        $products = [];

        foreach ($answer as $result) {
            if (is_array($result) && is_array($result['products'] ?? null)) {
                $products = $result['products'];

                break;
            }
        }

        $out = [];

        foreach ($products as $product) {
            $sku = is_array($product) ? trim((string) ($product['sku'] ?? '')) : '';

            if ($sku === '') {
                continue;
            }

            $breaks = [];

            foreach ((array) ($product['prices'] ?? []) as $break) {
                if (is_array($break) && is_numeric($break['cost'] ?? null)) {
                    $breaks[] = [(int) ($break['from'] ?? 1), $break['cost']];
                }
            }

            $stock = $product['stock']['level'] ?? $product['inv'] ?? 0;
            $out[] = [
                'merchant'     => self::MERCHANT,
                'number'       => $sku,
                'maker'        => trim((string) ($product['brandName'] ?? $product['vendorName'] ?? '')),
                'maker_number' => trim((string) ($product['translatedManufacturerPartNumber'] ?? '')),
                'description'  => trim((string) ($product['displayName'] ?? '')),
                'stock'        => (int) $stock,
                'breaks'       => $breaks,
                'currency'     => $breaks === [] ? '' : self::currencyOf($store),
                // Lager 28.12. (cost price with tax): the Product Search API quotes without VAT.
                'net'          => true,
                'min'          => max(1, (int) ($product['translatedMinimumOrderQuality'] ?? 1)),
                'mult'         => max(1, (int) ($product['orderMultiple'] ?? 1)),
                'url'          => 'https://' . $store . '/search?st=' . rawurlencode($sku),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $answer */
    public static function errorText(array $answer): ?string
    {
        $fault = $answer['Fault'] ?? $answer['fault'] ?? null;

        if (is_array($fault)) {
            $reason = $fault['Reason']['Text'] ?? $fault['Reason'] ?? $fault['faultstring'] ?? $fault['Detail'] ?? 'Fault';

            return is_string($reason) ? $reason : (string) json_encode($reason);
        }

        foreach (['error', 'message'] as $key) {
            if (is_string($answer[$key] ?? null) && trim($answer[$key]) !== '') {
                return trim($answer[$key]);
            }
        }

        return null;
    }
}

<?php declare(strict_types=1);

namespace TaxApiFarnell\WordPress;

use TaxApiFarnell\Core\FarnellApiError;
use TaxApiFarnell\Core\FarnellSearch;

/**
 * The calls to element14 over WordPress HTTP. A search is kept for an hour per query, so the purchasing page does not ask
 * again on every reload (1000 calls a day).
 */
final class FarnellClient
{
    private const CACHE = 3600;

    public function __construct(private readonly StoredKey $key = new StoredKey())
    {
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see FarnellSearch::offers()}
     */
    public function search(string $query, int $quantity): array
    {
        $key    = $this->key->key() ?? throw FarnellApiError::noKey();
        $cache  = 'taxfarnell_s_' . md5(FarnellSearch::STORE . '|' . trim($query));
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            Throttle::before();
            $response = wp_remote_get(FarnellSearch::url($query, $key), ['timeout' => 15, 'headers' => ['Accept' => 'application/json']]);

            if (is_wp_error($response)) {
                throw FarnellApiError::unreachable($response->get_error_message());
            }

            $code   = (int) wp_remote_retrieve_response_code($response);
            $answer = json_decode((string) wp_remote_retrieve_body($response), true);

            if (! is_array($answer)) {
                throw $code === 403 || $code === 401 ? FarnellApiError::refused('HTTP ' . $code) : FarnellApiError::unreachable('HTTP ' . $code);
            }

            $offers = FarnellSearch::offers($answer, max(1, $quantity));
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return FarnellSearch::offers($answer, max(1, $quantity));
    }
}

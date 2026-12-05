<?php declare(strict_types=1);

namespace TaxApiFarnell\WordPress;

use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;
use TaxApiFarnell\Core\FarnellApiError;
use TaxApiFarnell\Core\FarnellSearch;

/**
 * The calls to element14 over the modeller's limited port (D-1713). A search is kept for an hour per query, so the
 * purchasing page does not ask again on every reload.
 */
final class FarnellClient
{
    private const CACHE = 3600;

    public function __construct(private readonly StoredKey $key = new StoredKey(), private readonly ?HttpTransport $transport = null)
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
            $response = ($this->transport ?? Transport::make())->send(new HttpRequest('GET', FarnellSearch::url($query, $key), ['Accept' => 'application/json']));
            $answer   = $response->json();

            if ($answer === []) {
                throw in_array($response->status, [401, 403], true) ? FarnellApiError::refused('HTTP ' . $response->status) : FarnellApiError::unreachable('HTTP ' . $response->status);
            }

            $offers = FarnellSearch::offers($answer, max(1, $quantity));
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return FarnellSearch::offers($answer, max(1, $quantity));
    }
}

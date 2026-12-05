<?php declare(strict_types=1);

namespace TaxApiFarnell\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiFarnell\Core\FarnellApiError;
use TaxApiFarnell\Core\FarnellSearch;

/**
 * The calls to element14 over the modeller's limited port (D-1713). A search is kept for an hour per query, so the
 * purchasing page does not ask again on every reload.
 */
final class FarnellClient
{
    private const CACHE = 3600;

    private readonly HttpTransport $transport;

    public function __construct(private readonly StoredSecrets $keys, ?HttpTransport $transport = null)
    {
        // D-1713: the supplier's limits on the modeller's port; no brake of the module's own.
        $this->transport = $transport ?? WpHttpTransport::limited(
            static fn (string $reason): \Throwable => FarnellApiError::unreachable($reason),
            CallLimit::perSecond('farnell', 2, 1000),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? FarnellApiError::dayUsed($limit->perDay) : FarnellApiError::busy(),
            timeout: 15,
        );
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see FarnellSearch::offers()}
     */
    public function search(string $query): array
    {
        $key    = ($this->keys->values()[0] ?? null) ?? throw FarnellApiError::noKey();
        $cache  = 'taxfarnell_s_' . md5(FarnellSearch::STORE . '|' . trim($query));
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            $response = $this->transport->send(new HttpRequest('GET', FarnellSearch::url($query, $key), ['Accept' => 'application/json']));
            $answer   = $response->json();

            if ($answer === []) {
                throw in_array($response->status, [401, 403], true) ? FarnellApiError::refused('HTTP ' . $response->status) : FarnellApiError::unreachable('HTTP ' . $response->status);
            }

            $offers = FarnellSearch::offers($answer);
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return FarnellSearch::offers($answer);
    }
}

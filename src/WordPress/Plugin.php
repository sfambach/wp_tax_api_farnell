<?php declare(strict_types=1);

namespace TaxApiFarnell\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiFarnell\Core\FarnellApiError;

/**
 * The boundary: a tab on the modeller's Configuration page with the API key and a test search, and the search as offers
 * for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6), beside those of the other
 * suppliers.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class Plugin
{
    public const VERSION = '0.0.2';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    public const MIN_MODELLER = '0.2.343';
    public const TAB     = 'farnell';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapifarnell', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-farnell.php')) . '/languages');

            // D-1501: the settings tab draws its fields with ListPage::field, which the modeller has from 0.2.174 on; D-1661: its
            // button is ListPage::button with `action`, from 0.2.304 on; D-1713 limits + StoredSecrets from 0.2.343.
            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod Farnell:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapifarnell'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 2);
            add_filter('taxmod_config_tabs', static fn (array $tabs): array => $tabs + [self::TAB => [
                'title'   => 'Farnell',
                'version' => self::VERSION,
                'guide'   => self::guide(...),
                'render'  => static fn (): string => self::render(),
                'save'    => static fn (array $post): bool => self::save($post),
            ]], 30);
        });
    }

    /**
     * Farnell's offers appended to those of other suppliers; without a key or on a refusal there are none, and the reason
     * goes along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query): array
    {
        $offers = is_array($offers) ? $offers : [];
        $key    = self::keys();

        if ($key->values() === null) {
            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...(new FarnellClient($key))->search($query)];
        } catch (FarnellApiError $e) {
            $offers['errors']['Farnell'] = self::message($e);
        }

        return $offers;
    }

    /** The key (never shown again once stored) and a test search, which writes nothing. */
    private static function render(): string
    {
        $key  = self::keys();
        $html = '<h3>' . esc_html__('API', 'taxapifarnell') . '</h3>';

        if ($key->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored key no longer opens — the salts in wp-config.php changed. Enter it again.', 'taxapifarnell') . '</p></div>';
        }

        $html .= $key->fromConstant()
            ? '<p>' . esc_html__('The key comes from TAXFARNELL_API_KEY in wp-config.php.', 'taxapifarnell') . '</p>'
            : '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="taxapifarnell_key">' . esc_html__('API key', 'taxapifarnell') . '</label></th><td>'
                . ListPage::field(InputKind::Secret, 'taxapifarnell_key', '', ['id' => 'taxapifarnell_key', 'size' => 40, 'placeholder' => $key->isStored() ? __('stored — leave empty to keep it', 'taxapifarnell') : ''])
                . '<p class="description">' . esc_html__('From partner.element14.com (free registration, Product Search API). It is stored encrypted.', 'taxapifarnell') . '</p>'
                . ($key->isStored() ? '<p><label>' . ListPage::field(InputKind::Flag, 'taxapifarnell_forget') . ' ' . esc_html__('Delete the stored key', 'taxapifarnell') . '</label></p>' : '')
                . '</td></tr></tbody></table>';

        $query = isset($_GET['taxapifarnell_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapifarnell_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapifarnell') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547' : $query, ['id' => 'taxapifarnell_test', 'placeholder' => 'BC547C · 1574381']) . ' '
            . ListPage::button(__('Search', 'taxapifarnell'), action: 'taxapifarnell-test') . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapifarnell-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-farnell.php'), [], self::VERSION, true);

        if ($query === '' || $key->values() === null) {
            return $html;
        }

        try {
            $offers = (new FarnellClient($key))->search($query);
        } catch (FarnellApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = '';

        foreach (array_slice($offers, 0, 5) as $offer) {
            $rows .= '<tr><td><a href="' . esc_url((string) $offer['url']) . '" target="_blank" rel="noopener">' . esc_html((string) $offer['number']) . '</a></td><td>'
                . esc_html($offer['maker'] . ' ' . $offer['maker_number']) . '</td><td>' . esc_html((string) $offer['description']) . '</td><td>'
                . esc_html((string) $offer['stock']) . '</td><td>' . esc_html(self::breaks($offer)) . '</td></tr>';
        }

        return $html . '<table class="widefat striped"><thead><tr><th>' . esc_html__('Farnell no.', 'taxapifarnell') . '</th><th>' . esc_html__('Maker', 'taxapifarnell') . '</th><th>'
            . esc_html__('Description', 'taxapifarnell') . '</th><th>' . esc_html__('In stock', 'taxapifarnell') . '</th><th>' . esc_html__('Price breaks', 'taxapifarnell') . '</th></tr></thead><tbody>'
            . ($rows === '' ? '<tr><td colspan="5">' . esc_html__('Nothing found.', 'taxapifarnell') . '</td></tr>' : $rows) . '</tbody></table>';
    }

    /**
     * The modeller has checked capability and nonce (D-945); the key is sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool
    {
        $key = self::keys();

        if ($key->fromConstant()) {
            return true;
        }

        if (! empty($post['taxapifarnell_forget'])) {
            $key->forget();

            return true;
        }

        // Stefan 16.12. «landet im Nirvana»: StoredSecrets::save takes a list; a bare string stopped admin-post with a TypeError.
        $key->save([is_string($post['taxapifarnell_key'] ?? null) ? trim(sanitize_text_field($post['taxapifarnell_key'])) : '']);

        return $key->values() !== null;
    }

    private static function message(FarnellApiError $e): string
    {
        return match ($e->reason) {
            'no_key'      => __('No Farnell API key stored.', 'taxapifarnell'),
            'empty_query' => __('Nothing to search for.', 'taxapifarnell'),
            /* translators: %s: the calls allowed per day */
            'busy'        => __('Too many calls just now; the supplier is left alone for a minute.', 'taxapifarnell'),
            'day_used'    => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapifarnell'), $e->detail),
            /* translators: %s: Farnell's message */
            'refused'     => sprintf(__('Farnell refused: %s', 'taxapifarnell'), $e->detail),
            /* translators: %s: the transport error */
            default       => sprintf(__('Farnell not reachable: %s', 'taxapifarnell'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('Register at partner.element14.com and request a key for the Product Search API (free).', 'taxapifarnell') . '</li><li>'
            . esc_html__('Enter the key under «API» and try the test search, with words or a Farnell order code.', 'taxapifarnell') . '</li></ol><p>'
            . esc_html__('The purchasing page of Taxmod Stock then shows Farnell offers of de.farnell.com per position, priced in euro. A search is kept for an hour.', 'taxapifarnell') . '</p>';
    }

    /** The connection's keys, sealed in the modeller's vault (D-951), a constant in wp-config.php first (D-944). */
    public static function keys(): StoredSecrets
    {
        return new StoredSecrets(
            new StoredSecret('taxmod_farnell_key', 'farnell', 'TAXFARNELL_API_KEY'),
        );
    }

    /**
     * The breaks as read, «from quantity: price» — which one applies the purchasing page decides for the quantity bought.
     *
     * @param array<string, mixed> $offer
     */
    private static function breaks(array $offer): string
    {
        $breaks = array_map(static fn (array $b): string => $b[0] . ': ' . $b[1], (array) ($offer['breaks'] ?? []));

        return $breaks === [] ? '—' : implode(' · ', $breaks) . ' ' . $offer['currency'];
    }
}

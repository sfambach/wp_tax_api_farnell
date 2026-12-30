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
    public const VERSION = '0.0.7';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    public const MIN_MODELLER = '0.2.413';
    public const TAB     = 'farnell';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapifarnell', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-farnell.php')) . '/languages');

            // D-1501: the settings tab draws its fields with ListPage::field, which the modeller has from 0.2.174 on; D-1661: its
            // button is ListPage::button with `action`, from 0.2.304 on; D-1713 limits + StoredSecrets from 0.2.343; ListPage::breaks from 0.2.413 (Prüftor: set to the modeller release that brings it).
            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod Farnell:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapifarnell'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 4);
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
     * Stefan 30.12. «habe als Shop nur TME ausgewiesen, dann sollte er auch nur TME suchen», for every shop: Taxmod Stock names the shops it asks
     * (fourth argument of `taxmod_supplier_offers`, the firms' names, e.g. «Farnell Germany»); none named asks every shop.
     *
     * @param list<mixed> $shops
     */
    public static function asked(array $shops, string $merchant): bool
    {
        // Prüftor 30.12.: the firms are named «Digi-Key Electronics», «Farnell (element14)», «TME Germany» — the firm's first
        // words, without spaces and signs, are the shop's name («Mousertronic» is not «Mouser»).
        $merchant = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($merchant));

        foreach ($shops as $shop) {
            $joined = '';

            foreach (preg_split('/[^a-z0-9]+/', mb_strtolower((string) $shop), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $joined .= $word;

                if ($merchant !== '' && $joined === $merchant) {
                    return true;
                }
            }
        }

        return $shops === [];
    }

    /**
     * Farnell's offers appended to those of other suppliers; without a key or on a refusal there are none, and the reason
     * goes along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query, mixed $quantity = 1, mixed $shops = []): array
    {
        $offers = is_array($offers) ? $offers : [];

        if (! self::asked(is_array($shops) ? $shops : [], \TaxApiFarnell\Core\FarnellSearch::MERCHANT)) {
            return $offers;
        }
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
            : ListPage::settings([
                ['label' => __('API key', 'taxapifarnell'), 'control' => ListPage::field(InputKind::Secret, 'taxapifarnell_key', '', ['id' => 'taxapifarnell_key', 'size' => 40, 'placeholder' => $key->isStored() ? __('stored — leave empty to keep it', 'taxapifarnell') : '']), 'for' => 'taxapifarnell_key', 'hint' => __('From partner.element14.com (free registration, Product Search API). It is stored encrypted.', 'taxapifarnell')],
                ...($key->isStored() ? [['label' => __('Delete the stored key', 'taxapifarnell'), 'control' => ListPage::field(InputKind::Flag, 'taxapifarnell_forget')]] : []),
            ]);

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

        $rows = [];

        foreach (array_slice($offers, 0, 5) as $offer) {
            $rows[] = [$offer['url'] === '' ? esc_html((string) $offer['number']) : \Taxmod\WordPress\Admin\Link::to((string) $offer['url'], (string) $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html((string) $offer['description']),
                esc_html((string) $offer['stock']), self::breaks($offer)];
        }

        // One table for every module's test search (D-1665): the shared grid, not a table of its own.
        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('Farnell no.', 'taxapifarnell')], [__('Maker', 'taxapifarnell')], [__('Description', 'taxapifarnell')],
            [__('In stock', 'taxapifarnell')], [__('Price breaks', 'taxapifarnell')]], $rows, __('Nothing found.', 'taxapifarnell'));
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
     * The breaks as read, one per line in the site's notation (the modeller's shared {@see ListPage::breaks()}) — which one
     * applies the purchasing page decides for the quantity bought.
     *
     * @param array<string, mixed> $offer
     */
    private static function breaks(array $offer): string
    {
        return ListPage::breaks((array) ($offer['breaks'] ?? []), (string) ($offer['currency'] ?? ''));
    }
}

<?php declare(strict_types=1);
/**
 * Stefan 16.12.2026 «Speichern, das API Key landet im Nirvana»: the settings save ended admin-post.php with a TypeError
 * (StoredSecrets::save takes a list). Against real WordPress: the tab's save stores a test key that StoredSecrets reads back,
 * an empty field keeps it, «forget» deletes it; whatever was stored before is put back.
 *
 *     php scripts/dev/secret-save-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller (MIN_MODELLER or later) and this module active (WP_ROOT overrides the path).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxApiFarnell\WordPress\Plugin;

const OPTION = 'taxmod_farnell_key';
const TEST   = 'secret-save-check-0000';

$bad = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

if (Plugin::keys()->fromConstant()) {
    echo "  SKIP TAXFARNELL_API_KEY is set in wp-config.php; the form saves nothing.\n";
    exit(0);
}

$before = get_option(OPTION, null);
$save   = new ReflectionMethod(Plugin::class, 'save');

try {
    $stored = false;

    try {
        $stored = $save->invoke(null, ['taxapifarnell_key' => ' ' . TEST . ' ']);
        $pruefe(true, 'save with a typed key ends without an error');
    } catch (Throwable $e) {
        $pruefe(false, 'save with a typed key ends without an error — ' . $e::class . ': ' . $e->getMessage());
    }

    $pruefe($stored === true, 'save answers true');
    $pruefe(is_string(get_option(OPTION)) && get_option(OPTION) !== TEST, 'the option holds the key sealed, not in clear');
    $pruefe(Plugin::keys()->values() === [TEST], 'StoredSecrets reads the trimmed key back');

    try {
        $save->invoke(null, ['taxapifarnell_key' => '']);
        $pruefe(Plugin::keys()->values() === [TEST], 'an empty field keeps the stored key');
    } catch (Throwable $e) {
        $pruefe(false, 'an empty field keeps the stored key — ' . $e::class . ': ' . $e->getMessage());
    }

    $save->invoke(null, ['taxapifarnell_forget' => '1']);
    $pruefe(get_option(OPTION, null) === null && Plugin::keys()->values() === null, '«Delete the stored key» deletes it');
} finally {
    $before === null ? delete_option(OPTION) : update_option(OPTION, $before, false);
}

$pruefe(get_option(OPTION, null) === $before, 'what was stored before is back');

echo $bad === 0 ? "\nAll green.\n" : "\n$bad failed.\n";
exit($bad === 0 ? 0 : 1);

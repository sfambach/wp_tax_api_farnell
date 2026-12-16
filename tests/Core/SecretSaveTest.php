<?php declare(strict_types=1);

namespace TaxApiFarnell\Tests\Core;

use PHPUnit\Framework\TestCase;

/**
 * Stefan 16.12.2026 «Speichern, das API Key landet im Nirvana»: StoredSecrets::save takes a list, and a bare string ended
 * admin-post.php with a TypeError. Every save of the plugin hands over a list.
 */
final class SecretSaveTest extends TestCase
{
    public function testEverySaveOfStoredSecretsGetsAList(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Plugin.php');

        self::assertSame(1, preg_match_all('/->save\(/', $source));
        self::assertSame(0, preg_match('/->save\((?!\[)/', $source));
    }
}

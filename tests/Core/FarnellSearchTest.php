<?php declare(strict_types=1);

namespace TaxApiFarnell\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiFarnell\Core\FarnellApiError;
use TaxApiFarnell\Core\FarnellSearch;

/** The fixture follows the JSON of element14's documentation (synthetic, cut to the fields the module reads). */
final class FarnellSearchTest extends TestCase
{
    public function testAnOrderCodeIsLookedUpExactlyAndAnythingElseByKeyword(): void
    {
        $exact = FarnellSearch::parameters('1574381', 'k');
        $words = FarnellSearch::parameters(' BC547C TO-92 ', 'k');

        self::assertSame('id:1574381', $exact['term']);
        self::assertArrayNotHasKey('resultsSettings.numberOfResults', $exact);
        self::assertSame(['any:BC547C TO-92', 'de.farnell.com', 10], [$words['term'], $words['storeInfo.id'], $words['resultsSettings.numberOfResults']]);
        self::assertStringContainsString('term=any%3ABC547C%20TO-92', FarnellSearch::url('BC547C TO-92', 'k'));

        $this->expectException(FarnellApiError::class);
        FarnellSearch::parameters(' ', 'k');
    }

    public function testTheAnswerBecomesOffersWithThePriceOfTheBreakTheQuantityReaches(): void
    {
        $answer = json_decode((string) file_get_contents(__DIR__ . '/fixtures/keyword-bc547c.json'), true);
        $offers = FarnellSearch::offers($answer);

        self::assertCount(2, $offers);
        self::assertSame(['Farnell', '1574381', 'ONSEMI', 'BC547CTA', 8312, [[1, 0.2], [10, 0.129], [100, 0.0626]], 'EUR'], [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['breaks'], $offers[0]['currency']]);
        // Lager 28.12.: the price comes without VAT, the comparison puts it on.
        self::assertTrue($offers[0]['net']);
        self::assertSame('https://de.farnell.com/search?st=1574381', $offers[0]['url']);
        self::assertSame([10, [[10, 0.0771]]], [$offers[1]['min'], $offers[1]['breaks']]);
    }

    public function testAnOrderCodeAnswerHasItsOwnName(): void
    {
        $answer = json_decode((string) file_get_contents(__DIR__ . '/fixtures/keyword-bc547c.json'), true);

        self::assertSame('1574381', FarnellSearch::offers(['premierFarnellPartNumberReturn' => $answer['keywordSearchReturn']])[0]['number']);
        self::assertSame([], FarnellSearch::offers(['keywordSearchReturn' => ['numberOfResults' => 0]]));
    }

    public function testAFaultIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: Invalid API key');
        FarnellSearch::offers(['Fault' => ['Code' => ['Value' => 'Receiver'], 'Reason' => ['Text' => 'Invalid API key']]]);
    }

    public function testTheCurrencyFollowsTheStore(): void
    {
        self::assertSame(['EUR', 'GBP', 'CHF', 'USD'], array_map(FarnellSearch::currencyOf(...), ['de.farnell.com', 'uk.farnell.com', 'ch.farnell.com', 'www.newark.com']));
    }
}

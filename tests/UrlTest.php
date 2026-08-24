<?php
/**
 * UrlTest.php - PHPUnit tests for Url
 *
 * Covers parse/compose and relative↔absolute conversion against a home URL.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Tools\Url;
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase {

    public function testSetHomeNormalizesBaseUrl() : void {
        $url = new Url('https://example.com:8080/app/');

        self::assertSame('https://example.com:8080/app/', (string) $url);
    }

    public function testJoinPathNormalizesSeparators() : void {
        self::assertSame('a/b/c/d/e', Url::joinPath('a\\b//c', 'd/e'));
        self::assertSame('only/one', Url::joinPath('only/one'));
    }

    public function testGenUrlBuildsFullAndRelativeUrls() : void {
        $url = new Url('https://example.com/app', true);

        $full = $url->genUrl('users/profile', ['id' => 123], 'section1', true);
        $relative = $url->genUrl('users/profile', ['id' => 123], 'section1', false);

        self::assertSame(
            'https://example.com/app/users/profile?id=123#section1',
            $full,
        );
        self::assertSame('users/profile?id=123#section1', $relative);
    }

    public function testRel2FullPrefixesHomeUrl() : void {
        $url = new Url('https://example.com/app');

        self::assertSame(
            'https://example.com/app/users/profile',
            $url->rel2full('users/profile'),
        );
    }

    public function testFull2RelStripsHomePrefix() : void {
        $url = new Url('https://example.com/app');

        self::assertSame(
            'users/profile?id=1#top',
            $url->full2rel('https://example.com/app/users/profile?id=1#top'),
        );
    }

    public function testFull2RelReturnsNullForForeignAndRelativeUrls() : void {
        $url = new Url('https://example.com/app');

        self::assertNull($url->full2rel('https://other.example/users/list'));
        self::assertNull($url->full2rel('users/list'));
    }

    public function testRel2FullReturnsNullForAbsoluteUrl() : void {
        $url = new Url('https://example.com/app');

        self::assertNull($url->rel2full('https://example.com/abs/path'));
        self::assertNull($url->rel2full('//cdn.example/assets/app.js'));
    }

    public function testRel2FullAndFull2RelAreInverseForSameOrigin() : void {
        $url = new Url('https://example.com/app');
        $relative = 'reports/summary?month=3';

        self::assertSame($relative, $url->full2rel($url->rel2full($relative)));
    }

    public function testComposeUrlBuildsExpectedUrl() : void {
        self::assertSame(
            'https://example.com/products?category=electronics&sort=price',
            Url::composeUrl('https', 'example.com', null, '/products', [
                'category' => 'electronics',
                'sort' => 'price',
            ]),
        );
    }

    public function testModifyUrlReplacesPathAndMergesQuery() : void {
        $sourceUrl = 'https://example.com/products?category=electronics&sort=price';
        $modifiedUrl = Url::modifyUrl($sourceUrl, [
            'path' => '/services',
            'query' => ['category' => 'software', 'filter' => 'new'],
        ]);

        self::assertStringContainsString('/services', $modifiedUrl);
        self::assertStringContainsString('category=software', $modifiedUrl);
        self::assertStringContainsString('filter=new', $modifiedUrl);
        self::assertStringContainsString('sort=price', $modifiedUrl);
    }

    public function testRel2FullReturnsNullWhenHomeIsNotSet() : void {
        $url = new Url();

        self::assertNull($url->rel2full('users/profile'));
        self::assertNull($url->rel2full(''));
    }

    public function testFull2RelReturnsNullWhenHomeIsNotSet() : void {
        $url = new Url();

        self::assertNull($url->full2rel('https://example.com/app/users/profile'));
    }
}

<?php

declare(strict_types=1);

namespace TestCases;

use InvalidArgumentException;
use Lsr\Core\CookieJar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CookieJarTest extends TestCase
{
    public function test_cookie_without_same_site_keeps_the_previous_header(): void {
        $jar = new CookieJar();
        $jar->set('plain', 'value', 1_700_000_000, '/app', 'example.com', true, true);

        self::assertSame(
            ['plain=value; expires=Tue, 14 Nov 2023 22:13:20 GMT; path=/app; domain=example.com; secure; httponly'],
            $jar->getHeaders(),
        );
    }

    public function test_defaults_send_only_name_value_and_path(): void {
        $jar = new CookieJar();
        $jar->set('plain', 'value');

        self::assertSame(['plain=value; path=/'], $jar->getHeaders());
    }

    #[DataProvider('sameSiteValues')]
    public function test_same_site_is_normalized_and_sent_after_the_other_attributes(
        string $given,
        string $expected,
    ): void {
        $jar = new CookieJar();
        $jar->set('rememberme', 'abc', 1_700_000_000, '/', '', true, true, $given);

        self::assertSame(
            ['rememberme=abc; expires=Tue, 14 Nov 2023 22:13:20 GMT; path=/; secure; httponly; samesite=' . $expected],
            $jar->getHeaders(),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sameSiteValues(): array {
        return [
            'lax'      => ['Lax', 'Lax'],
            'strict'   => ['strict', 'Strict'],
            'none'     => ['NONE', 'None'],
            'mixed lax' => ['lAx', 'Lax'],
        ];
    }

    public function test_same_site_works_by_named_argument_without_other_flags(): void {
        $jar = new CookieJar();
        $jar->set('lang', 'cs', sameSite: 'Lax');

        self::assertSame(['lang=cs; path=/; samesite=Lax'], $jar->getHeaders());
    }

    public function test_unknown_same_site_is_rejected_and_nothing_is_stored(): void {
        $jar = new CookieJar();

        try {
            $jar->set('rememberme', 'abc', sameSite: 'Sideways');
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $jar->getHeaders());
            self::assertNull($jar->get('rememberme'));
        }
    }

    public function test_same_site_none_requires_secure(): void {
        $jar = new CookieJar();

        $this->expectException(InvalidArgumentException::class);
        $jar->set('rememberme', 'abc', secure: false, sameSite: 'None');
    }

    public function test_setting_the_same_cookie_again_replaces_its_attributes(): void {
        $jar = new CookieJar();
        $jar->set('rememberme', 'old', sameSite: 'Strict');
        $jar->set('rememberme', 'new');

        self::assertSame(['rememberme=new; path=/'], $jar->getHeaders());
        self::assertSame('new', $jar->get('rememberme'));
    }
}

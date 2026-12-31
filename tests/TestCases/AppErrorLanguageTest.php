<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\App;
use Lsr\Core\Config;
use Lsr\Core\Requests\Exceptions\RouteNotFoundException;
use Lsr\Core\Routing\Exceptions\MethodNotAllowedException;
use Lsr\Core\Routing\Router;
use Lsr\Core\Translations;
use Lsr\Enums\RequestMethod;
use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriInterface;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * A long-running worker still has the language of the request before when a request matches no route. Its error page
 * has to be in the language of the request that asked.
 */
final class AppErrorLanguageTest extends TestCase
{
    protected function tearDown(): void {
        (new Router())->unregisterAll();
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, string}> Cookies, Accept-Language, language
     */
    public static function asked(): iterable {
        yield 'a language id' => [['lang' => 'en'], [], 'en_US'];
        yield 'a locale with an underscore' => [['lang' => 'en_US'], [], 'en_US'];
        yield 'a locale with a hyphen' => [['lang' => 'en-GB'], [], 'en_US'];
        yield 'a word that only starts like a language' => [['lang' => 'enfoo'], [], 'cs_CZ'];
        yield 'another language that starts like a supported one' => [['lang' => 'csb'], [], 'cs_CZ'];
        yield 'an unknown cookie, then the header' => [['lang' => 'csfoo'], ['en-US,en;q=0.9'], 'en_US'];
        yield 'an unsupported header language' => [[], ['enm'], 'cs_CZ'];
        yield 'the second language of the header' => [[], ['pl-PL, en-US'], 'en_US'];
    }

    /**
     * What a browser sends is not a language the application has just because it starts like one: the request is still
     * answered with what the routing found, in a supported language.
     *
     * @param array<string, string> $cookies
     * @param list<string> $header
     */
    #[DataProvider('asked')]
    public function test_only_a_supported_language_is_selected(array $cookies, array $header, string $language): void {
        $translations = $this->answerUnknownAddress($cookies, $header);

        self::assertSame($language, $translations->getLang());
        $translations->setLang('cs_CZ');
    }

    /**
     * @return iterable<string, array{RequestMethod, string, class-string<Throwable>}>
     */
    public static function unmatched(): iterable {
        yield 'an unknown address' => [RequestMethod::GET, 'missing', RouteNotFoundException::class];
        yield 'a method the address does not take' => [RequestMethod::DELETE, 'known', MethodNotAllowedException::class];
    }

    /**
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('unmatched')]
    public function test_an_unmatched_request_is_answered_in_its_own_language(
        RequestMethod $method,
        string        $path,
        string        $exception,
    ): void {
        $router = new Router();
        $router->unregisterAll();
        $router->get('/known', static fn () => null);

        $request = $this->createStub(RequestInterface::class);
        $request->method('getType')->willReturn($method);
        $request->method('getPath')->willReturn([$path]);
        $request->method('getUri')->willReturn($this->createStub(UriInterface::class));
        $request->method('getCookieParams')->willReturn(['lang' => 'en_US']);
        $request->method('getHeader')->willReturn([]);

        [$app, $translations] = $this->app($request);

        try {
            $app->run();
            self::fail('The request matches no route.');
        } catch (Throwable $e) {
            self::assertInstanceOf($exception, $e);
            self::assertSame('en_US', $translations->getLang());
        } finally {
            $translations->setLang('cs_CZ');
        }
    }

    /**
     * @param array<string, string> $cookies
     * @param list<string> $header
     */
    private function answerUnknownAddress(array $cookies, array $header): Translations {
        $router = new Router();
        $router->unregisterAll();

        $request = $this->createStub(RequestInterface::class);
        $request->method('getType')->willReturn(RequestMethod::GET);
        $request->method('getPath')->willReturn(['missing']);
        $request->method('getUri')->willReturn($this->createStub(UriInterface::class));
        $request->method('getCookieParams')->willReturn($cookies);
        $request->method('hasHeader')->willReturn($header !== []);
        $request->method('getHeader')->willReturn($header);

        [$app, $translations] = $this->app($request);
        try {
            $app->run();
            self::fail('The request matches no route.');
        } catch (RouteNotFoundException) {
        }

        return $translations;
    }

    /**
     * An application that answers with the request, in the language the request before left
     *
     * @return array{App, Translations}
     */
    private function app(RequestInterface $request): array {
        $translations = new Translations($this->createStub(Config::class), 'cs_CZ', ['cs_CZ', 'en_US']);
        $translations->setLang('cs_CZ');

        $app = (new ReflectionClass(App::class))->newInstanceWithoutConstructor();
        new ReflectionProperty(App::class, 'translations')->setValue($app, $translations);
        new ReflectionProperty(App::class, 'session')->setValue($app, $this->createStub(SessionInterface::class));
        $app->setRequest($request);

        return [$app, $translations];
    }
}

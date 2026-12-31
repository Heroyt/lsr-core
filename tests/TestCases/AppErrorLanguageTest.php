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

        $translations = new Translations($this->createStub(Config::class), 'cs_CZ', ['cs_CZ', 'en_US']);
        // What the request before left
        $translations->setLang('cs_CZ');

        $app = (new ReflectionClass(App::class))->newInstanceWithoutConstructor();
        new ReflectionProperty(App::class, 'translations')->setValue($app, $translations);
        new ReflectionProperty(App::class, 'session')->setValue($app, $this->createStub(SessionInterface::class));
        $app->setRequest($request);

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
}

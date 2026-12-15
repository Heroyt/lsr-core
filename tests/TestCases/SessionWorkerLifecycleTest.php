<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\App;
use Lsr\Core\FpmHandler;
use Lsr\Core\PreviousRequestState;
use Lsr\Core\Requests\Request;
use Lsr\Core\Session;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * One Session instance serves several requests, as in a long-lived (RoadRunner) worker.
 */
final class SessionWorkerLifecycleTest extends TestCase
{
    private string $directory;
    private ReflectionProperty $appInstance;
    private ?App $originalApp = null;
    private App $app;

    protected function setUp(): void {
        $this->directory = TMP_DIR . 'sessions-' . bin2hex(random_bytes(4));
        $this->appInstance = new ReflectionProperty(App::class, 'instance');
        $originalApp = $this->appInstance->isInitialized() ? $this->appInstance->getValue() : null;
        $this->originalApp = $originalApp instanceof App ? $originalApp : null;
        $this->app = new ReflectionClass(App::class)->newInstanceWithoutConstructor();
        $this->appInstance->setValue(null, $this->app);
    }

    protected function tearDown(): void {
        if ($this->originalApp !== null) {
            $this->appInstance->setValue(null, $this->originalApp);
        }
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function test_requests_that_do_not_read_the_session_keep_the_signed_in_user(): void {
        $session = new Session($this->directory);
        $sessionId = $this->signIn($session, 'alice');

        // A sessionless request (a health probe) reads the session without init() or close().
        $this->startRequest([]);
        $session->get('lang');

        // A request that never reads the session (a 404, a `?lang=` page, an API route).
        $this->startRequest(['SESSID' => $sessionId]);
        $session->init();
        $session->close();

        $this->startRequest(['SESSID' => $sessionId]);
        $session->init();
        self::assertSame('alice', $session->get('usr'));
        $session->close();
    }

    public function test_cleared_session_stays_empty_in_the_next_request(): void {
        $session = new Session($this->directory);
        $sessionId = $this->signIn($session, 'alice');

        $this->startRequest(['SESSID' => $sessionId]);
        $session->init();
        $session->clear();
        $session->close();

        $this->startRequest(['SESSID' => $sessionId]);
        $session->init();
        self::assertNull($session->get('usr'));
        $session->close();
    }

    public function test_redirect_state_reaches_only_the_next_request(): void {
        $session = new Session($this->directory);
        $sessionId = $this->signIn($session, 'alice');

        // A form submit redirects with a validation error.
        $this->startRequest(['SESSID' => $sessionId]);
        $session->init();
        $source = new Request(new ServerRequest('POST', '/submit'));
        $source->addPassError('validation error');
        $session->flash(PreviousRequestState::FLASH_KEY, PreviousRequestState::capture($source));
        $session->close();

        self::assertSame(['validation error'], $this->restoredErrors($session, $sessionId));
        self::assertSame([], $this->restoredErrors($session, $sessionId));
    }

    /**
     * @return string[]
     */
    private function restoredErrors(Session $session, string $sessionId): array {
        $this->startRequest(['SESSID' => $sessionId]);
        $session->init();
        $factory = $this->createStub(RequestFactoryInterface::class);
        $factory->method('getHttpRequest')->willReturn(new Request(new ServerRequest('GET', '/form')));
        $request = new FpmHandler($factory, $session)->createRequest();
        $session->close();
        return $request->getErrors();
    }

    private function signIn(Session $session, string $user): string {
        $this->startRequest([]);
        $session->init();
        $session->set('usr', $user);
        $sessionId = App::cookieJar()->get('SESSID');
        $session->close();
        self::assertNotNull($sessionId);
        return $sessionId;
    }

    /**
     * @param  array<string,string>  $cookies
     */
    private function startRequest(array $cookies): void {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getCookieParams')->willReturn($cookies);
        $this->app->setRequest($request);
    }
}

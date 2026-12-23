<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\Controllers\Controller;
use Lsr\Interfaces\RequestInterface;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

final class LazyRouteController extends Controller
{
    private ?string $remembered = null;

    public function __construct() {
        $this->params = ['constructed' => true];
    }

    public function init(RequestInterface $request): void {
    }

    public function show(): ResponseInterface {
        assert(is_array($this->params));
        $seen = implode(',', array_keys($this->params));
        $this->params['added'] = true;
        $remembered = $this->remembered ?? 'nothing';
        $this->remembered = 'something';

        return new Response(200, [], $seen . ';' . $remembered);
    }

    /**
     * @return array{list<string>, ?string}
     */
    public function state(): array {
        assert(is_array($this->params));

        return [array_keys($this->params), $this->remembered];
    }
}

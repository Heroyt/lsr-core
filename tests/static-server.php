<?php

declare(strict_types=1);

/**
 * App::run() up to the route lookup, used by TestCases\StaticFileTest: the router of the built-in web server, or a CLI
 * process standing for a long-running worker (path as the first argument), which prints the returned response.
 */

use Lsr\Core\App;
use Lsr\Core\Requests\Request;
use Nyholm\Psr7\ServerRequest;

define('ROOT', dirname(__DIR__) . '/');

require ROOT . 'vendor/autoload.php';

$path = PHP_SAPI === 'cli' ? $argv[1] : $_SERVER['REQUEST_URI'];

$app = (new \ReflectionClass(App::class))->newInstanceWithoutConstructor();
$app->setRequest(new Request(new ServerRequest('GET', 'http://localhost' . $path)));

try {
    $response = $app->run();
    echo $response->getStatusCode(), "\n";
    foreach ($response->getHeaders() as $name => $values) {
        echo $name, ': ', implode(', ', $values), "\n";
    }
    echo "\n", $response->getBody();
} catch (\Throwable) {
    // There are no routes here: the request was not answered with a file
    echo 'ROUTED';
}

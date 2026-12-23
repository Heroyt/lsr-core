<?php

declare(strict_types=1);

namespace Lsr\Core;

use Lsr\Caching\Cache;
use Lsr\Core\Attributes\MapRequest;
use Lsr\Core\Http\Lifecycle\RequestOperation;
use Lsr\Core\Http\Lifecycle\RequestOperationLifecycleHookInterface;
use Lsr\Core\Http\Lifecycle\RequestOperationLifecycleScopeInterface;
use Lsr\Core\Requests\Request;
use Lsr\Core\Requests\Validation\RequestValidationMapper;
use Lsr\Core\Routing\Dispatcher;
use Lsr\Core\Routing\Exceptions\ModelNotFoundException as RouteModelNotFoundException;
use Lsr\Core\Routing\Route;
use Lsr\Enums\RequestMethod;
use Lsr\Helpers\Tools\Strings;
use Lsr\Interfaces\ControllerInterface;
use Lsr\Interfaces\RequestInterface;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\Exceptions\ValidationException;
use Lsr\Orm\Model;
use Lsr\Serializer\Mapper;
use Nette\Caching\Cache as CacheParent;
use Nette\DI\MissingServiceException;
use Psr\Http\Message\RequestInterface as PsrRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionAttribute;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use Throwable;

class RouteHandler implements RequestHandlerInterface
{
    protected Route $route;

    /** @var list<MiddlewareInterface> */
    private array $routeMiddleware = [];
    private int $routeMiddlewareIndex = 0;
    private ?RequestOperationLifecycleHookInterface $requestOperationLifecycleHook = null;

    public function __construct(
        protected readonly Cache  $cache,
        protected readonly Mapper $mapper,
    ) {
    }

    public function setRequestOperationLifecycleHook(RequestOperationLifecycleHookInterface $hook): static {
        $this->requestOperationLifecycleHook = $hook;
        return $this;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface {
        assert(isset($this->route) && $request instanceof Request);

        $middleware = $this->routeMiddleware[$this->routeMiddlewareIndex] ?? null;

        // No more middleware to process, call the handler
        if ($middleware === null) {

            // Route configuration and cached definitions can contain unvalidated array values.
            /** @var array<array-key, mixed>|callable $handler */
            $handler = $this->route->getHandler();

            if (is_array($handler)) {
                if (
                    ! (is_object($handler[0]) || (is_string($handler[0]) && class_exists($handler[0])))
                    || ! is_string($handler[1])
                ) {
                    throw new RuntimeException(
                        sprintf(
                            "Invalid route handler in %s. Expected [class, method] or [object, method], got %s.",
                            $this->route->getReadable(),
                            print_r($handler, true),
                        ),
                    );
                }

                [$class, $func] = $handler;
                assert( ! empty($func));

                /** @var object $controller */
                $controller = is_object($class) ? $class : $this->resolveService($class, 'controller');

                // A long-running worker keeps one instance of each service. Each request runs on its own copy of the
                // controller, which starts as it was constructed and injected.
                if ($controller instanceof ControllerInterface) {
                    $controller = clone $controller;
                }

                // Controller-wide middleware
                if (isset($controller->middleware) && is_array($controller->middleware) && count(
                    $controller->middleware,
                ) > 0) {
                    // Create a dispatcher
                    $dispatcher = new Dispatcher(
                        /** @phpstan-ignore argument.type */
                        array_merge(
                            $controller->middleware,
                            [
                                function (RequestInterface $request) use ($controller, $func): ResponseInterface {
                                    return $this->handleControllerRequest($controller, $request, $func);
                                },
                            ],
                        ),
                    );
                    $scope = $this->beginRequestOperation(
                        RequestOperation::Middleware,
                        ['lsr.middleware.scope' => 'controller'],
                    );
                    $failure = null;
                    try {
                        return $dispatcher->handle($request);
                    } catch (Throwable $exception) {
                        $failure = $exception;
                        throw $exception;
                    } finally {
                        $this->completeRequestOperation($scope, $failure);
                    }
                }

                return $this->handleControllerRequest($controller, $request, $func);
            }

            $scope = $this->beginRequestOperation(
                RequestOperation::ControllerAction,
                ['lsr.controller.handler' => $this->handlerToString($handler)],
            );
            $failure = null;
            try {
                /** @var ResponseInterface $response */
                $response = $handler($request);
                return $this->withCookies($response);
            } catch (Throwable $exception) {
                $failure = $exception;
                throw $exception;
            } finally {
                $this->completeRequestOperation($scope, $failure);
            }
        }

        $this->routeMiddlewareIndex++;

        // Process route-wide middleware
        $scope = $this->beginRequestOperation(
            RequestOperation::Middleware,
            [
                'lsr.middleware.scope' => 'route',
                'lsr.middleware.class' => $middleware::class,
            ],
        );
        $failure = null;
        try {
            return $middleware->process($request, $this);
        } catch (Throwable $exception) {
            $failure = $exception;
            throw $exception;
        } finally {
            $this->completeRequestOperation($scope, $failure);
        }
    }

    protected function withCookies(ResponseInterface $response): ResponseInterface {
        $cookieHeaders = App::cookieJar()->getHeaders();
        if ( ! empty($cookieHeaders)) {
            return $response->withAddedHeader('Set-Cookie', $cookieHeaders);
        }
        return $response;
    }

    /**
     * @param  object  $controller
     * @param  RequestInterface  $request
     * @param  non-empty-string  $func
     * @return ResponseInterface
     * @throws Throwable
     */
    protected function handleControllerRequest(
        object           $controller,
        RequestInterface $request,
        string           $func,
    ): ResponseInterface {
        $controllerAttributes = [
            'lsr.controller.class' => $controller::class,
            'lsr.controller.action' => $func,
        ];

        if (method_exists($controller, 'init')) {
            $scope = $this->beginRequestOperation(
                RequestOperation::ControllerInitialization,
                $controllerAttributes,
            );
            $failure = null;
            try {
                $controller->init($request);
            } catch (Throwable $exception) {
                $failure = $exception;
                throw $exception;
            } finally {
                $this->completeRequestOperation($scope, $failure);
            }
        }

        $scope = $this->beginRequestOperation(
            RequestOperation::ActionArgumentResolution,
            $controllerAttributes,
        );
        $failure = null;
        try {
            $args = $this->getHandlerArgs($request);
        } catch (Throwable $exception) {
            $failure = $exception;
            throw $exception;
        } finally {
            $this->completeRequestOperation($scope, $failure);
        }

        $scope = $this->beginRequestOperation(RequestOperation::ControllerAction, $controllerAttributes);
        $failure = null;
        try {
            /** @var ResponseInterface $response */
            $response = $controller->$func(...$args);
            return $this->withCookies($response);
        } catch (Throwable $exception) {
            $failure = $exception;
            throw $exception;
        } finally {
            $this->completeRequestOperation($scope, $failure);
        }
    }

    /**
     * @param  RequestInterface  $request
     *
     * @return array<string, mixed>
     * @throws ValidationException
     * @throws Throwable
     */
    private function getHandlerArgs(RequestInterface $request): array {
        $domain = $this->route->getDomain();
        /** @var array<string,array{optional:bool,type:string|class-string|array<string|class-string>,nullable:bool,mapRequest:bool,union:bool,unionHasModel:bool}> $args */
        $args = $this->cache->load(
            'route.' . ($domain === null ? '' : 'host[' . $domain . '].') . $this->route->getMethod()->value . '.' . $this->route->getReadable() . '.args',
            function () {
                /** @var array{0:class-string|object,1:string}|callable $handler */
                $handler = $this->route->getHandler();
                if (is_array($handler)) {
                    /** @var array{0:class-string|object,1:string} $handler */
                    $reflection = new ReflectionMethod($handler[0], $handler[1]);
                } else {
                    $reflection = new ReflectionFunction($handler); // @phpstan-ignore argument.type
                }
                $arguments = $reflection->getParameters();
                $args = [];
                foreach ($arguments as $argument) {
                    $name = $argument->getName();
                    $optional = $argument->isOptional();

                    /** @var ReflectionType|ReflectionUnionType|null $type */
                    $type = $argument->getType();

                    if ($type instanceof ReflectionNamedType) {
                        $args[$name] = [
                            'optional'      => $optional,
                            'union'         => false,
                            'unionHasModel' => false,
                            'type'          => $type->getName(),
                            'nullable'      => $type->allowsNull(),
                            'mapRequest'    => ! empty(
                                $argument->getAttributes(
                                    MapRequest::class,
                                    ReflectionAttribute::IS_INSTANCEOF,
                                )
                            ),
                        ];
                    } elseif ($type instanceof ReflectionUnionType) {
                        $subTypes = [];
                        $hasModel = false;
                        foreach ($type->getTypes() as $subtype) {
                            if (
                                ! $subtype instanceof ReflectionNamedType
                                || (
                                    ! ($model = is_subclass_of($subtype->getName(), Model::class))
                              && ! $subtype->isBuiltin()
                                )
                            ) {
                                throw new RuntimeException(
                                    sprintf(
                                        "Unsupported route handler method union type in %s(%s). Only built-in types, RequestInterface and Model classes are supported. On type: %s.",
                                        $this->handlerToString($this->route->getHandler()),
                                        $name,
                                        $subtype instanceof ReflectionIntersectionType ?
                                    implode(
                                        '&',
                                        array_map(
                                            static fn (ReflectionNamedType $type) => $type->getName(),
                                            $subtype->getTypes(),
                                        ),
                                    )
                                    : $subtype->getName(),
                                    ),
                                );
                            }
                            if ($model) {
                                $hasModel = true;
                            }
                            $subTypes[] = $subtype->getName();
                        }
                        $args[$name] = [
                            'optional'      => $optional,
                            'union'         => true,
                            'unionHasModel' => $hasModel,
                            'type'          => $subTypes,
                            'nullable'      => $type->allowsNull(),
                            'mapRequest'    => ! empty(
                                $argument->getAttributes(
                                    MapRequest::class,
                                    ReflectionAttribute::IS_INSTANCEOF,
                                )
                            ),
                        ];
                    } else {
                        throw new RuntimeException(
                            sprintf(
                                "Unsupported route handler method type in %s(%s). Only built-in types, RequestInterface and Model classes are supported.",
                                $this->handlerToString($this->route->getHandler()),
                                $name,
                            ),
                        );
                    }
                }
                return $args;
            },
            [
                CacheParent::Expire => '1 days',
                CacheParent::Tags   => ['routes', 'core'],
            ],
        );

        $requestMapper = new RequestValidationMapper($this->mapper);
        if ( ! ($request instanceof Request)) {
            $request = new Request($request);
        }
        $requestMapper->setRequest($request);

        $argsValues = [];
        foreach ($args as $name => $type) {
            if ($type['union']) {
                assert(is_array($type['type']));
                $value = $request->getParam($name);

                // Handle null value
                if ($value === null) {
                    if ( ! $type['nullable'] || ! $type['optional']) {
                        throw new RuntimeException(
                            sprintf(
                                "Cannot instantiate union type for route. No value for parameter %s in %s(%s).",
                                $name,
                                $this->handlerToString($this->route->getHandler()),
                                $name,
                            ),
                        );
                    }
                    $argsValues[$name] = null;
                    continue;
                }

                // Handle model value
                if ($type['unionHasModel']) {
                    /** @var class-string<Model>|false|null $modelType */
                    $modelType = array_find($type['type'], static fn ($type) => is_subclass_of($type, Model::class));
                    if (is_string($modelType)) {
                        // Found model type
                        $id = $this->findID($name, $request);
                        if ( ! empty($id)) {
                            try {
                                $model = $modelType::get((int) $id);
                                $argsValues[$name] = $model;
                                continue;
                            } catch (ModelNotFoundException) {
                                // Fall through to handle other types
                            }
                        }
                    }
                }

                // Handle float value
                if (
                    is_numeric($value)
                    && (in_array('float', $type['type'], true) || in_array('double', $type['type'], true))
                ) {
                    $argsValues[$name] = (float) $value;
                    continue;
                }

                // Handle int value
                if (
                    is_numeric($value)
                    && (in_array('int', $type['type'], true) || in_array('integer', $type['type'], true))
                ) {
                    $argsValues[$name] = (int) $value;
                    continue;
                }

                // Handle boolean value
                if (
                    (is_numeric($value) || in_array(strtolower($value), ['true', 'false'], true))
                    && (in_array('bool', $type['type'], true) || in_array('boolean', $type['type'], true))
                ) {
                    $argsValues[$name] = is_numeric($value) ? ((int) $value) > 0 : strtolower($value) === 'true';
                    continue;
                }

                // Handle string value
                if (in_array('string', $type['type'], true)) {
                    $argsValues[$name] = (string) $value;
                    continue;
                }

                // Invalid value
                throw new RuntimeException(
                    sprintf(
                        "Unsupported route handler method type in %s(%s \$%s). Only built-in types, RequestInterface and Model classes are supported.",
                        $this->handlerToString($this->route->getHandler()),
                        implode('|', $type['type']),
                        $name,
                    ),
                );
            }

            assert(is_string($type['type']));
            if (is_a($type['type'], PsrRequestInterface::class, true) && is_a($request, $type['type'])) {
                $argsValues[$name] = $request;
                continue;
            }

            // Handle objects
            if (class_exists($type['type'])) {
                // Check for model
                if (is_subclass_of($type['type'], Model::class)) {
                    // Find ID
                    $id = $this->findID($name, $request);
                    if (empty($id)) {
                        if ($type['optional']) {
                            continue;
                        }
                        $paramName = Strings::toCamelCase($name . '_id');
                        throw new RuntimeException(
                            sprintf(
                                "Cannot instantiate Model for route. No ID route parameter. %s - argument: %s \$%s. Expecting parameter \"id\" or \"%s\".",
                                $this->route->getReadable(),
                                $type['type'],
                                $name,
                                $paramName,
                            ),
                        );
                    }

                    try {
                        $model = $type['type']::get((int) $id);
                    } catch (ModelNotFoundException $e) {
                        if ( ! $type['nullable']) {
                            throw new RouteModelNotFoundException(
                                sprintf(
                                    "Cannot instantiate Model for route. Model not found. %s - argument: %s \$%s.",
                                    $this->route->getReadable(),
                                    $type['type'],
                                    $name,
                                ),
                                previous: $e,
                            );
                        }
                        $model = null;
                    }
                    $argsValues[$name] = $model;
                    continue;
                }

                // Check for request mapping
                if ($type['mapRequest']) {
                    $argsValues[$name] = $request->getType() === RequestMethod::GET ?
                      $requestMapper->mapQueryToObject($type['type']) :
                      $requestMapper->mapBodyToObject($type['type']);
                    continue;
                }

                // Try to get class from DI
                try {
                    $class = $this->resolveService($type['type'], 'argument');
                } catch (MissingServiceException $e) {
                    if ( ! $type['nullable']) {
                        throw $e;
                    }
                    $class = null;
                }
                $argsValues[$name] = $class;
                continue;
            }

            // Basic types
            $argsValues[$name] = match ($type['type']) {
                'string'          => (string) $request->getParam($name),
                'integer', 'int'  => (int) $request->getParam($name),
                'double', 'float' => (float) $request->getParam($name),
                'boolean', 'bool' => (bool) $request->getParam($name),
                default           => throw new RuntimeException(
                    sprintf(
                        "Unsupported route handler method type in %s(%s \$%s). Only built-in types, RequestInterface and Model classes are supported.",
                        $this->handlerToString($this->route->getHandler()),
                        $type['type'],
                        $name,
                    ),
                ),
            };
        }

        return $argsValues;
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private function resolveService(string $type, string $kind): object {
        $scope = $this->beginRequestOperation(
            RequestOperation::DependencyResolution,
            [
                'lsr.di.service' => $type,
                'lsr.di.kind' => $kind,
            ],
        );
        $failure = null;

        try {
            /** @var T $service */
            $service = App::getContainer()->getByType($type);
            return $service;
        } catch (Throwable $exception) {
            $failure = $exception;
            throw $exception;
        } finally {
            $this->completeRequestOperation($scope, $failure);
        }
    }

    /**
     * @param array<non-empty-string, bool|int|float|string|list<bool|int|float|string>|null> $attributes
     */
    private function beginRequestOperation(
        RequestOperation $operation,
        array $attributes = [],
    ): ?RequestOperationLifecycleScopeInterface {
        try {
            return $this->requestOperationLifecycleHook?->begin($operation, $attributes);
        } catch (Throwable) {
            return null;
        }
    }

    private function completeRequestOperation(
        ?RequestOperationLifecycleScopeInterface $scope,
        ?Throwable $exception = null,
    ): void {
        try {
            $scope?->complete(exception: $exception);
        } catch (Throwable) {
            // Lifecycle hooks must never affect request handling.
        }
    }

    /**
     * @param  array{0:class-string|object, 1:string}|callable  $handler
     * @return string
     */
    private function handlerToString(array | callable $handler): string {
        if (is_array($handler)) {
            /** @var array{0:class-string|object,1:string} $handler */
            $class = is_object($handler[0]) ? $handler[0]::class : $handler[0];
            return $class . '::' . $handler[1];
        }
        if (is_string($handler)) {
            return $handler;
        }
        return 'callable';
    }

    /**
     * @return non-empty-string|int|null
     */
    private function findID(string $name, RequestInterface $request): int | string | null {
        $paramName = Strings::toCamelCase($name . '_id');
        /** @var numeric-string|null $id */
        $id = $request->getParam($paramName);
        if (empty($id)) {
            $id = $request->getParam(strtolower($paramName));
        }
        if (empty($id)) {
            $id = $request->getParam(strtolower($name));
        }
        if (empty($id)) {
            $id = $request->getParam('id');
        }
        if (is_numeric($id)) {
            return (int) $id;
        }
        if (empty($id)) {
            return null;
        }
        return $id;
    }

    public function setRoute(Route $route): RouteHandler {
        $this->route = $route;
        $this->routeMiddleware = $route->getMiddleware();
        $this->routeMiddlewareIndex = 0;
        return $this;
    }
}

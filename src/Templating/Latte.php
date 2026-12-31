<?php

declare(strict_types=1);

namespace Lsr\Core\Templating;

use Closure;
use Latte\Engine;
use Latte\Loader;
use Latte\Loaders\StringLoader;
use Latte\Sandbox\SecurityPolicy;
use Lsr\Core\Controllers\TemplateParameters;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\Interfaces\TemplateParametersInterface;
use Lsr\Interfaces\ViewFactoryInterface;

readonly class Latte implements ViewFactoryInterface
{
    public function __construct(
        private Engine $engine,
    ) {
        $sandbox = SecurityPolicy::createSafePolicy();
        $sandbox->allowTags(['svgIcon', 'link', 'getUrl', 'lang']);
        /** @phpstan-ignore argument.type */
        $sandbox->allowFilters($sandbox::All);
        $sandbox->allowFunctions(['sprintf', 'lang']);

        $this->engine->setPolicy($sandbox);
    }

    /**
     * Renders a view from a latte template
     *
     * @param  string  $template  Template name
     * @param  array<string, mixed>|TemplateParameters  $params  Template parameters
     *
     * @throws TemplateDoesNotExistException
     */
    public function view(string $template, array|TemplateParametersInterface $params = []): void {
        $this->engine->render($this->getTemplate($template), $params);
    }

    /**
     * Get latte template file path by template name
     *
     * @param  string  $name  Template file name
     *
     * @return string
     *
     * @throws TemplateDoesNotExistException
     *
     * @version 0.1
     * @since   0.1
     */
    public function getTemplate(string $name): string {
        if ( ! file_exists(TEMPLATE_DIR . $name . '.latte')) {
            throw new TemplateDoesNotExistException('Cannot find latte template file (' . $name . ')');
        }
        return TEMPLATE_DIR . $name . '.latte';
    }

    /**
     * Renders a view from a latte template
     *
     * @param  string  $template  Template name
     * @param  array<string, mixed>|TemplateParameters  $params  Template parameters
     *
     * @return string Can be empty if $return is false
     * @throws TemplateDoesNotExistException
     */
    public function viewToString(string $template, array|TemplateParametersInterface $params = []): string {
        return $this->engine->renderToString($this->getTemplate($template), $params);
    }

    /**
     * Render template in sandbox mode
     *
     * @param  string  $template
     * @param  array<string,mixed>|TemplateParameters  $params
     *
     * @return void
     * @throws TemplateDoesNotExistException
     */
    public function sandbox(string $template, array|TemplateParameters $params): void {
        $this->inSandbox(function () use ($template, $params): void {
            $this->engine->render($this->getTemplate($template), $params);
        });
    }

    /**
     * Render template in sandbox mode.
     *
     * @param  string  $template
     * @param  array<string,mixed>|TemplateParameters  $params
     *
     * @return string
     * @throws TemplateDoesNotExistException
     */
    public function sandboxToString(string $template, array|TemplateParameters $params): string {
        return $this->inSandbox(
            fn (): string => $this->engine->renderToString($this->getTemplate($template), $params),
        );
    }

    /**
     * Render template from string in sandbox mode.
     *
     * @param  string  $latte
     * @param  array<string,mixed>|TemplateParameters  $params
     *
     * @return void
     */
    public function sandboxFromString(string $latte, array|TemplateParameters $params): void {
        $this->inSandbox(function () use ($latte, $params): void {
            $this->engine->render($latte, $params);
        }, new StringLoader());
    }

    /**
     * Render template from string in sandbox mode.
     *
     * @param  string  $latte
     * @param  array<string, mixed>|TemplateParameters  $params
     *
     * @return string
     */
    public function sandboxFromStringToString(string $latte, array|TemplateParameters $params): string {
        return $this->inSandbox(
            fn (): string => $this->engine->renderToString($latte, $params),
            new StringLoader(),
        );
    }

    /**
     * @param  string|null  $locale
     * @return $this
     */
    public function setLocale(?string $locale): static {
        $this->engine->setLocale($locale);
        return $this;
    }

    /**
     * Renders with the engine in sandbox mode, and with another loader if one is given, then puts both back the way they
     * were. The engine serves every later render of the process, and this one may throw or run inside another.
     *
     * @template T
     *
     * @param  Closure(): T  $render
     *
     * @return T
     */
    private function inSandbox(Closure $render, ?Loader $loader = null): mixed {
        $previousLoader = $this->engine->getLoader();
        // The policy is effective only in sandbox mode, which the engine does not tell otherwise
        $wasSandboxed = $this->engine->getPolicy(true) !== null;

        $this->engine->setSandboxMode();
        if ($loader !== null) {
            $this->engine->setLoader($loader);
        }
        try {
            return $render();
        } finally {
            $this->engine->setLoader($previousLoader);
            $this->engine->setSandboxMode($wasSandboxed);
        }
    }

}

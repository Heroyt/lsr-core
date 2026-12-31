<?php

declare(strict_types=1);

namespace TestCases;

use Closure;
use Latte\CompileException;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use Latte\Loaders\StringLoader;
use Lsr\Core\Templating\Latte;
use Lsr\Exceptions\TemplateDoesNotExistException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The engine is one for the life of a worker: a sandboxed render hands it on the way it got it, also when it fails.
 */
class LatteSandboxTest extends TestCase
{
    private const string NAME = 'latte-sandbox-test';

    private static bool $madeTemplateDir = false;

    private Engine $engine;
    private Latte $latte;
    private FileLoader $loader;

    public static function setUpBeforeClass(): void {
        self::$madeTemplateDir = ! is_dir(TEMPLATE_DIR) && mkdir(TEMPLATE_DIR);
        file_put_contents(TEMPLATE_DIR . self::NAME . '.latte', 'page {=1|boom}');
    }

    public static function tearDownAfterClass(): void {
        unlink(TEMPLATE_DIR . self::NAME . '.latte');
        if (self::$madeTemplateDir) {
            rmdir(TEMPLATE_DIR);
        }
    }

    protected function setUp(): void {
        $this->loader = new FileLoader();
        $this->engine = new Engine();
        $this->engine->setLoader($this->loader);
        $this->engine->addFilter('boom', static fn () => throw new RuntimeException('The template failed'));
        $this->latte = new Latte($this->engine);
    }

    /**
     * @return iterable<string, array{Closure(Latte): mixed, class-string<Throwable>}>
     */
    public static function failures(): iterable {
        $template = '{=1|boom}';
        yield 'a string, printed' => [
            static fn (Latte $latte) => $latte->sandboxFromString($template, []),
            RuntimeException::class,
        ];
        yield 'a string' => [
            static fn (Latte $latte) => $latte->sandboxFromStringToString($template, []),
            RuntimeException::class,
        ];
        yield 'a string that does not compile' => [
            static fn (Latte $latte) => $latte->sandboxFromStringToString('{if true}', []),
            CompileException::class,
        ];
        yield 'a file, printed' => [
            static fn (Latte $latte) => $latte->sandbox(self::NAME, []),
            RuntimeException::class,
        ];
        yield 'a file' => [
            static fn (Latte $latte) => $latte->sandboxToString(self::NAME, []),
            RuntimeException::class,
        ];
        yield 'a missing file, printed' => [
            static fn (Latte $latte) => $latte->sandbox('missing', []),
            TemplateDoesNotExistException::class,
        ];
        yield 'a missing file' => [
            static fn (Latte $latte) => $latte->sandboxToString('missing', []),
            TemplateDoesNotExistException::class,
        ];
    }

    /**
     * @param Closure(Latte): mixed $render
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('failures')]
    public function test_a_failed_render_leaves_the_engine_as_it_was(Closure $render, string $exception): void {
        ob_start();
        try {
            $render($this->latte);
            self::fail('The render did not fail.');
        } catch (RuntimeException | CompileException | TemplateDoesNotExistException $e) {
            self::assertInstanceOf($exception, $e);
        } finally {
            ob_end_clean();
        }

        self::assertSame($this->loader, $this->engine->getLoader());
        self::assertNull($this->engine->getPolicy(true), 'The engine stayed in sandbox mode.');
    }

    public function test_a_render_keeps_the_loader_the_engine_had(): void {
        self::assertSame('2', $this->latte->sandboxFromStringToString('{=1+1}', []));

        self::assertSame($this->loader, $this->engine->getLoader());
        self::assertNull($this->engine->getPolicy(true));
    }

    public function test_a_render_inside_a_render_hands_the_outer_one_its_setting_back(): void {
        $seen = [];
        $this->engine->addFilter(
            'inner',
            fn () => $this->latte->sandboxFromStringToString('inner', []),
        );
        $this->engine->addFilter('seen', function () use (&$seen): string {
            $seen = [$this->engine->getLoader()::class, $this->engine->getPolicy(true) !== null];
            return '';
        });

        $out = $this->latte->sandboxFromStringToString('{=1|inner} {=1|seen}outer', []);

        self::assertSame('inner outer', $out);
        self::assertSame([StringLoader::class, true], $seen);
        self::assertSame($this->loader, $this->engine->getLoader());
        self::assertNull($this->engine->getPolicy(true));
    }
}

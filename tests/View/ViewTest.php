<?php

declare(strict_types=1);

namespace Lyxvo\Tests\View;

use Lyxvo\Tests\TestCase;
use Lyxvo\View\Html;
use Lyxvo\View\View;
use Lyxvo\View\ViewException;

final class ViewTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyxvo-view-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/views/layouts', 0o777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** @param array<string, string> $files */
    private function view(array $files): View
    {
        foreach ($files as $name => $src) {
            $path = $this->dir . '/views/' . $name . '.lyxvo';
            @mkdir(dirname($path), 0o777, true);
            file_put_contents($path, $src);
        }
        return new View($this->dir . '/views', $this->dir . '/cache');
    }

    public function testEscapesOutput(): void
    {
        $v = $this->view(['t' => '<p>{{ $x }}</p>{# hidden #}']);
        self::assertSame('<p>&lt;script&gt;&quot;&#039;</p>', $v->render('t', ['x' => '<script>"\'']));
    }

    public function testRawAndHtml(): void
    {
        $v = $this->view(['t' => '{{ raw($a) }}|{{ $b }}']);
        self::assertSame('<b>a</b>|<i>b</i>', $v->render('t', ['a' => '<b>a</b>', 'b' => new Html('<i>b</i>')]));
    }

    public function testIfAndFor(): void
    {
        $v = $this->view(['t' => '{% if $n > 1 %}many{% elseif $n === 1 %}one{% else %}none{% endif %}:'
            . '{% for $items as $i %}[{{ $i }}]{% empty %}empty{% endfor %}']);
        self::assertSame('many:[a][b]', $v->render('t', ['n' => 2, 'items' => ['a', 'b']]));
        self::assertSame('none:empty', $v->render('t', ['n' => 0, 'items' => []]));
    }

    public function testNestedForWithEmpty(): void
    {
        $v = $this->view(['t' => '{% for $rows as $r %}({% for $r as $c %}{{ $c }}{% empty %}-{% endfor %}){% empty %}none{% endfor %}']);
        self::assertSame('(12)(-)', $v->render('t', ['rows' => [[1, 2], []]]));
    }

    public function testLayoutsAndBlocks(): void
    {
        $v = $this->view([
            'layouts/base' => '<title>{% block title %}Default{% endblock %}</title>{% block body %}{% endblock %}',
            'layouts/app' => "{% layout 'layouts/base' %}{% block body %}<main>{% block content %}{% endblock %}</main>{% endblock %}",
            'page' => "{% layout 'layouts/app' %}ignored{% block content %}Hi {{ \$name }}{% endblock %}",
            'titled' => "{% layout 'layouts/base' %}{% block title %}T{% endblock %}",
        ]);
        self::assertSame('<title>Default</title><main>Hi Ann</main>', $v->render('page', ['name' => 'Ann']));
        self::assertSame('<title>T</title>', $v->render('titled'));
    }

    public function testIncludeAndShare(): void
    {
        $v = $this->view([
            'card' => '{{ $site }}:{{ $item }}',
            't' => "{% for \$items as \$it %}{% include 'card', ['item' => \$it] %};{% endfor %}",
        ]);
        $v->share('site', 'L');
        self::assertSame('L:1;L:2;', $v->render('t', ['items' => [1, 2]]));
    }

    public function testResponse(): void
    {
        $r = $this->view(['t' => 'ok'])->response('t', status: 201);
        self::assertSame(201, $r->status);
        self::assertSame('ok', $r->body);
    }

    public function testRecompilesChangedTemplate(): void
    {
        $v = $this->view(['t' => 'one']);
        self::assertSame('one', $v->render('t'));
        file_put_contents($this->dir . '/views/t.lyxvo', 'two');
        touch($this->dir . '/views/t.lyxvo', time() + 5);
        self::assertSame('two', $v->render('t'));
        self::assertSame(1, $v->clearCache());
    }

    /** @return iterable<string, array{string}> */
    public static function badTemplates(): iterable
    {
        yield 'unknown tag' => ['{% loop %}'];
        yield 'unclosed if' => ['{% if true %}x'];
        yield 'stray endif' => ['{% endif %}'];
        yield 'mismatched' => ['{% if true %}{% endfor %}'];
        yield 'else outside if' => ['{% else %}'];
        yield 'bad for' => ['{% for $x %}{% endfor %}'];
        yield 'bad block name' => ['{% block a b %}{% endblock %}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTemplates')]
    public function testRejectsBadTemplates(string $src): void
    {
        $this->expectException(ViewException::class);
        $this->view(['t' => $src])->render('t');
    }

    public function testRejectsBadNamesAndVariables(): void
    {
        $v = $this->view(['t' => 'x']);
        foreach (['../t', 't.php', '/t', ''] as $name) {
            try {
                $v->render($name);
                self::fail("accepted view name {$name}");
            } catch (ViewException) {
            }
        }
        $this->expectException(ViewException::class);
        $v->render('t', ['__view' => 1]);
    }

    public function testMissingViewAndLayoutLoop(): void
    {
        $v = $this->view(['a' => "{% layout 'a' %}"]);
        self::assertFalse($v->exists('nope'));
        $this->expectException(ViewException::class);
        $v->render('a');
    }

    public function testCannotPrintArrays(): void
    {
        $this->expectException(ViewException::class);
        $this->view(['t' => '{{ $a }}'])->render('t', ['a' => []]);
    }

    public function testOutputBufferRestoredOnError(): void
    {
        $level = ob_get_level();
        try {
            $this->view(['t' => "{% block x %}{{ \$a }}{% endblock %}"])->render('t', ['a' => []]);
        } catch (ViewException) {
        }
        self::assertSame($level, ob_get_level());
    }

    public function testSkeletonHomePage(): void
    {
        $app = self::app(['view.cache' => $this->dir . '/skeleton-cache']);
        $r = self::call($app, 'GET', '/');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('<title>Lyxvo is running</title>', $r->body);
        self::assertStringContainsString('<a href="/health">Health check</a>', $r->body);
    }
}

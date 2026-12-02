<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TheliaLibrary\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use TheliaLibrary\EventListeners\StatelessVideoRouteListener;

final class StatelessVideoRouteListenerTest extends TestCase
{
    #[Test]
    #[DataProvider('paths')]
    public function itDeclaresStatelessTheVideoRouteOnly(string $path, bool $expected): void
    {
        $request = Request::create($path);

        (new StatelessVideoRouteListener())->declareStateless($this->event($request, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame($expected, $request->attributes->getBoolean('_stateless'));
    }

    #[Test]
    public function itLeavesASubRequestAlone(): void
    {
        $request = Request::create('/video-library/1.mp4');

        (new StatelessVideoRouteListener())->declareStateless($this->event($request, HttpKernelInterface::SUB_REQUEST));

        self::assertFalse($request->attributes->has('_stateless'));
    }

    #[Test]
    public function itRunsBeforeTheCoreStartsTheSession(): void
    {
        // KernelListener::warmupSession() runs at PHP_INT_MAX - 2.
        $attributes = (new \ReflectionMethod(StatelessVideoRouteListener::class, 'declareStateless'))
            ->getAttributes(AsEventListener::class);

        self::assertCount(1, $attributes);
        self::assertGreaterThan(\PHP_INT_MAX - 2, $attributes[0]->newInstance()->priority);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function paths(): iterable
    {
        yield 'a video' => ['/video-library/146.mp4', true];
        yield 'a video asked with a query string' => ['/video-library/146.mp4?v=2', true];
        yield 'an image rendering' => ['/image-library/7/full/max/0/default.jpg', false];
        yield 'a page whose name starts like the route' => ['/video-library-notes', false];
        yield 'the home page' => ['/', false];
    }

    private function event(Request $request, int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}

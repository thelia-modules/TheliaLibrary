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

namespace TheliaLibrary\EventListeners;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `stateless: true` on a route comes too late in Thelia: the listeners of the core that
 * start the session (priority PHP_INT_MAX - 2, then 128) run before the router has set
 * `_stateless` on the request, and a started session turns the answer private with a
 * `PHPSESSID` cookie. A video is the same file for every visitor and needs no session:
 * it is declared stateless before the core looks.
 */
final class StatelessVideoRouteListener
{
    public const PREFIX = '/video-library/';

    #[AsEventListener(event: KernelEvents::REQUEST, priority: \PHP_INT_MAX - 1)]
    public function declareStateless(RequestEvent $event): void
    {
        if ($event->isMainRequest() && str_starts_with($event->getRequest()->getPathInfo(), self::PREFIX)) {
            $event->getRequest()->attributes->set('_stateless', true);
        }
    }
}

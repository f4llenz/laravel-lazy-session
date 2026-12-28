<?php

namespace F4llen\LazySession\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes the place of `StartSession` on a route that reads the session but must never save it.
 *
 * It does not extend `StartSession`, because `withoutMiddleware(StartSession::class)` also
 * removes subclasses.
 */
class ReadOnlySession
{
    public function __construct(
        protected SessionManager $manager,
        protected Container $container,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $startSession = new class($this->manager, fn () => $this->container->make(CacheFactory::class)) extends StartSession
        {
            protected function saveSession($request): void {}

            /**
             * A late response must not replace the cookies of a session that was regenerated meanwhile.
             */
            protected function addCookieToResponse(Response $response, Session $session): void
            {
                $config = $this->manager->getSessionConfig();

                $response->headers->removeCookie('XSRF-TOKEN', $config['path'], $config['domain']);
            }
        };

        return $startSession->handle($request, $next);
    }
}

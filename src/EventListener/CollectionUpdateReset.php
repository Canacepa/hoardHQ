<?php

namespace App\EventListener;

use App\Entity\User;
use App\Service\CollectionUpdateChecker;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Cache\CacheInterface;

/** A new login forgets the last check's result, so the overview runs it again. */
#[AsEventListener]
final class CollectionUpdateReset
{
    public function __construct(private CacheInterface $cache)
    {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User) {
            $this->cache->delete(CollectionUpdateChecker::resultKey($user));
        }
    }
}

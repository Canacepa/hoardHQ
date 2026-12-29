<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\CollectionsRepository;
use App\Repository\CollectionItemRepository;
use App\Service\CollectionUpdateChecker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class OverviewController extends AbstractController
{
    #[Route('/overview', name: 'app_overview')]
    #[IsGranted('ROLE_USER')]
    public function index(CollectionsRepository $collections, CollectionItemRepository $entries): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $mine = $collections->findBy(['owner' => $user], ['updatedAt' => 'DESC', 'id' => 'DESC'], 6);

        return $this->render('overview/index.html.twig', [
            'user' => $user,
            'recentCollections' => array_slice($mine, 0, 5),
            'recentEntries' => $entries->latestOwnedBy($user, 5),
            'fromFollowing' => $collections->latestPublicOf($user->getFollowing(), 5),
        ]);
    }

    /** Loaded by the overview in a Turbo frame, so the provider calls never hold up a page. Runs once per login. */
    #[Route('/overview/updates', name: 'app_overview_updates', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function updates(Request $request, CollectionUpdateChecker $checker, CacheInterface $cache, CollectionsRepository $collections, CollectionItemRepository $entries): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $request->getSession()->save(); // release the session lock: the check is slow and other pages must not wait for it

        set_time_limit(90); // a long book series alone can take 20 seconds

        $result = $cache->get(CollectionUpdateChecker::resultKey($user), function (ItemInterface $item) use ($checker, $user) {
            $result = $checker->check($user);
            $item->expiresAfter($result['complete'] ? 86400 : 60);

            return $result;
        });

        // the result is cached: leave out what was added since, and collections that are gone or no longer shared with them
        $result['releases'] = array_values(array_filter($result['releases'], static function (array $release) use ($collections, $entries, $user) {
            $collection = $collections->find($release['collectionId']);

            return $collection?->canBeEditedBy($user) && !\in_array($release['externalId'], $entries->externalIds($collection, $release['source']), true);
        }));

        return $this->render('overview/_updates.html.twig', $result);
    }
}

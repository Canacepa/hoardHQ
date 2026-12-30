<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Entity\Collections;
use App\Entity\User;
use App\Repository\CategoriesRepository;
use App\Repository\CollectionsRepository;
use App\Service\CollectionGrouper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use App\Repository\UserRepository;
use App\Entity\CollectionInvitation;
use App\Service\CollectionUpdateChecker;
use App\Service\HardcoverProvider;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Cache\CacheInterface;

final class UserController extends AbstractController
{
    #[Route('/user/{slug}', name: 'user_profile')]
    #[IsGranted('ROLE_USER')]
    public function index(string $slug, UserRepository $userRepository, CategoriesRepository $categoriesRepository, CollectionsRepository $collectionsRepository): Response
    {
        $user = $userRepository->findOneBy(['username' => $slug]) ?? throw $this->createNotFoundException();

        // One entry per active category: how many of the user's own collections use it, and the items those hold.
        $stats = [];
        foreach ($categoriesRepository->findBy(['active' => true], ['name' => 'ASC']) as $category) {
            $stats[$category->getId()] = ['category' => $category, 'collections' => 0, 'items' => 0];
        }
        // Other people only see the public collections.
        $viewer = $this->getUser();
        $isSelf = $user === $viewer;
        $owned = array_values(array_filter(
            $user->getCollectionsOwned()->toArray(),
            fn (Collections $c) => $isSelf || $c->isPublic(),
        ));
        // your own profile also lists what is shared with you
        $shared = $isSelf ? [...$user->getCollectionsContributor(), ...$user->getCollectionsViewer()] : [];
        $collectionsRepository->preload([...$owned, ...$shared]);
        foreach ($owned as $collection) {
            $category = $collection->getCategory();
            if ($category && isset($stats[$category->getId()])) {
                $stats[$category->getId()]['collections']++;
                $stats[$category->getId()]['items'] += $collection->getEntryCount();
            }
        }

        return $this->render('user/index.html.twig', [
            'user' => $user,
            'owned' => $owned,
            'isSelf' => $isSelf,
            'isFollowing' => $viewer instanceof User && $viewer->getFollowing()->contains($user),
            'categoryStats' => array_values($stats),
            'bookLanguages' => HardcoverProvider::LANGUAGES,
        ]);
    }

    #[Route('/user/{slug}/collections/{type}', name: 'user_collections', requirements: ['type' => 'owned|contributions|followed'])]
    #[IsGranted('ROLE_USER')]
    public function collections(string $slug, string $type, Request $request, UserRepository $userRepository, CollectionGrouper $grouper, CollectionsRepository $collectionsRepository): Response
    {
        $user = $userRepository->findOneBy(['username' => $slug]) ?? throw $this->createNotFoundException();
        $isSelf = $user === $this->getUser();

        [$title, $all] = match ($type) {
            'owned' => ['Collections', $user->getCollectionsOwned()],
            'contributions' => ['Contributions', $user->getCollectionsContributor()],
            'followed' => ['Followed collections', $user->getCollectionsFollowed()],
        };
        // Other people only see the public ones. A followed collection that went private is hidden from its follower too.
        $collections = array_filter($all->toArray(), fn (Collections $c) => ($isSelf && $type !== 'followed') || $c->isPublic());
        $collectionsRepository->preload($collections);
        $categories = $grouper->categories($collections);
        $category = array_values(array_filter((array) ($request->query->all()['category'] ?? []), 'is_string'));
        $collections = $grouper->filter($collections, $category);
        $q = trim($request->query->getString('q'));
        if ($q !== '') {
            $collections = array_values(array_filter($collections, static fn (Collections $c) => false !== mb_stripos($c->getName() . ' ' . $c->getDescription() . ' ' . $c->getOwner()->getUsername(), $q)));
        }
        $sort = $grouper->sortFrom($request->query->getString('sort')); // recently updated unless asked otherwise
        $collections = $grouper->sort($collections, $sort);

        return $this->render('user/collections.html.twig', [
            'q' => $q,
            'sort' => $sort,
            'sorts' => CollectionGrouper::SORTS,
            'user' => $user,
            'isSelf' => $isSelf,
            'title' => $title,
            'type' => $type,
            'collections' => $collections,
            'categories' => $categories,
            'category' => $category,
            'view' => $grouper->viewFrom($request->query->getString('view'), 'list'),
        ] + $grouper->group($collections));
    }

    /**
     * Deletes the logged-in user for good: their collections (with covers, shares and invitations), the invitations sent
     * to their address, and the account. Follows and shares go with it in the database; catalogue items stay, as do the
     * items they added to other people's collections.
     */
    #[Route('/account/delete', name: 'app_account_delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function deleteAccount(Request $request, UserPasswordHasherInterface $hasher, EntityManagerInterface $em, Security $security, CacheInterface $cache, #[Target('account_deletion')] RateLimiterFactoryInterface $accountDeletionLimiter): Response
    {
        if (!$this->isCsrfTokenValid('delete-account', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $user */
        $user = $this->getUser();
        $allowed = $accountDeletionLimiter->create((string) $user->getId())->consume()->isAccepted();
        if (!$allowed || !$hasher->isPasswordValid($user, $request->getPayload()->getString('password'))) {
            $this->addFlash('error', $allowed ? 'Your account was not deleted: that password is wrong.' : 'Too many tries. Try again in an hour.');

            return $this->redirectToRoute('user_profile', ['slug' => $user->getUserIdentifier()]);
        }

        $cache->delete(CollectionUpdateChecker::resultKey($user)); // before the removal, which clears the id
        // through the ORM, so that CollectionCoverCleanup deletes the pictures; one flush, so it is all or nothing
        foreach ($em->getRepository(Collections::class)->findBy(['owner' => $user]) as $collection) {
            $em->remove($collection);
        }
        foreach ($em->getRepository(CollectionInvitation::class)->findBy(['email' => $user->getEmail()]) as $invitation) {
            $em->remove($invitation);
        }
        $em->remove($user);
        $em->flush();

        $security->logout(false);
        $this->addFlash('success', 'Your account and your collections have been deleted.'); // after logout, which clears the session

        return $this->redirectToRoute('app_login');
    }

    #[Route('/account/language', name: 'app_account_language', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function setBookLanguage(Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('book-language', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $language = $request->getPayload()->getString('language');
        if (!isset(HardcoverProvider::LANGUAGES[$language])) {
            throw new BadRequestHttpException();
        }
        /** @var User $user */
        $user = $this->getUser();
        $user->setBookLanguage($language);
        $em->flush();
        $this->addFlash('success', 'Book series will now be offered in ' . HardcoverProvider::LANGUAGES[$language] . ' first.');

        return $this->redirectToRoute('user_profile', ['slug' => $user->getUserIdentifier()]);
    }

    #[Route('/user/{slug}/follow', name: 'user_follow', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function follow(string $slug, Request $request, UserRepository $userRepository, EntityManagerInterface $em): Response
    {
        return $this->toggleFollow($slug, $request, $userRepository, $em, true);
    }

    #[Route('/user/{slug}/unfollow', name: 'user_unfollow', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function unfollow(string $slug, Request $request, UserRepository $userRepository, EntityManagerInterface $em): Response
    {
        return $this->toggleFollow($slug, $request, $userRepository, $em, false);
    }

    private function toggleFollow(string $slug, Request $request, UserRepository $userRepository, EntityManagerInterface $em, bool $follow): Response
    {
        $target = $userRepository->findOneBy(['username' => $slug]) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('follow-user-' . $target->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $me */
        $me = $this->getUser();
        if ($follow && $me === $target) {
            throw $this->createNotFoundException();
        }
        $follow ? $me->follow($target) : $me->unfollow($target);
        $em->flush();

        // Go back to the page the button was on (same-site paths only), else to the profile.
        $back = $request->getPayload()->getString('_back');
        if (str_starts_with($back, '/') && !str_starts_with($back, '//') && !str_contains($back, '\\')) {
            return $this->redirect($back);
        }

        return $this->redirectToRoute('user_profile', ['slug' => $target->getUserIdentifier()]);
    }
}

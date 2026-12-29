<?php

namespace App\Controller;

use App\Entity\Categories;
use App\Entity\Collections;
use App\Entity\CollectionItem;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Form\CollectionsFormType;
use App\Repository\CategoriesRepository;
use App\Repository\CollectionItemRepository;
use App\Service\CollectionBulkEditor;
use App\Service\CollectionCover;
use App\Service\CollectionGrouper;
use App\Service\EntrySorter;
use App\Service\BggProvider;
use App\Service\GoogleBooksProvider;
use App\Service\IgdbProvider;
use App\Service\ItemImporter;
use App\Service\TmdbProvider;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use App\Repository\CollectionsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpFoundation\Request;

final class CollectionsController extends AbstractController
{
    private const ITEMS_PER_PAGE = 60;
    private const BROWSE_PER_PAGE = 24;

    /** Most ids one import takes; above the longest series offered with checkboxes. More is refused, never cut short. */
    private const MAX_IMPORT = 500;

    /** A big import or a long series outlasts PHP's usual 30 seconds. */
    private const SLOW_REQUEST_SECONDS = 120;

    #[Route('/collections', name: 'app_collections')]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request, CollectionGrouper $grouper): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $all = $user->getCollectionsOwned()->toArray();
        $category = array_values(array_filter((array) ($request->query->all()['category'] ?? []), 'is_string'));
        $collections = $grouper->filter($all, $category);
        $q = trim($request->query->getString('q'));
        if ($q !== '') {
            $collections = array_values(array_filter($collections, static fn (Collections $c) => false !== mb_stripos($c->getName() . ' ' . $c->getDescription(), $q)));
        }
        $sort = $grouper->sortFrom($request->query->getString('sort'));
        $collections = $grouper->sort($collections, $sort);

        return $this->render('collections/index.html.twig', [
            'q' => $q,
            'sort' => $sort,
            'sorts' => CollectionGrouper::SORTS,
            'collections' => $collections,
            'categories' => $grouper->categories($all),
            'category' => $category,
            'view' => $grouper->viewFrom($request->query->getString('view'), 'list'),
        ] + $grouper->group($collections));
    }

    #[Route('/browse', name: 'app_browse')]
    #[IsGranted('ROLE_USER')]
    public function browse(Request $request, CollectionsRepository $repository): Response
    {
        $q = trim($request->query->getString('q'));
        // the joins are what the cards show: without them each card asks for its own
        $search = $repository->createQueryBuilder('c')
            ->addSelect('o', 'cat', 'cover', 'coverItem')
            ->join('c.owner', 'o')
            ->leftJoin('c.category', 'cat')
            ->leftJoin('c.coverEntry', 'cover')
            ->leftJoin('cover.item', 'coverItem')
            ->andWhere('c.public = true')
            ->andWhere('c.owner != :me')
            ->setParameter('me', $this->getUser())
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC');
        if ($q !== '') {
            // Match the name, description or owner; escape LIKE wildcards typed by the user.
            $search->andWhere("(c.name LIKE :q ESCAPE '!' OR c.description LIKE :q ESCAPE '!' OR o.username LIKE :q ESCAPE '!')")
                ->setParameter('q', '%' . preg_replace('/[!%_]/', '!$0', $q) . '%');
        }
        $found = new Paginator($search, fetchJoinCollection: false);
        $total = \count($found);
        [$page, $pages] = $this->page($request, $total, self::BROWSE_PER_PAGE);
        $found->getQuery()->setFirstResult(($page - 1) * self::BROWSE_PER_PAGE)->setMaxResults(self::BROWSE_PER_PAGE);
        $view = ['collections' => iterator_to_array($found), 'total' => $total, 'page' => $page, 'pages' => $pages, 'popular' => [], 'q' => $q];
        if ($q !== '' || $page > 1) {
            // Popular belongs to the front page of Browse only.
            return $this->render('collections/browse.html.twig', $view);
        }

        // Most followed first, then most recently updated.
        $popular = $repository->createQueryBuilder('c')
            ->leftJoin('c.followers', 'f')
            ->andWhere('c.public = true')
            ->andWhere('c.owner != :me')
            ->setParameter('me', $this->getUser())
            ->groupBy('c.id')
            ->orderBy('COUNT(f.id)', 'DESC')
            ->addOrderBy('c.updatedAt', 'DESC')
            ->setMaxResults(5)
            ->getQuery()
            ->getResult();

        return $this->render('collections/browse.html.twig', ['popular' => $popular] + $view);
    }

    #[Route('/collections/category/{slug}', name: 'app_collections_category')]
    #[IsGranted('ROLE_USER')]
    public function category(string $slug, CategoriesRepository $categoriesRepository): Response
    {
        $category = array_find($categoriesRepository->findBy(['active' => true]), fn (Categories $c) => $c->getSlug() === $slug)
            ?? throw $this->createNotFoundException();

        /** @var User $user */
        $user = $this->getUser();
        $collections = $this->latestFirst(array_filter(
            $user->getCollectionsOwned()->toArray(),
            fn (Collections $c) => $c->getCategory() === $category,
        ));

        return $this->render('collections/category.html.twig', [
            'category' => $category,
            'collections' => $collections,
        ]);
    }

    #[Route('/collections/{id}', name: 'app_collections_show', requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_USER')]
    public function show(Collections $collection, Request $request, EntrySorter $sorter): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $canView = $collection->isPublic()
            || $collection->getOwner() === $user
            || $collection->getContributors()->contains($user)
            || $collection->getViewers()->contains($user);
        if (!$canView) {
            throw $this->createAccessDeniedException();
        }

        $q = trim($request->query->getString('q'));
        $entries = $collection->getEntries()->toArray();
        if ($q !== '') {
            $entries = array_values(array_filter($entries, static fn (CollectionItem $e) => false !== mb_stripos($e->getItem()->getName(), $q)));
        }
        $sort = $sorter->sortFrom($request->query->getString('sort'), $collection);
        // shortcut: every entry is still loaded to search and sort it, only one page is drawn; move both into SQL when
        // collections reach thousands of items
        [$page, $pages] = $this->page($request, \count($entries), self::ITEMS_PER_PAGE);

        return $this->render('collections/show.html.twig', [
            'q' => $q,
            'sort' => $sort,
            'sorts' => $sorter->optionsFor($collection),
            'entries' => \array_slice($sorter->sort($entries, $sort), ($page - 1) * self::ITEMS_PER_PAGE, self::ITEMS_PER_PAGE),
            'matches' => \count($entries),
            'page' => $page,
            'pages' => $pages,
            'collection' => $collection,
            'isOwner' => $collection->getOwner() === $user,
            'canEdit' => $this->canEdit($collection, $user),
            'isFollowing' => $collection->getFollowers()->contains($user),
        ]);
    }

    #[Route('/collections/new', name: 'app_collections_new')]
    #[IsGranted('ROLE_USER')]
    public function newCollection(Request $request, EntityManagerInterface $em, CollectionCover $cover): Response
    {
        $collection = new Collections();
        $collection->setOwner($this->getUser());

        $form = $this->createForm(CollectionsFormType::class, $collection, ['can_publish' => $this->isEmailConfirmed()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $cover->apply($collection, $form->get('cover')->getData(), $form->get('coverUpload')->getData());
            $em->persist($collection);
            $em->flush();

            return $this->redirectToRoute('app_collections_show', ['id' => $collection->getId()]);
        }

        return $this->render('collections/new.html.twig', [
            'form' => $form,
        ]);
    }

    /** The only way to add items: they come from an external API, never from user input. */
    #[Route('/collections/{id}/items/import', name: 'app_items_import', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function importItem(Collections $collection, Request $request, TmdbProvider $tmdb, IgdbProvider $igdb, BggProvider $bgg, GoogleBooksProvider $books, ItemImporter $importer, CollectionItemRepository $entries): Response
    {
        if (!$this->canEdit($collection, $this->getUser())) {
            throw $this->createAccessDeniedException();
        }
        if (!$collection->isImportable()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isEmailConfirmed()) {
            $this->addFlash('error', 'Confirm your email address to add items.');

            return $this->redirectToRoute('app_collections_show', ['id' => $collection->getId()]);
        }
        // Video Games come from IGDB, Board Games from BGG, books and manga from Google Books, movies and TV from TMDB.
        $api = match ($collection->getImportType()) {
            'game' => $igdb,
            'boardgame' => $bgg,
            'book', 'comic' => $books,
            default => $tmdb,
        };

        $q = trim($request->query->getString('q'));
        $results = [];
        $series = [];
        $error = null;
        try {
            if ($request->isMethod('POST')) {
                if (!$this->isCsrfTokenValid('import' . $collection->getId(), $request->getPayload()->getString('_token'))) {
                    throw $this->createAccessDeniedException();
                }
                // Re-fetch by id: the catalog is shared, so nothing but the ids is taken from the request.
                $ids = array_filter($request->getPayload()->all('externalId'), 'is_string');
                if ($ids === [] || \count($ids) > self::MAX_IMPORT) {
                    $this->addFlash('import_error', $ids === [] ? 'Tick at least one item first.' : 'Nothing was added: tick at most ' . self::MAX_IMPORT . ' items at a time.');

                    return $this->redirectToRoute('app_items_import', ['id' => $collection->getId()] + ($q !== '' ? ['q' => $q] : []));
                }
                $this->releaseSession($request);
                set_time_limit(self::SLOW_REQUEST_SECONDS);
                $found = $api->fetchMany($ids, $collection->getImportType()) ?: throw $this->createNotFoundException();
                $importer->add($collection, $api::SOURCE, $found);

                return $this->redirectToRoute('app_collections_show', ['id' => $collection->getId()]);
            }
            if ($q !== '') {
                $this->releaseSession($request);
                $owned = array_flip($entries->externalIds($collection, $api::SOURCE));
                $results = array_values(array_filter($api->search($q, $collection->getImportType()), static fn (array $r) => !isset($owned[$r['externalId']])));
                // volumes that belong to a series are offered as the whole series too
                // (manga by volume number in the titles, novels from Hardcover's list of series)
                $series = $api !== $books ? [] : ($collection->getImportType() === 'book' ? $books->novelSeriesIn($q) : $books->seriesIn($results));
            }
        } catch (HttpClientException $e) {
            $error = match ($api) {
                $igdb => 'IGDB could not be reached. Check that IGDB_CLIENT_ID and IGDB_CLIENT_SECRET are set, or try again later.',
                $bgg => 'BoardGameGeek could not be reached. Check that BGG_API_TOKEN is set, or try again later.',
                $books => 'Google Books could not be reached, or today\'s limit of book lookups is used up. Try again later.',
                default => 'TMDB could not be reached. Check that TMDB_API_TOKEN is set, or try again later.',
            };
        }

        return $this->render('items/import.html.twig', ['collection' => $collection, 'q' => $q, 'results' => $results, 'series' => $series, 'error' => $error], new Response(status: $error !== null && $request->isMethod('POST') ? 422 : 200));
    }

    /**
     * The body of a book series' modal on the import page, a Turbo frame loaded the first time the modal opens: the volumes
     * Google Books has for the series that the collection doesn't hold yet, each addable, and an "Add full series" button.
     */
    #[Route('/collections/{id}/items/import/series/{key}', name: 'app_items_series', requirements: ['id' => '\d+', 'key' => '[A-Za-z0-9_-]{1,300}'], methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function showSeries(Collections $collection, string $key, Request $request, GoogleBooksProvider $books, CollectionItemRepository $entries): Response
    {
        if (!$this->canEdit($collection, $this->getUser()) || !$this->isEmailConfirmed()) {
            throw $this->createAccessDeniedException();
        }
        if (!\in_array($collection->getImportType(), ['book', 'comic'], true)) {
            throw $this->createNotFoundException();
        }

        $series = ['volumes' => [], 'missing' => [], 'complete' => true];
        $error = null;
        try {
            $this->releaseSession($request);
            set_time_limit(self::SLOW_REQUEST_SECONDS);
            $series = $books->seriesVolumes($key);
        } catch (HttpClientException) {
            $error = 'The volumes could not be loaded. Try again later.';
        }
        $owned = array_flip($entries->externalIds($collection, GoogleBooksProvider::SOURCE));
        $available = array_values(array_filter($series['volumes'], static fn (array $v) => !isset($owned[$v['externalId']])));

        return $this->render('items/_series.html.twig', [
            'key' => $key,
            'volumes' => $available,
            'total' => \count($series['volumes']),
            'missing' => $series['missing'],
            'complete' => $series['complete'],
            'error' => $error,
        ]);
    }

    /** Marks an entry as wanna-watch / watched, or clears it (empty status). Only movie and TV collections have it. */
    #[Route('/collections/{id}/items/{entry}/status', name: 'app_items_status', requirements: ['id' => '\d+', 'entry' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function setItemStatus(Collections $collection, int $entry, Request $request, EntityManagerInterface $em, CollectionItemRepository $entries): Response
    {
        $item = $this->entryToUpdate($collection, $entry, $request, $entries);

        $status = $request->getPayload()->getString('status');
        if ($status !== '' && !isset($collection->getStatusOptions()[$status])) {
            throw new BadRequestHttpException();
        }
        $item->applyStatus($status ?: null);
        $collection->touch();
        $em->flush();

        return $this->entryStatus($collection, $item);
    }

    /** Games: sets the platform of an entry that has a status (empty = none). It must be one of the game's platforms. */
    #[Route('/collections/{id}/items/{entry}/platform', name: 'app_items_platform', requirements: ['id' => '\d+', 'entry' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function setItemPlatform(Collections $collection, int $entry, Request $request, EntityManagerInterface $em, CollectionItemRepository $entries): Response
    {
        $item = $this->entryToUpdate($collection, $entry, $request, $entries);

        $platform = $request->getPayload()->getString('platform');
        if ($collection->getImportType() !== 'game' || $item->getStatus() === null
            || ($platform !== '' && !\in_array($platform, $item->getItem()->getPlatforms(), true))) {
            throw new BadRequestHttpException();
        }
        $item->setPlatform($platform ?: null);
        $collection->touch();
        $em->flush();

        return $this->entryStatus($collection, $item);
    }

    /** Books and manga: marks an entry as read or not read (the Read flag is separate from the status). */
    #[Route('/collections/{id}/items/{entry}/read', name: 'app_items_read', requirements: ['id' => '\d+', 'entry' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function setItemRead(Collections $collection, int $entry, Request $request, EntityManagerInterface $em, CollectionItemRepository $entries): Response
    {
        $item = $this->entryToUpdate($collection, $entry, $request, $entries);

        if (!$collection->hasReadFlag()) {
            throw new BadRequestHttpException();
        }
        $item->setRead($request->getPayload()->getBoolean('read'));
        $collection->touch();
        $em->flush();

        return $this->entryStatus($collection, $item);
    }

    /** Ticks or un-ticks one episode, a season or the whole show; see CollectionItem::toggleWatched() for the targets. */
    #[Route('/collections/{id}/items/{entry}/episodes', name: 'app_items_episodes', requirements: ['id' => '\d+', 'entry' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function toggleEpisodes(Collections $collection, int $entry, Request $request, EntityManagerInterface $em, CollectionItemRepository $entries): Response
    {
        $item = $this->entryToUpdate($collection, $entry, $request, $entries);

        if (!$item->toggleWatched($request->getPayload()->getString('target'))) {
            throw new BadRequestHttpException();
        }
        $collection->touch();
        $em->flush();

        return $this->entryStatus($collection, $item);
    }

    /** What a status click gets back: the two blocks of that one entry, which status_controller.js swaps into the page. */
    private function entryStatus(Collections $collection, CollectionItem $entry): Response
    {
        return $this->render('collections/_entry_status.html.twig', ['collection' => $collection, 'entry' => $entry]);
    }

    /** Shared checks for the watch-state routes: editor, valid CSRF token, movie/TV collection, entry of this collection. */
    private function entryToUpdate(Collections $collection, int $entry, Request $request, CollectionItemRepository $entries): CollectionItem
    {
        if (!$this->canEdit($collection, $this->getUser())
            || !$this->isCsrfTokenValid('status' . $collection->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$collection->hasStatus()) {
            throw $this->createNotFoundException();
        }

        // Scoped to this collection, so another collection's entry id is a 404.
        return $entries->findOneBy(['id' => $entry, 'collection' => $collection]) ?? throw $this->createNotFoundException();
    }

    /**
     * The body of a TV show's modal on the import page, as a Turbo frame loaded the first time the modal opens: the seasons
     * the collection doesn't have yet, each addable, and an "Add full show" button that adds all of them. A collection that
     * holds the show as one combined item (an older kind of item) gets nothing offered: it is already covered.
     */
    #[Route('/collections/{id}/items/import/tv/{tv}/seasons', name: 'app_items_seasons', requirements: ['id' => '\d+', 'tv' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function showSeasons(Collections $collection, int $tv, Request $request, TmdbProvider $tmdb, CollectionItemRepository $entries): Response
    {
        if (!$this->canEdit($collection, $this->getUser()) || !$this->isEmailConfirmed()) {
            throw $this->createAccessDeniedException();
        }
        if ($collection->getImportType() !== 'tv') {
            throw $this->createNotFoundException();
        }

        $seasons = [];
        $error = null;
        try {
            $this->releaseSession($request);
            $seasons = $tmdb->seasonsOf($tv);
        } catch (HttpClientException) {
            $error = 'The seasons could not be loaded. Try again later.';
        }
        $owned = array_flip($entries->externalIds($collection, TmdbProvider::SOURCE));
        $ownsFull = isset($owned["tv:$tv"]);
        // the older combined item already contains every season, so none is offered on its own then
        $available = $ownsFull ? [] : array_values(array_filter($seasons, static fn (array $s) => !isset($owned[$s['externalId']])));

        return $this->render('items/_seasons.html.twig', [
            'tv' => $tv,
            'seasons' => $available,
            'remainingEpisodes' => array_sum(array_map(static fn (array $s) => $s['attributes']['episodes'], $available)),
            'total' => \count($seasons),
            'episodes' => array_sum(array_map(static fn (array $s) => $s['attributes']['episodes'], $seasons)),
            'ownsFull' => $ownsFull,
            'error' => $error,
        ]);
    }

    /**
     * Edit mode: applies one action to the selected entries of this collection. "remove" takes them out of the
     * collection (the shared catalog item stays for everyone else); "want", "watched" and "clear" set the status, which
     * for a TV show covers all its seasons and episodes.
     */
    #[Route('/collections/{id}/items/bulk', name: 'app_items_bulk', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function bulk(Collections $collection, Request $request, EntityManagerInterface $em, CollectionItemRepository $entries): Response
    {
        if (!$this->canEdit($collection, $this->getUser())
            || !$this->isCsrfTokenValid('bulk' . $collection->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $action = $request->getPayload()->getString('action');
        $reads = $collection->hasReadFlag() ? ['read' => true, 'unread' => false] : [];
        if ($action !== 'remove' && $action !== 'clear' && !isset($collection->getStatusOptions()[$action]) && !isset($reads[$action])) {
            throw new BadRequestHttpException();
        }
        if ($action !== 'remove' && !$collection->hasStatus()) {
            throw $this->createNotFoundException(); // only movie and TV collections have a status
        }

        $ids = array_filter($request->getPayload()->all('entry'), static fn ($id) => \is_string($id) && ctype_digit($id));
        // Scoped to this collection, so ids belonging to other collections are ignored.
        foreach ($ids ? $entries->findBy(['collection' => $collection, 'id' => $ids]) : [] as $entry) {
            if ($action === 'remove') {
                $em->remove($entry);
            } elseif (isset($reads[$action])) {
                $entry->setRead($reads[$action]);
            } else {
                $entry->applyStatus($action === 'clear' ? null : $action);
            }
        }
        $collection->touch();
        $em->flush();

        // back to the same search, order and page
        $here = array_intersect_key($request->query->all(), ['q' => 1, 'sort' => 1, 'page' => 1]);

        return $this->redirectToRoute('app_collections_show', ['id' => $collection->getId()] + $here);
    }

    /** @return array{int, int} the page asked for, kept within what there is, and the number of pages */
    private function page(Request $request, int $total, int $perPage): array
    {
        $pages = max(1, (int) ceil($total / $perPage));

        return [max(1, min((int) $request->query->getString('page'), $pages)), $pages];
    }

    /** Adding items and publishing need a confirmed email address. */
    private function isEmailConfirmed(): bool
    {
        $user = $this->getUser();

        return $user instanceof User && $user->isVerified();
    }

    /** Before a slow catalogue call: PHP locks the session, so the user's other pages would wait for it. */
    private function releaseSession(Request $request): void
    {
        $request->getSession()->save();
    }

    private function canEdit(Collections $collection, ?object $user): bool
    {
        return $user !== null && ($collection->getOwner() === $user || $collection->getContributors()->contains($user));
    }

    #[Route('/collections/{id}/follow', name: 'app_collections_follow', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function follow(Collections $collection, Request $request, EntityManagerInterface $em): Response
    {
        return $this->toggleFollow($collection, $request, $em, true);
    }

    #[Route('/collections/{id}/unfollow', name: 'app_collections_unfollow', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function unfollow(Collections $collection, Request $request, EntityManagerInterface $em): Response
    {
        return $this->toggleFollow($collection, $request, $em, false);
    }

    private function toggleFollow(Collections $collection, Request $request, EntityManagerInterface $em, bool $follow): Response
    {
        if (!$this->isCsrfTokenValid('follow' . $collection->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $user */
        $user = $this->getUser();
        if ($follow) {
            // Only public collections can be followed, and not your own.
            if (!$collection->isPublic() || $collection->getOwner() === $user) {
                throw $this->createNotFoundException();
            }
            $user->addCollectionsFollowed($collection);
        } else {
            $user->removeCollectionsFollowed($collection);
        }
        $em->flush();

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_collections'));
    }

    #[Route('/collections/{id}/edit', name: 'app_collections_edit', requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_USER')]
    public function editCollection(Collections $collection, Request $request, EntityManagerInterface $em, CollectionCover $cover): Response
    {
        if (!$this->canEdit($collection, $this->getUser())) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(CollectionsFormType::class, $collection, ['can_publish' => $this->isEmailConfirmed()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $replaced = $cover->apply($collection, $form->get('cover')->getData(), $form->get('coverUpload')->getData());
            $em->flush();
            $cover->deleteFile($replaced);

            return $this->redirectToRoute('app_collections_show', ['id' => $collection->getId()]);
        }

        return $this->render('collections/edit.html.twig', [
            'collection' => $collection,
            'form' => $form,
            'isOwner' => $collection->getOwner() === $this->getUser(),
        ]);
    }

    /**
     * Edit mode on the collections list: removes, publishes or hides the ticked collections. Only the user's own are touched
     * (see CollectionBulkEditor); anyone else's ids in the request are ignored.
     */
    #[Route('/collections/bulk', name: 'app_collections_bulk', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function bulkCollections(Request $request, CollectionBulkEditor $editor): Response
    {
        if (!$this->isCsrfTokenValid('bulk-collections', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $action = $request->getPayload()->getString('action');
        if (!\in_array($action, CollectionBulkEditor::ACTIONS, true)) {
            throw new BadRequestHttpException();
        }

        $ids = array_filter($request->getPayload()->all('entry'), static fn ($id) => \is_string($id) && ctype_digit($id));
        /** @var User $user */
        $user = $this->getUser();
        if ($action === 'public' && !$this->isEmailConfirmed()) {
            $this->addFlash('error', 'Confirm your email address to make a collection public.');
        } else {
            $editor->apply($action, $ids, $user);
        }

        // Back to the list as it was (view, sort, filter), but only to a page of this site.
        $referer = $request->headers->get('referer');

        return $this->redirect($referer !== null && str_starts_with($referer, $request->getSchemeAndHttpHost() . '/') ? $referer : $this->generateUrl('app_collections'));
    }

    /** Deletes the collection with its entries (the shared catalog items stay). Owner only: contributors can edit but not delete. */
    #[Route('/collections/{id}/delete', name: 'app_collections_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function deleteCollection(Collections $collection, Request $request, EntityManagerInterface $em): Response
    {
        if ($collection->getOwner() !== $this->getUser()
            || !$this->isCsrfTokenValid('delete' . $collection->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $em->remove($collection);
        $em->flush();

        return $this->redirectToRoute('app_collections');
    }

    /**
     * @param Collections[] $collections
     * @return Collections[] most recently updated first
     */
    private function latestFirst(array $collections): array
    {
        usort($collections, fn (Collections $a, Collections $b) => [$b->getUpdatedAt(), $b->getId()] <=> [$a->getUpdatedAt(), $a->getId()]);

        return $collections;
    }
}

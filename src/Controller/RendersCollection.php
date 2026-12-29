<?php

namespace App\Controller;

use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\User;
use App\Service\EntrySorter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The collection page, shared by the normal address and the secret link. */
trait RendersCollection
{
    private const ITEMS_PER_PAGE = 60;

    private function renderCollection(Collections $collection, Request $request, EntrySorter $sorter): Response
    {
        /** @var User|null $user null when the secret link is opened logged out */
        $user = $this->getUser();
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
            'isOwner' => $user !== null && $collection->getOwner() === $user,
            'canEdit' => $collection->canBeEditedBy($user),
            'isFollowing' => $user !== null && $collection->getFollowers()->contains($user),
        ]);
    }

    /** @return array{int, int} the page asked for, kept within what there is, and the number of pages */
    private function page(Request $request, int $total, int $perPage): array
    {
        $pages = max(1, (int) ceil($total / $perPage));

        return [max(1, min((int) $request->query->getString('page'), $pages)), $pages];
    }

    /** Adding items, publishing, link sharing and invitations need a confirmed email address. */
    private function isEmailConfirmed(): bool
    {
        $user = $this->getUser();

        return $user instanceof User && $user->isVerified();
    }
}

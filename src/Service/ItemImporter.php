<?php

namespace App\Service;

use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Repository\CollectionItemRepository;
use App\Repository\ItemsRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Adds items from an external API to a collection, creating a shared catalog row only if it does not exist yet. */
final class ItemImporter
{
    public function __construct(
        private EntityManagerInterface $em,
        private ItemsRepository $items,
        private CollectionItemRepository $entries,
    ) {
    }

    /**
     * Saves them all at once, so an import that fails part way adds nothing.
     *
     * @param list<array{externalId: string, name: string, attributes: array<string, mixed>}> $found trusted data from a provider, never from the request
     * @return int how many the collection did not have yet
     */
    public function add(Collections $collection, string $source, array $found): int
    {
        $added = 0;
        $completed = false;
        // one per id: nothing is saved until the end, so a repeat would not be found below
        foreach (array_column($found, null, 'externalId') as $data) {
            // An existing catalog row is reused: only CollectionUpdateChecker refreshes items, from their provider.
            $item = $this->items->findOneBy(['source' => $source, 'externalId' => $data['externalId']])
                ?? (new Items())->setName($data['name'])->setSource($source)->setExternalId($data['externalId'])->setAttributes($data['attributes']);
            // except that a novel's series may only be learnt after the book was first saved
            $attributes = $item->getAttributes() ?? [];
            if (($attributes['series'] ?? null) === null && ($data['attributes']['series'] ?? null) !== null) {
                $item->setAttributes(['series' => $data['attributes']['series'], 'volume' => $data['attributes']['volume'] ?? null] + $attributes);
                $completed = true;
            }

            if ($item->getId() && $this->entries->findOneBy(['collection' => $collection, 'item' => $item])) {
                continue;
            }

            $this->em->persist((new CollectionItem())->setCollection($collection)->setItem($item));
            ++$added;
        }

        if ($added) {
            // shortcut: two simultaneous imports of the same new item hit the unique index and the loser gets a 500; handle when it shows up.
            $collection->touch();
        }
        if ($added || $completed) {
            $this->em->flush();
        }

        return $added;
    }
}

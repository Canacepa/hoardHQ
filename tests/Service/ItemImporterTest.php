<?php

namespace App\Tests\Service;

use App\Entity\Collections;
use App\Repository\CollectionItemRepository;
use App\Repository\ItemsRepository;
use App\Service\ItemImporter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ItemImporterTest extends TestCase
{
    public function testEverythingIsSavedAtOnceAndARepeatedIdOnlyOnce(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->exactly(2))->method('persist');
        $em->expects($this->once())->method('flush');
        $importer = new ItemImporter($em, $this->createStub(ItemsRepository::class), $this->createStub(CollectionItemRepository::class));
        $film = static fn (string $id) => ['externalId' => $id, 'name' => 'Film', 'attributes' => []];

        $this->assertSame(2, $importer->add(new Collections(), 'tmdb', [$film('movie:1'), $film('movie:2'), $film('movie:1')]));
    }
}

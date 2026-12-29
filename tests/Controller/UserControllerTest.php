<?php

namespace App\Tests\Controller;

use App\Entity\Categories;
use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class UserControllerTest extends WebTestCase
{
    public function testAProfileCountsTheItemsTheViewerMaySee(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $movies = $em->getRepository(Categories::class)->findOneBy(['name' => 'Movies']);
        $make = static function (object $entity) use ($em): object {
            $em->persist($entity);

            return $entity;
        };
        $user = static fn () => (new User())->setUsername($name = 'u' . bin2hex(random_bytes(6)))->setEmail($name . '@example.test')->setPassword('x');
        $owner = $make($user());
        $visitor = $make($user());
        $made = [];
        foreach ([[true, 2], [false, 1]] as [$public, $count]) {
            $collection = $make((new Collections())->setOwner($owner)->setName('c')->setCategory($movies)->setPublic($public));
            $made[] = $collection;
            for ($i = 0; $i < $count; ++$i) {
                $made[] = $item = $make((new Items())->setName('Film')->setAttributes([]));
                $make((new CollectionItem())->setCollection($collection)->setItem($item));
            }
        }
        $em->flush();
        $ids = array_map(static fn (object $o) => [$o::class, $o->getId()], [...$made, $owner, $visitor]);
        [$name, $ownerId, $visitorId] = [$owner->getUsername(), $owner->getId(), $visitor->getId()];
        $find = static fn (int $id) => static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $id);

        try {
            $em->clear();
            $client->loginUser($find($ownerId));
            $client->request('GET', '/user/' . $name);
            $this->assertSelectorTextContains('section[aria-label="Collections"]', '2 collections · 3 items');

            $client->loginUser($find($visitorId));
            $client->request('GET', '/user/' . $name);
            $this->assertSelectorTextContains('section[aria-label="Collections"]', '1 collection · 2 items');
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            // collections first (their entries go with them), then the items and users
            usort($ids, static fn (array $a, array $b) => ($b[0] === Collections::class) <=> ($a[0] === Collections::class));
            foreach ($ids as [$class, $id]) {
                $em->remove($em->find($class, $id));
                $em->flush();
            }
        }
    }

    public function testMoreFollowersDoNotMeanMoreQueries(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = static function () use ($em): User {
            $user = (new User())->setUsername($name = 'f' . bin2hex(random_bytes(6)))->setEmail($name . '@example.test')->setPassword('x');
            $em->persist($user);

            return $user;
        };
        $owner = $user();
        $fans = [$user(), $user(), $user()];
        $fans[0]->follow($owner);
        $em->flush();
        $name = $owner->getUsername();
        $ids = array_map(static fn (User $u) => $u->getId(), [$owner, ...$fans]);
        $find = static fn (int $id) => static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $id);

        try {
            $queries = function () use ($client, $find, $ids, $name): int {
                static::getContainer()->get(EntityManagerInterface::class)->clear();
                $client->loginUser($find($ids[0]));
                static::getContainer()->get('doctrine.debug_data_holder')->reset(); // only the page's queries
                $client->enableProfiler();
                $client->request('GET', '/user/' . $name);
                $this->assertSelectorTextContains('dialog[aria-label="Followers"]', 'Follow back');

                return $client->getProfile()->getCollector('db')->getQueryCount();
            };
            $queries(); // the first visit does a little less: the logged-in user is not reloaded yet
            $withOne = $queries();

            $em = static::getContainer()->get(EntityManagerInterface::class);
            $find($ids[2])->follow($find($ids[0]));
            $find($ids[3])->follow($find($ids[0]));
            $em->flush();

            $this->assertSame($withOne, $queries());
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            foreach ($ids as $id) {
                $em->remove($find($id));
            }
            $em->flush();
        }
    }
}

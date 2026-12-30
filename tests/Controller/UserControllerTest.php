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

    public function testMoreCollectionsDoNotMeanMoreQueries(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $owner = (new User())->setUsername($name = 'c' . bin2hex(random_bytes(6)))->setEmail($name . '@example.test')->setPassword('x');
        $em->persist($owner);
        $em->flush();
        $ownerId = $owner->getId();
        $itemIds = $otherIds = [];
        // each with one item, whose poster is its cover; and for each, one that someone else shares with this user
        $add = static function (int $count) use ($ownerId, &$itemIds, &$otherIds): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $movies = $em->getRepository(Categories::class)->findOneBy(['name' => 'Movies']);
            for ($i = 0; $i < 2 * $count; ++$i) {
                $owner = $em->find(User::class, $ownerId);
                if ($i >= $count) {
                    $other = (new User())->setUsername($name = 'd' . bin2hex(random_bytes(6)))->setEmail($name . '@example.test')->setPassword('x');
                    $em->persist($other);
                }
                $collection = (new Collections())->setOwner($i < $count ? $owner : $other)->setName('c')->setCategory($movies);
                if ($i >= $count) {
                    $collection->setRole($owner, Collections::VIEWER);
                }
                $item = (new Items())->setName('Film')->setAttributes(['poster' => 'https://example.test/p.jpg']);
                $entry = (new CollectionItem())->setCollection($collection)->setItem($item);
                array_map($em->persist(...), [$collection, $item, $entry]);
                $em->flush();
                $em->persist($collection->setCoverEntry($entry));
                $em->flush();
                $itemIds[] = $item->getId();
                if ($i >= $count) {
                    $otherIds[] = $other->getId();
                }
            }
        };

        try {
            $queries = function (string $path) use ($client, $ownerId): int {
                $em = static::getContainer()->get(EntityManagerInterface::class);
                $em->clear();
                $client->loginUser($em->find(User::class, $ownerId));
                static::getContainer()->get('doctrine.debug_data_holder')->reset();
                $client->enableProfiler();
                $client->request('GET', $path);
                $this->assertResponseIsSuccessful();

                return $client->getProfile()->getCollector('db')->getQueryCount();
            };
            $pages = ['/collections', '/collections?view=grid&sort=items', '/collections/category/movies', "/user/$name", "/user/$name/collections/owned"];
            $add(1);
            $queries($pages[0]); // the first visit does a little less: the logged-in user is not reloaded yet
            $withOne = array_map($queries, $pages);
            $add(3);

            $this->assertSame($withOne, array_map($queries, $pages));
            $queries('/collections');
            $this->assertSelectorTextContains('a.neu[href^="/collections/"]', '1 item');
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            foreach ($em->getRepository(Collections::class)->findBy(['owner' => [$ownerId, ...$otherIds]]) as $collection) {
                $em->remove($collection);
            }
            $em->flush();
            foreach ($itemIds as $id) {
                $em->remove($em->find(Items::class, $id));
            }
            foreach ([$ownerId, ...$otherIds] as $id) {
                $em->remove($em->find(User::class, $id));
            }
            $em->flush();
        }
    }

    public function testTheSessionKeepsOnlyWhatLoggingInNeeds(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setUsername($name = 's' . bin2hex(random_bytes(6)))->setEmail($name . '@example.test')->setPassword('x');
        $collection = (new Collections())->setOwner($user)->setName('NotForTheSession');
        $em->persist($user);
        $em->persist($collection);
        $em->flush();
        [$userId, $id] = [$user->getId(), $collection->getId()];

        try {
            $em->clear();
            $client->loginUser($em->find(User::class, $userId));
            $client->request('GET', '/collections'); // loads the user's collections
            $this->assertSelectorTextContains('body', 'NotForTheSession');

            $session = static::getContainer()->get('session.factory')->createSession();
            $session->setId($client->getCookieJar()->get($session->getName())->getValue());
            $session->start();
            $kept = (string) $session->get('_security_main');
            $this->assertStringContainsString($name, $kept);
            $this->assertStringNotContainsString('NotForTheSession', $kept);
            $this->assertStringNotContainsString($name . '@example.test', $kept);

            $client->request('GET', '/collections'); // still logged in from what was kept
            $this->assertResponseIsSuccessful();

            static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE `user` SET password = ? WHERE id = ?', ['another', $userId]);
            $client->request('GET', '/collections');
            $this->assertResponseRedirects(); // a changed password still ends the session
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $em->remove($em->find(Collections::class, $id));
            $em->flush();
            $em->remove($em->find(User::class, $userId));
            $em->flush();
        }
    }
}

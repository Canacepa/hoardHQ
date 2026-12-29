<?php

namespace App\Tests\Controller;

use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PaginationTest extends WebTestCase
{
    public function testLongListsComeInPagesAndAStatusClickStillFindsItsItem(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $name = 'p' . bin2hex(random_bytes(6));
        $users = [];
        foreach (['a', 'b'] as $x) {
            $users[] = $user = (new User())->setUsername($name . $x)->setEmail($name . $x . '@example.test')->setPassword('x')->setIsVerified(true);
            $em->persist($user);
        }
        [$me, $other] = $users;
        $movies = $em->getRepository(\App\Entity\Categories::class)->findOneBy(['name' => 'Movies']);
        $collection = (new Collections())->setName('Long')->setOwner($me)->setDescription('d')->setCategory($movies);
        $em->persist($collection);
        $items = $entries = [];
        for ($i = 1; $i <= 61; ++$i) {
            $items[] = $item = (new Items())->setName(sprintf('%s item %02d', $name, $i));
            $em->persist($item);
            $entries[] = $entry = (new CollectionItem())->setCollection($collection)->setItem($item);
            $em->persist($entry);
        }
        for ($i = 1; $i <= 25; ++$i) {
            $em->persist((new Collections())->setName("$name public $i")->setOwner($other)->setDescription('d')->setPublic(true));
        }
        $em->flush();
        [$id, $last] = [$collection->getId(), $entries[0]->getId()]; // added first, so listed last
        $userIds = [$me->getId(), $other->getId()];
        $itemIds = array_map(fn (Items $item) => $item->getId(), $items);
        $em->clear(); // so the request reads from the database, not from the objects made above
        $me = $em->find(User::class, $userIds[0]);

        try {
            $client->loginUser($me);

            $page = $client->request('GET', "/collections/$id?sort=added");
            $this->assertCount(60, $page->filter('section[aria-label="Items"] ul > li'));
            $this->assertStringNotContainsString('page=', $page->filter('[role="menu"][aria-label="Sort items"]')->html());

            $page = $client->request('GET', "/collections/$id?page=99"); // past the end: the last page
            $this->assertCount(1, $page->filter('section[aria-label="Items"] ul > li'));
            $this->assertStringNotContainsString('page=', $page->filter('[role="menu"][aria-label="Sort items"]')->html());

            $token = $page->filter("#status-$last input[name=\"_token\"]")->attr('value');
            $reply = $client->request('POST', "/collections/$id/items/$last/status", ['_token' => $token, 'status' => 'watched']);
            $this->assertResponseIsSuccessful();
            $this->assertCount(1, $reply->filter("#status-$last"));
            $this->assertSelectorTextContains("#badge-$last", 'Watched');

            $client->request('POST', "/collections/$id/items/bulk?page=2&evil=1", [
                '_token' => $page->filter('#bulk input[name="_token"]')->attr('value'), 'action' => 'clear', 'entry' => [(string) $last],
            ]);
            $this->assertResponseRedirects("/collections/$id?page=2");

            $page = $client->request('GET', "/browse?q=$name&page=2");
            $this->assertSelectorTextContains('main', '25 results');
            $this->assertCount(1, $page->filter('section[aria-label="Public collections"] > a'));
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            foreach ($userIds as $userId) {
                foreach ($em->getRepository(Collections::class)->findBy(['owner' => $userId]) as $owned) {
                    $em->remove($owned);
                }
            }
            $em->flush();
            foreach ($userIds as $userId) {
                $em->remove($em->find(User::class, $userId));
            }
            foreach ($itemIds as $itemId) {
                $em->remove($em->find(Items::class, $itemId));
            }
            $em->flush();
        }
    }
}

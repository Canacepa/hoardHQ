<?php

namespace App\Tests\Controller;

use App\Entity\Categories;
use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PermissionsTest extends WebTestCase
{
    private const TOKEN = 'a-token-the-session-holds';

    private KernelBrowser $client;
    private int $collectionId;
    private int $entryId;
    private int $itemId;
    /** @var array<string, int> role => user id */
    private array $users = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        $name = 'r' . bin2hex(random_bytes(6));
        $users = [];
        foreach (['owner', 'contributor', 'viewer', 'stranger'] as $role) {
            // all confirmed, so a refusal can only be about who they are
            $users[$role] = (new User())->setUsername("$name$role")->setEmail("$name$role@example.test")->setPassword('x')->setIsVerified(true);
            $em->persist($users[$role]);
        }
        $books = $em->getRepository(Categories::class)->findOneBy(['name' => 'Books'])
            ?? (new Categories())->setName('Books')->setActive(true);
        $em->persist($books);
        $collection = (new Collections())->setName($name)->setOwner($users['owner'])->setDescription('d')->setCategory($books)
            ->setRole($users['contributor'], Collections::CONTRIBUTOR)->setRole($users['viewer'], Collections::VIEWER);
        $item = (new Items())->setName($name)->setAttributes(['type' => 'book']);
        $entry = (new CollectionItem())->setCollection($collection)->setItem($item);
        foreach ([$collection, $item, $entry] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        [$this->collectionId, $this->entryId, $this->itemId] = [$collection->getId(), $entry->getId(), $item->getId()];
        $this->users = array_map(fn (User $u) => $u->getId(), $users);
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        ($found = $em->find(Collections::class, $this->collectionId)) && $em->remove($found);
        $em->flush();
        foreach ($this->users as $id) {
            $em->remove($em->find(User::class, $id));
        }
        $em->remove($em->find(Items::class, $this->itemId));
        $em->flush();
        parent::tearDown();
    }

    public function testOnlyThoseWhoMayEditCanChangeTheItems(): void
    {
        foreach (['viewer', 'stranger'] as $role) {
            foreach ($this->editing() as [$method, $path, $data]) {
                $this->assertSame(403, $this->send($role, $method, $path, $data), "$role: $method $path");
            }
        }
        $this->assertSame(403, $this->send('stranger', 'GET', "/collections/$this->collectionId"), 'a private collection');
        $this->assertNotNull($this->em()->find(CollectionItem::class, $this->entryId));
        $this->assertNull($this->em()->find(CollectionItem::class, $this->entryId)->getStatus());

        // the same requests from someone who may: proof that nothing but the role stopped the others
        foreach ($this->editing() as [$method, $path, $data]) {
            $this->assertNotSame(403, $this->send('contributor', $method, $path, $data), "contributor: $method $path");
        }
    }

    public function testOnlyTheOwnerCanDeleteAndShare(): void
    {
        $c = "/collections/$this->collectionId";
        $share = ['_token' => "share$this->collectionId"];
        $requests = [
            ["$c/share/people", $share + ['username' => 'nobody', 'role' => 'viewer']],
            ["$c/share/people/{$this->users['viewer']}/remove", $share],
            ["$c/share/link", $share + ['enabled' => '1']],
            ["$c/share/invitations", $share + ['email' => 'not-an-address', 'role' => 'viewer']],
            ["$c/share/invitations/1/cancel", $share],
            ["$c/delete", ['_token' => "delete$this->collectionId"]],
        ];
        foreach (['contributor', 'viewer', 'stranger'] as $role) {
            foreach ($requests as [$path, $data]) {
                $this->assertSame(403, $this->send($role, 'POST', $path, $data), "$role: $path");
            }
            // the list's bulk action skips what is not yours instead of refusing
            $this->send($role, 'POST', '/collections/bulk', ['_token' => 'bulk-collections', 'action' => 'remove', 'entry' => [(string) $this->collectionId]]);
        }
        $collection = $this->em()->find(Collections::class, $this->collectionId);
        $this->assertNotNull($collection);
        $this->assertNull($collection->getShareToken());
        $this->assertCount(1, $collection->getViewers());

        foreach ($requests as [$path, $data]) { // delete is last
            $this->assertNotSame(403, $this->send('owner', 'POST', $path, $data), "owner: $path");
        }
        $this->assertNull($this->em()->find(Collections::class, $this->collectionId));
    }

    /** @return list<array{string, string, array}> everything that needs edit rights; "_token" holds the token's id */
    private function editing(): array
    {
        $c = "/collections/$this->collectionId";
        $entry = "$c/items/$this->entryId";
        $status = ['_token' => "status$this->collectionId"];

        return [
            ['GET', "$c/edit", []],
            ['POST', "$c/edit", []],
            ['GET', "$c/items/import", []],
            ['POST', "$c/items/import", ['_token' => "import$this->collectionId"]],
            ['GET', "$c/items/import/series/x", []],
            ['GET', "$c/items/import/tv/1/seasons", []],
            ['POST', "$entry/status", $status + ['status' => 'owned']],
            ['POST', "$entry/platform", $status],
            ['POST', "$entry/read", $status + ['read' => '1']],
            ['POST', "$entry/episodes", $status + ['target' => 'all']],
            ['POST', "$c/items/bulk", ['_token' => "bulk$this->collectionId", 'action' => 'remove', 'entry' => [(string) $this->entryId]]], // last: it removes
        ];
    }

    /** Sends a request as that user, with a token their session accepts for the id named in "_token". */
    private function send(string $role, string $method, string $path, array $data = []): int
    {
        $this->client->loginUser($this->em()->find(User::class, $this->users[$role]));
        if (isset($data['_token'])) {
            $session = static::getContainer()->get('session.factory')->createSession();
            $session->setId($this->client->getCookieJar()->get($session->getName())->getValue());
            $session->start();
            $session->set('_csrf/' . $data['_token'], self::TOKEN);
            $session->save();
            $data['_token'] = self::TOKEN;
        }
        $this->client->request($method, $path, $data);

        return $this->client->getResponse()->getStatusCode();
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em;
    }
}

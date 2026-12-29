<?php

namespace App\Tests\Controller;

use App\Entity\CollectionInvitation;
use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AccountDeletionTest extends WebTestCase
{
    public function testDeletingAnAccountNeedsThePasswordAndRemovesWhatWasTheirs(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $name = 'd' . bin2hex(random_bytes(6));
        [$me, $other] = array_map(function (string $x) use ($em, $hasher, $name) {
            $user = (new User())->setUsername($name . $x)->setEmail($name . $x . '@example.test');
            $em->persist($user->setPassword($hasher->hashPassword($user, 'secret-pass')));

            return $user;
        }, ['a', 'b']);
        $item = (new Items())->setName($name)->setAttributes(['poster' => 'https://img/p.jpg']);
        $em->persist($item);
        $mine = (new Collections())->setName('Mine')->setOwner($me);
        $entry = (new CollectionItem())->setCollection($mine)->setItem($item);
        $file = bin2hex(random_bytes(8)) . '.png';
        $pictured = (new Collections())->setName('Pictured')->setOwner($me)->setThumbnail($file);
        $theirs = (new Collections())->setName('Theirs')->setOwner($other)->setRole($me, Collections::VIEWER);
        $invitation = new CollectionInvitation($theirs, $me->getEmail());
        $invitation->renew(Collections::VIEWER);
        foreach ([$mine, $entry, $pictured, $theirs, $invitation] as $entity) {
            $em->persist($entity);
        }
        $me->follow($other);
        $em->flush();
        $mine->setCoverEntry($entry);
        $em->flush();
        $ids = ['me' => $me->getId(), 'other' => $other->getId(), 'item' => $item->getId(), 'mine' => $mine->getId(), 'pictured' => $pictured->getId(), 'theirs' => $theirs->getId()];
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/public/uploads/covers/' . $file;
        is_dir(\dirname($path)) || mkdir(\dirname($path), recursive: true);
        file_put_contents($path, 'x');
        $em->clear();

        try {
            $client->loginUser($em->find(User::class, $ids['me']));
            $form = $client->request('GET', "/user/{$name}a")->filter('form[action="/account/delete"]')->form();

            $client->request('POST', '/account/delete', ['password' => 'secret-pass']); // no token
            $this->assertResponseStatusCodeSame(403);
            $client->submit($form, ['password' => 'wrong']);
            $this->assertResponseRedirects("/user/{$name}a");
            $client->followRedirect();
            $this->assertSelectorTextContains('[role="alert"]', 'password is wrong');
            $this->assertNotNull($this->fresh()->find(User::class, $ids['me']));

            $client->submit($form, ['password' => 'secret-pass']);

            $this->assertResponseRedirects('/login');
            $client->followRedirect();
            $this->assertSelectorTextContains('body', 'have been deleted');
            $client->request('GET', '/overview');
            $this->assertResponseRedirects();
            $em = $this->fresh();
            $this->assertNull($em->find(User::class, $ids['me']));
            $this->assertNull($em->find(Collections::class, $ids['mine']));
            $this->assertNull($em->find(Collections::class, $ids['pictured']));
            $this->assertFileDoesNotExist($path);
            $this->assertCount(0, $em->find(Collections::class, $ids['theirs'])->getViewers());
            $this->assertCount(0, $em->getRepository(CollectionInvitation::class)->findBy(['email' => $name . 'a@example.test']));
            $this->assertNotNull($em->find(Items::class, $ids['item']));
        } finally {
            is_file($path) && unlink($path);
            $em = $this->fresh();
            foreach (['mine', 'pictured', 'theirs'] as $key) {
                ($found = $em->find(Collections::class, $ids[$key])) && $em->remove($found);
            }
            $em->flush();
            foreach ([[User::class, 'me'], [User::class, 'other'], [Items::class, 'item']] as [$class, $key]) {
                ($found = $em->find($class, $ids[$key])) && $em->remove($found);
            }
            $em->flush();
        }
    }

    public function testSignUpLinksToTheTermsAndThePrivacyNotice(): void
    {
        $client = static::createClient();

        $client->request('GET', '/register');
        $this->assertSelectorExists('label a[href="/legal#terms"]');
        $this->assertSelectorExists('label a[href="/legal#privacy"]');

        $client->request('GET', '/legal');
        $this->assertSelectorExists('h2#terms');
        $this->assertSelectorExists('h2#privacy');
    }

    private function fresh(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em;
    }
}

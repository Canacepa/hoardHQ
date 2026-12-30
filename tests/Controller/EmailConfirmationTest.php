<?php

namespace App\Tests\Controller;

use App\Entity\Categories;
use App\Entity\Collections;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class EmailConfirmationTest extends WebTestCase
{
    public function testABadLinkOpenedLoggedOutSaysHowToGetANewOne(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $name = 'v' . bin2hex(random_bytes(6));
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setPassword('x');
        $em->persist($user);
        $em->flush();
        $id = $user->getId();

        try {
            $client->request('GET', "/verify/email?id=$id&expires=1&signature=x&token=x");

            $this->assertResponseRedirects('/login');
            $client->followRedirect();
            $this->assertSelectorTextContains('[role="alert"]', 'you can ask for a new link');
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->remove($em->find(User::class, $id));
            $em->flush();
        }
    }

    public function testAddingAndPublishingWaitForAConfirmedEmail(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $name = 'v' . bin2hex(random_bytes(6));
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setPassword('x');
        $collection = (new Collections())->setOwner($user)->setName('Mine')->setCategory($em->getRepository(Categories::class)->findOneBy(['name' => 'Movies']));
        $em->persist($user);
        $em->persist($collection);
        $em->flush();
        [$userId, $id] = [$user->getId(), $collection->getId()];
        $isPublic = static fn () => static::getContainer()->get(EntityManagerInterface::class)->getRepository(Collections::class)->find($id)->isPublic();

        try {
            $client->loginUser($user);
            $import = "/collections/$id/items/import";

            $client->request('GET', $import);
            $this->assertResponseRedirects("/collections/$id");
            $client->request('GET', "$import/tv/1/seasons");
            $this->assertResponseStatusCodeSame(403);

            // publishing from the edit form, even with the disabled box sent anyway
            $values = $client->request('GET', "/collections/$id/edit")->selectButton('Save changes')->form()->getPhpValues();
            $values['collections_form']['public'] = '1';
            $client->request('POST', "/collections/$id/edit", $values);
            $this->assertResponseRedirects();
            $this->assertFalse($isPublic());

            // publishing from the list
            $token = $client->request('GET', '/collections')->filter('form[action="/collections/bulk"] input[name="_token"]')->attr('value');
            $client->request('POST', '/collections/bulk', ['_token' => $token, 'action' => 'public', 'entry' => [(string) $id]]);
            $this->assertFalse($isPublic());

            // a new link, and following it opens both
            $client->request('GET', '/overview');
            $client->submitForm('Send a new link');
            $this->assertQueuedEmailCount(1);
            $email = $this->getMailerMessage();
            static::getContainer()->get('twig.mime_body_renderer')->render($email);
            preg_match('~href="([^"]+)"~', $email->getHtmlBody(), $m);
            $client->request('GET', html_entity_decode($m[1]));

            $client->request('GET', $import);
            $this->assertResponseIsSuccessful();
            $token = $client->request('GET', '/collections')->filter('form[action="/collections/bulk"] input[name="_token"]')->attr('value');
            $client->request('POST', '/collections/bulk', ['_token' => $token, 'action' => 'public', 'entry' => [(string) $id]]);
            $this->assertTrue($isPublic());
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $em->remove($em->find(Collections::class, $id));
            $em->flush();
            $em->remove($em->find(User::class, $userId));
            $em->flush();
            $em->getConnection()->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . $name . '%']);
        }
    }

    public function testAMistypedAddressCanBeCorrectedWithThePassword(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $name = 'v' . bin2hex(random_bytes(6));
        $make = static function (string $username) use ($em, $hasher): User {
            $user = (new User())->setUsername($username)->setEmail($username . '@example.test');
            $em->persist($user->setPassword($hasher->hashPassword($user, 'secret-password')));

            return $user;
        };
        $user = $make($name);
        $other = $make($name . 'x');
        $em->flush();
        [$id, $otherId] = [$user->getId(), $other->getId()];
        $email = static fn () => static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT email FROM `user` WHERE id = ?', [$id]);

        try {
            $client->loginUser($user);
            $change = function (string $address, string $password) use ($client): void {
                $client->request('GET', '/overview');
                $client->submitForm('Change and send link', ['email' => $address, 'password' => $password]);
            };

            $change("$name.right@example.test", 'wrong');
            $this->assertQueuedEmailCount(0);
            $change($name . 'x@example.test', 'secret-password'); // another account's
            $this->assertQueuedEmailCount(0);
            $this->assertSame("$name@example.test", $email());

            $change("$name.right@example.test", 'secret-password');
            $this->assertQueuedEmailCount(1);
            $this->assertEmailAddressContains($this->getMailerMessage(), 'to', "$name.right@example.test");
            $this->assertSame("$name.right@example.test", $email());
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $em->remove($em->find(User::class, $id));
            $em->remove($em->find(User::class, $otherId));
            $em->flush();
            $em->getConnection()->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . $name . '%']);
        }
    }

    public function testAConfirmedAddressCannotBeChangedThisWay(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $name = 'v' . bin2hex(random_bytes(6));
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test');
        $em->persist($user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'secret-password')));
        $em->flush();
        $id = $user->getId();

        try {
            $client->loginUser($user);
            // a form kept open from before the address was confirmed: its token and the password are both good
            $form = $client->request('GET', '/overview')->selectButton('Change and send link')->form();
            static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE `user` SET is_verified = 1 WHERE id = ?', [$id]);
            $client->submit($form, ['email' => "$name.other@example.test", 'password' => 'secret-password']);

            $this->assertResponseRedirects('/overview');
            $this->assertQueuedEmailCount(0);
            $this->assertSame("$name@example.test", static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT email FROM `user` WHERE id = ?', [$id]));
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $em->remove($em->find(User::class, $id));
            $em->flush();
            $em->getConnection()->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . $name . '%']);
        }
    }
}

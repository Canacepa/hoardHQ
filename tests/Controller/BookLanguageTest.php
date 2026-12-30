<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BookLanguageTest extends WebTestCase
{
    public function testTheLanguageForBookSeriesIsChosenOnYourProfile(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setUsername($name = 'l' . bin2hex(random_bytes(6)))->setEmail($name . '@example.test')->setPassword('x');
        $em->persist($user);
        $em->flush();
        $id = $user->getId();
        $saved = static function () use ($id): string {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();

            return $em->find(User::class, $id)->getBookLanguage();
        };

        try {
            $client->loginUser($user);
            $page = $client->request('GET', '/user/' . $name);
            $this->assertSame('en', $page->filter('select[name=language] option[selected]')->attr('value'));

            $client->submit($page->selectButton('Save')->form(['language' => 'fr']));
            $this->assertResponseRedirects('/user/' . $name);
            $this->assertSame('fr', $saved());
            $page = $client->followRedirect();
            $this->assertSame('fr', $page->filter('select[name=language] option[selected]')->attr('value'));
            $token = $page->filter('form[action="/account/language"] input[name=_token]')->attr('value');

            $client->request('POST', '/account/language', ['language' => 'xx', '_token' => $token]);
            $this->assertResponseStatusCodeSame(400);
            $client->request('POST', '/account/language', ['language' => 'en', '_token' => 'wrong']);
            $this->assertResponseStatusCodeSame(403);
            $this->assertSame('fr', $saved());
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $em->remove($em->find(User::class, $id));
            $em->flush();
        }
    }
}

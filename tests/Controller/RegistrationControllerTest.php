<?php

namespace App\Tests\Controller;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RegistrationControllerTest extends WebTestCase
{
    public function testOneAddressCanOnlyCreateFiveAccountsAnHour(): void
    {
        // the counter outlives the test run, so every run gets an address of its own
        $client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(0, 255))]);
        $prefix = 'r' . bin2hex(random_bytes(5));
        $signUp = function (string $name, string $password = 'secret123') use ($client): void {
            $client->getCookieJar()->clear(); // a successful sign-up logs in
            $client->request('GET', '/register');
            $client->submitForm('Sign up', [
                'registration_form[username]' => $name,
                'registration_form[email]' => $name . '@example.test',
                'registration_form[plainPassword]' => $password,
                'registration_form[agreeTerms]' => true,
            ]);
        };

        try {
            $signUp($prefix . 'bad', 'x'); // a rejected form does not count
            for ($i = 1; $i <= 5; ++$i) {
                $signUp($prefix . $i);
                $this->assertResponseRedirects();
            }

            $signUp($prefix . 6);

            $this->assertResponseStatusCodeSame(429);
            $this->assertSelectorTextContains('body', 'Too many accounts');
            $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $prefix . 6]));
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            foreach ($em->getRepository(\App\Entity\User::class)->createQueryBuilder('u')->where('u.username LIKE :p')->setParameter('p', $prefix . '%')->getQuery()->getResult() as $user) {
                $em->remove($user);
            }
            $em->flush();
            $em->getConnection()->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . $prefix . '%']); // the queued emails
        }
    }
}

<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RegistrationControllerTest extends WebTestCase
{
    public function testTakenAddressesCannotBeGuessedWithoutLimit(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => sprintf('12.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(0, 255))]);
        $probe = function () use ($client): void {
            $client->request('GET', '/register');
            // no terms and no password, so nothing is ever created
            $client->submitForm('Sign up', ['registration_form[username]' => 'probe', 'registration_form[email]' => 'probe@example.test']);
        };
        for ($i = 0; $i < 30; ++$i) {
            $probe();
            $this->assertResponseStatusCodeSame(422);
        }

        $probe();

        $this->assertResponseStatusCodeSame(429);
        $this->assertSelectorTextContains('body', 'Too many sign-up attempts');
        // the fields were not checked: no word on the password, the terms or what is taken
        $this->assertSelectorTextNotContains('body', 'Please enter a password');
    }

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

    public function testAddressesTheMailerWouldRefuseAreRejected(): void
    {
        $validator = static::getContainer()->get('validator');
        foreach (['a..b@example.com', '.ab@example.com', 'ab.@example.com'] as $email) {
            $this->assertCount(1, $validator->validatePropertyValue(User::class, 'email', $email), $email);
        }
        $this->assertCount(0, $validator->validatePropertyValue(User::class, 'email', "o'brien+list@example.co.uk"));
    }
}

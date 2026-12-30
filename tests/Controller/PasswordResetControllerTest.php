<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PasswordResetControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $name;

    protected function setUp(): void
    {
        // the limiter outlives the test run, so every run gets its own address and email
        $this->client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(0, 255))]);
        $this->name = 'p' . bin2hex(random_bytes(6));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist((new User())->setUsername($this->name)->setEmail($this->name . '@example.test')->setPassword('old-hash'));
        $em->flush();
    }

    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $em->remove($em->getRepository(User::class)->findOneBy(['username' => $this->name]));
        $em->flush();
        $em->getConnection()->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . $this->name . '%']);
        parent::tearDown();
    }

    public function testTheEmailedLinkChangesThePasswordOnce(): void
    {
        $this->ask($this->name . '@example.test');
        $this->assertEmailCount(0); // queued for the mail worker, not sent in the request
        $this->assertQueuedEmailCount(1);
        preg_match('~href="([^"]+)"~', $this->getMailerMessage()->getHtmlBody() ?? $this->rendered(), $m);
        $link = html_entity_decode($m[1]);

        parse_str(parse_url($link, \PHP_URL_QUERY), $query);
        $this->assertEqualsWithDelta(time() + 3600, (int) $query['_expiration'], 60);

        // a changed link is refused
        $this->client->request('GET', str_replace('_hash=', '_hash=x', $link));
        $this->assertResponseRedirects('/reset-password');

        $this->client->request('GET', $link);
        $this->client->submitForm('Change password', ['form[plainPassword]' => 'x']);
        $this->assertResponseStatusCodeSame(422);
        $this->client->submitForm('Change password', ['form[plainPassword]' => 'brand-new-secret']);
        $this->assertResponseRedirects('/login');

        $user = static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => $this->name]);
        $this->assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'brand-new-secret'));
        $this->assertTrue($user->isVerified());

        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/reset-password'); // already used
    }

    public function testALinkStopsWorkingWhenTheAddressChanges(): void
    {
        $this->ask($this->name . '@example.test');
        preg_match('~href="([^"]+)"~', $this->rendered(), $m);
        $link = html_entity_decode($m[1]);
        $this->client->request('GET', $link);
        $this->assertResponseIsSuccessful();

        // whoever can read the old mailbox must not get back in through it
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement('UPDATE `user` SET email = ? WHERE username = ?', [$this->name . '.new@example.test', $this->name]);
        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/reset-password');
    }

    public function testAnUnknownAddressGetsTheSameAnswerAndNoEmail(): void
    {
        $this->ask('nobody-' . $this->name . '@example.test');

        $this->assertQueuedEmailCount(0);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('main', 'If that address has an account');
    }

    public function testOneNetworkAddressCanOnlyAskThreeTimesAnHour(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->ask('nobody@example.test');
            $this->assertResponseRedirects();
        }

        $this->ask($this->name . '@example.test');

        $this->assertResponseStatusCodeSame(429);
        $this->assertSame(1, substr_count($this->client->getResponse()->getContent(), 'Too many requests'));
        $this->assertQueuedEmailCount(0);
    }

    public function testSwitchingIpv6AddressDoesNotStartANewCount(): void
    {
        $network = sprintf('2001:db8:%x:%x', random_int(0, 65535), random_int(0, 65535));
        foreach ([1, 2, 3, 4] as $i) {
            $this->client->setServerParameter('REMOTE_ADDR', "$network::$i");
            $this->ask('nobody@example.test');
        }

        $this->assertResponseStatusCodeSame(429);
    }

    public function testOneAccountGetsThreeEmailsAnHourWhoeverAsks(): void
    {
        foreach ([1, 2, 3, 4] as $i) {
            // a different network address and another spelling each time
            $this->client->setServerParameter('REMOTE_ADDR', sprintf('11.%d.%d.%d', $i, random_int(0, 255), random_int(0, 255)));
            $this->ask(($i % 2 ? $this->name : strtoupper($this->name)) . '@example.test');

            $this->assertResponseRedirects();
            $this->assertQueuedEmailCount($i < 4 ? 1 : 0);
        }
    }

    private function ask(string $email): void
    {
        $this->client->request('GET', '/reset-password');
        $this->client->submitForm('Send link', ['form[email]' => $email]);
    }

    private function rendered(): string
    {
        $message = $this->getMailerMessage();
        static::getContainer()->get('twig.mime_body_renderer')->render($message);

        return $message->getHtmlBody();
    }
}

<?php

namespace App\Tests\Controller;

use App\Entity\Categories;
use App\Entity\CollectionInvitation;
use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SharingControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private User $owner;
    private User $friend;
    private int $id;
    /** @var string[] */
    private array $names = [];
    /** @var int[] */
    private array $itemIds = [];

    protected function setUp(): void
    {
        // the sign-up limiter outlives the test run, so every run gets its own address
        $this->client = static::createClient([], ['REMOTE_ADDR' => sprintf('12.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(0, 255))]);
        $this->owner = $this->user();
        $this->friend = $this->user();

        $em = $this->em();
        $collection = (new Collections())->setOwner($em->getReference(User::class, $this->owner->getId()))->setName('Shared shelf')
            ->setCategory($em->getRepository(Categories::class)->findOneBy(['name' => 'Movies']));
        $em->persist($collection);
        $em->flush();
        $this->id = $collection->getId();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        if ($collection = $em->find(Collections::class, $this->id)) {
            $em->remove($collection);
            $em->flush();
        }
        foreach ($this->itemIds as $itemId) {
            $em->remove($em->find(Items::class, $itemId));
        }
        foreach ($this->names as $name) {
            if ($user = $em->getRepository(User::class)->findOneBy(['username' => $name])) {
                $em->remove($user);
            }
            $em->getConnection()->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . $name . '%']);
        }
        $em->flush();
        parent::tearDown();
    }

    public function testTheOwnerGivesAndTakesAccessByUsername(): void
    {
        $this->assertStatusFor($this->friend, 403);
        // the dialog stays shut until there is something to report
        $this->assertStatusFor($this->owner, 200);
        $this->assertSelectorExists('[data-dialog-open-value="false"] dialog[aria-label^="Share"]');

        $this->share('people', ['username' => $this->friend->getUsername(), 'role' => 'viewer']);
        $this->assertSelectorTextContains('dialog', 'is now a viewer');
        $this->assertSelectorExists('[data-dialog-open-value="true"]');
        $this->assertStatusFor($this->friend, 200);
        $this->assertSelectorNotExists('dialog[aria-label^="Share"]');

        // one role at a time
        $this->share('people', ['username' => $this->friend->getUsername(), 'role' => 'contributor']);
        $collection = $this->collection();
        $this->assertCount(1, $collection->getContributors());
        $this->assertCount(0, $collection->getViewers());

        $this->share('people/' . $this->friend->getId() . '/remove');
        $this->assertStatusFor($this->friend, 403);
    }

    public function testSomeoneSharedWithCanLeaveButNotManageSharingOrPublish(): void
    {
        $this->share('people', ['username' => $this->friend->getUsername(), 'role' => 'contributor']);
        $this->loginAs($this->friend);

        $this->client->request('POST', "/collections/{$this->id}/share/link", ['enabled' => '1']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', "/collections/{$this->id}/edit");
        $this->client->submitForm('Save changes', ['collections_form[name]' => 'Renamed']);
        $this->assertSame('Renamed', $this->collection()->getName());
        $form = $this->client->request('GET', "/collections/{$this->id}/edit")->selectButton('Save changes')->form();
        $values = $form->getPhpValues();
        $values['collections_form']['public'] = '1';
        $this->client->request('POST', "/collections/{$this->id}/edit", $values);
        $this->assertFalse($this->collection()->isPublic());

        $this->client->request('GET', "/collections/{$this->id}");
        $this->client->submitForm('Leave');
        $this->assertResponseRedirects();
        $this->client->request('GET', "/collections/{$this->id}");
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheSecretLinkWorksLoggedOutUntilItIsTurnedOff(): void
    {
        // one more than a page holds; the newest is listed first
        $em = $this->em();
        $items = [];
        for ($i = 0; $i < 61; ++$i) {
            $items[] = $item = (new Items())->setSource('test')->setExternalId('s' . bin2hex(random_bytes(6)))->setName($i === 60 ? 'Hidden gem' : "Filler $i");
            $em->persist($item);
            $em->persist((new CollectionItem())->setCollection($em->find(Collections::class, $this->id))->setItem($item));
        }
        $em->flush();
        $this->itemIds = array_map(static fn (Items $item) => $item->getId(), $items);

        $this->share('link', ['enabled' => '1']);
        $token = $this->collection()->getShareToken();
        $this->assertNotNull($token);

        $this->logout();
        $this->client->request('GET', "/shared/$token");
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        $this->assertSelectorTextContains('main', 'Hidden gem');
        $this->assertSelectorNotExists('main form[method="post"]');
        // searching stays on the link
        $this->assertSelectorExists("form[role=\"search\"][action=\"/shared/$token\"]");
        $this->client->request('GET', "/shared/$token?q=nothing");
        $this->assertSelectorTextContains('main', 'No item matches your search.');
        $this->client->request('GET', "/shared/$token?page=2");
        $this->assertSelectorExists("nav[aria-label=\"Pages\"] a[href=\"/shared/$token?page=1\"]");

        $this->loginAs($this->friend);
        $this->client->request('GET', "/shared/$token");
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('main', 'Hidden gem');
        $this->assertSelectorNotExists('dialog[aria-label^="Share"]');
        $this->assertSelectorNotExists('main form[method="post"]');
        $this->logout();
        $this->client->request('GET', "/collections/{$this->id}");
        $this->assertResponseRedirects();

        $this->loginAs($this->owner);
        $this->share('link', ['enabled' => '0']);
        $this->logout();
        $this->client->request('GET', "/shared/$token");
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAnInvitationWorksOnceAfterLoggingIn(): void
    {
        $path = $this->invite($this->friend->getUsername() . '@example.test', 'contributor');
        $this->logout();

        $this->client->request('GET', $path);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->client->submitForm('Log in', ['_username' => $this->friend->getUsername(), '_password' => 'secret-password']);
        $this->assertResponseRedirects('http://localhost' . $path);

        // looking does not use it up
        $this->client->followRedirect();
        $this->client->request('GET', $path);
        $this->client->submitForm('Accept');
        $this->assertResponseRedirects("/collections/{$this->id}");
        $this->assertCount(1, $this->collection()->getContributors());

        $this->client->request('GET', $path);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAnInvitationBringsANewUserBackAfterSigningUp(): void
    {
        $name = 'n' . bin2hex(random_bytes(6));
        $this->names[] = $name;
        $path = $this->invite($name . '@example.test', 'viewer');
        $this->logout();

        $this->client->request('GET', $path);
        $this->client->request('GET', '/register');
        $form = $this->client->getCrawler()->filter('form[name="registration_form"]')->form([
            'registration_form[username]' => $name,
            'registration_form[email]' => $name . '@example.test',
            'registration_form[plainPassword]' => 'secret-password',
        ]);
        if (isset($form['registration_form[agreeTerms]'])) {
            $form['registration_form[agreeTerms]']->tick();
        }
        $this->client->submit($form);

        $this->assertResponseRedirects('http://localhost' . $path);
    }

    public function testCancelledAndExpiredInvitationsAreDead(): void
    {
        $email = $this->friend->getUsername() . '@example.test';
        $cancelled = $this->invite($email, 'viewer');
        $invitation = $this->collection()->getInvitations()->first();
        $this->share('invitations/' . $invitation->getId() . '/cancel');
        $this->loginAs($this->friend);
        $this->client->request('GET', $cancelled);
        $this->assertResponseStatusCodeSame(404);

        $this->loginAs($this->owner);
        $expired = $this->invite($email, 'viewer');
        $this->em()->getConnection()->executeStatement('UPDATE collection_invitation SET expires_at = ? WHERE collection_id = ?', ['2000-01-01 00:00:00', $this->id]);
        $this->loginAs($this->friend);
        $this->client->request('GET', $expired);
        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorTextContains('h1', 'This invitation no longer works');
    }

    public function testAMistypedAddressIsRefusedNotAnError(): void
    {
        $this->share('invitations', ['email' => 'a..b@example.test', 'role' => 'viewer']);

        $this->assertSelectorTextContains('dialog', 'not a valid email address');
        $this->assertCount(0, $this->collection()->getInvitations());
    }

    public function testAnUnconfirmedOwnerCannotShareALinkOrInvite(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE `user` SET is_verified = 0 WHERE id = ?', [$this->owner->getId()]);

        $this->share('link', ['enabled' => '1']);
        $this->assertSelectorTextContains('dialog', 'Confirm your email address to share a link');
        $this->share('invitations', ['email' => 'x@example.test', 'role' => 'viewer']);
        $this->assertSelectorTextContains('dialog', 'Confirm your email address to send invitations');

        $this->assertNull($this->collection()->getShareToken());
        $this->assertCount(0, $this->collection()->getInvitations());
    }

    public function testSharedCollectionsAreListedOnTheProfile(): void
    {
        foreach (['viewer', 'contributor'] as $role) {
            $this->share('people', ['username' => $this->friend->getUsername(), 'role' => $role]);
            $this->loginAs($this->friend);
            $this->client->request('GET', '/user/' . $this->friend->getUsername());
            $this->assertSelectorTextContains('section[aria-label="Shared with me"]', 'Shared shelf');
        }

        $this->client->request('GET', "/collections/{$this->id}");
        $this->client->submitForm('Leave');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('section[aria-label="Shared with me"]');
    }

    public function testTheInvitationEmailCarriesNoFreeText(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE collections SET name = ? WHERE id = ?', ['Prize at evil.example', $this->id]);
        $email = $this->friend->getUsername() . '@example.test';

        $this->invite($email, 'viewer');
        $this->assertStringContainsString($this->owner->getUsername() . ' invited you', $this->getMailerMessage()->getHtmlBody());
        $this->assertStringNotContainsString('evil', $this->getMailerMessage()->getHtmlBody());

        $name = 'win at evil.example ' . bin2hex(random_bytes(4)); // allowed as a username
        $this->names[] = $name;
        $this->em()->getConnection()->executeStatement('UPDATE user SET username = ? WHERE id = ?', [$name, $this->owner->getId()]);
        $this->em()->clear();
        $this->invite($email, 'viewer');
        $this->assertStringContainsString('Someone invited you', $this->getMailerMessage()->getHtmlBody());
        $this->assertStringNotContainsString('evil', $this->getMailerMessage()->getHtmlBody());
    }

    /** Sends an invitation as the owner and returns the path in the queued email. */
    private function invite(string $email, string $role): string
    {
        $this->loginAs($this->owner);
        $this->share('invitations', ['email' => $email, 'role' => $role], follow: false);
        $this->assertQueuedEmailCount(1);
        $message = $this->getMailerMessage();
        static::getContainer()->get('twig.mime_body_renderer')->render($message);
        preg_match('~href="http://localhost(/invitations/[a-f0-9]{32})"~', $message->getHtmlBody(), $m);
        $this->assertNotEmpty($m);

        return $m[1];
    }

    /** Posts one of the owner's sharing forms, with the token the page carries. */
    private function share(string $action, array $data = [], bool $follow = true): void
    {
        $this->loginAs($this->owner);
        $token = $this->client->request('GET', "/collections/{$this->id}")->filter('dialog[aria-label^="Share"] input[name="_token"]')->attr('value');
        $this->client->request('POST', "/collections/{$this->id}/share/$action", $data + ['_token' => $token]);
        $this->assertResponseRedirects("/collections/{$this->id}");
        if ($follow) {
            $this->client->followRedirect();
        }
    }

    private function assertStatusFor(User $user, int $status): void
    {
        $this->loginAs($user);
        $this->client->request('GET', "/collections/{$this->id}");
        $this->assertResponseStatusCodeSame($status);
    }

    private function loginAs(User $user): void
    {
        $this->client->loginUser($this->em()->find(User::class, $user->getId()));
    }

    private function logout(): void
    {
        $this->client->getCookieJar()->clear();
    }

    private function collection(): Collections
    {
        $em = $this->em();
        $em->clear();

        return $em->find(Collections::class, $this->id);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function user(): User
    {
        $name = 's' . bin2hex(random_bytes(6));
        $this->names[] = $name;
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setIsVerified(true);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }
}

<?php

namespace App\Tests\Controller;

use App\Entity\Categories;
use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use App\Service\TmdbProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CollectionsControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Collections $collection;
    /** @var int[] */
    private array $userIds = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $me = $this->user();
        $this->collection = $this->collection($me, 'Mine');
        $this->client->loginUser($me);
    }

    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        foreach ($this->userIds as $id) {
            foreach ($em->getRepository(Collections::class)->findBy(['owner' => $id]) as $collection) {
                $em->remove($collection);
            }
            $em->remove($em->find(User::class, $id));
        }
        $em->flush();
        parent::tearDown();
    }

    public function testARejectedFormAnswers422SoTurboShowsIt(): void
    {
        foreach (['/collections/new', '/collections/' . $this->collection->getId() . '/edit'] as $url) {
            $this->client->request('GET', $url);
            $this->client->submitForm($url === '/collections/new' ? 'Create collection' : 'Save changes', ['collections_form[name]' => '']);

            $this->assertResponseStatusCodeSame(422);
        }
    }

    public function testAnUploadPhpRejectedIsAFormError(): void
    {
        $form = $this->client->request('GET', '/collections/new')->selectButton('Create collection')->form(['collections_form[name]' => 'Big']);
        // what PHP hands over for a file over upload_max_filesize: an error code and no temporary file
        $this->client->request('POST', '/collections/new', $form->getPhpValues(), [
            'collections_form' => ['coverUpload' => new UploadedFile('', 'big.jpg', null, \UPLOAD_ERR_INI_SIZE, true)],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('main', 'too large');
    }

    public function testAddingNothingReturnsToTheSearchWithAMessage(): void
    {
        $url = '/collections/' . $this->collection->getId() . '/items/import';
        $token = $this->client->request('GET', $url)->filter('#import-form input[name="_token"]')->attr('value');

        $this->client->request('POST', $url, ['_token' => $token]);

        $this->assertResponseRedirects($url);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('main', 'Tick at least one item');
    }

    public function testAProviderFailureWhileAddingAnswers422SoTurboShowsIt(): void
    {
        $this->client->disableReboot();
        static::getContainer()->set(TmdbProvider::class, new TmdbProvider(new MockHttpClient(new MockResponse('', ['http_code' => 500])), 'x'));
        $url = '/collections/' . $this->collection->getId() . '/items/import';
        $token = $this->client->request('GET', $url)->filter('#import-form input[name="_token"]')->attr('value');

        $this->client->request('POST', $url, ['_token' => $token, 'externalId' => ['movie:603']]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('main', 'TMDB could not be reached');
    }

    public function testEveryTickedItemIsAddedAndTooManyAreRefused(): void
    {
        $this->client->disableReboot();
        $tmdb = new MockHttpClient(static function (string $method, string $url): MockResponse {
            preg_match('~/movie/(\d+)~', $url, $m);

            return new MockResponse(json_encode(['id' => (int) $m[1], 'title' => 'Film ' . $m[1]]));
        });
        static::getContainer()->set(TmdbProvider::class, new TmdbProvider($tmdb, 'x'));
        $url = '/collections/' . $this->collection->getId() . '/items/import';
        $token = $this->client->request('GET', $url)->filter('#import-form input[name="_token"]')->attr('value');
        $ids = static fn (int $n) => array_map(static fn (int $i) => 'movie:' . (900000000 + $i), range(1, $n));

        $this->client->request('POST', $url, ['_token' => $token, 'externalId' => $ids(501)]);
        $this->assertResponseRedirects($url);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('main', 'at most 500');

        $this->client->request('POST', $url, ['_token' => $token, 'externalId' => $ids(25)]);
        $this->assertResponseRedirects('/collections/' . $this->collection->getId());
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $entries = $em->getRepository(CollectionItem::class)->findBy(['collection' => $this->collection->getId()]);
        $this->assertCount(25, $entries);

        // the catalog rows are shared and outlive the collection: take them out again
        foreach ($entries as $entry) {
            $em->remove($entry);
            $em->remove($entry->getItem());
        }
        $em->flush();
    }

    public function testSlowCatalogueCallsDoNotHoldTheSessionLock(): void
    {
        $this->client->disableReboot();
        $container = static::getContainer();
        $locked = [];
        $tmdb = new MockHttpClient(function () use ($container, &$locked): MockResponse {
            $locked[] = $container->get('request_stack')->getMainRequest()->getSession()->isStarted();

            return new MockResponse('', ['http_code' => 500]);
        });
        $container->set(TmdbProvider::class, new TmdbProvider($tmdb, 'x'));
        $url = '/collections/' . $this->collection->getId() . '/items/import';
        $token = $this->client->request('GET', $url)->filter('#import-form input[name="_token"]')->attr('value');

        $this->client->request('GET', $url, ['q' => 'alien']);
        $this->client->request('POST', $url, ['_token' => $token, 'externalId' => ['movie:603']]);

        $this->assertSame([false, false], $locked);
    }

    public function testTheCategoryIsFixedOnceTheCollectionHasItems(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $other = (new Categories())->setName('Other ' . bin2hex(random_bytes(4)))->setActive(true);
        $item = (new Items())->setName('Film')->setAttributes([]);
        $em->persist($other);
        $em->persist($item);
        $em->flush();
        [$otherId, $itemId, $movies, $id] = [$other->getId(), $item->getId(), $this->collection->getCategory()->getId(), $this->collection->getId()];
        $url = "/collections/$id/edit";
        // posts the raw values, as a crafted request would, whether or not the field is disabled
        $change = function () use ($url, $otherId): void {
            $values = $this->client->request('GET', $url)->selectButton('Save changes')->form()->getPhpValues();
            $values['collections_form']['category'] = (string) $otherId;
            $this->client->request('POST', $url, $values);
            $this->assertResponseRedirects();
        };
        $categoryNow = static fn () => static::getContainer()->get(EntityManagerInterface::class)->find(Collections::class, $id)->getCategory()->getId();

        try {
            $change();
            $this->assertSame($otherId, $categoryNow()); // empty: free to change

            $em = static::getContainer()->get(EntityManagerInterface::class);
            $collection = $em->find(Collections::class, $id);
            $collection->setCategory($em->find(Categories::class, $movies));
            $em->persist((new CollectionItem())->setCollection($collection)->setItem($em->find(Items::class, $itemId)));
            $em->flush();
            $em->clear();

            $change();
            $this->assertSame($movies, $categoryNow());
        } finally {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $collection = $em->find(Collections::class, $id);
            $collection->setCategory($em->find(Categories::class, $movies));
            foreach ($collection->getEntries() as $entry) {
                $em->remove($entry);
            }
            $em->remove($em->find(Items::class, $itemId));
            $em->remove($em->find(Categories::class, $otherId));
            $em->flush();
        }
    }

    public function testSearchTakesLikeWildcardsLiterally(): void
    {
        $other = $this->user();
        $this->collection($other, '50% off_now!');
        $this->collection($other, '50 offXnow');

        foreach (['50%', 'off_', 'now!'] as $q) {
            $this->client->request('GET', '/browse', ['q' => $q]);

            $this->assertSelectorTextContains('main', '50% off_now!', $q);
            $this->assertSelectorTextNotContains('main', '50 offXnow', $q);
        }
    }

    private function user(): User
    {
        $name = 't' . bin2hex(random_bytes(6));
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setPassword('x')->setIsVerified(true);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $this->userIds[] = $user->getId();

        return $user;
    }

    private function collection(User $owner, string $name): Collections
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $category = $em->getRepository(Categories::class)->findOneBy(['name' => 'Movies']);
        $collection = (new Collections())->setOwner($em->getReference(User::class, $owner->getId()))->setName($name)->setCategory($category)->setPublic(true);
        $em->persist($collection);
        $em->flush();

        return $collection;
    }
}

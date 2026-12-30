<?php

namespace App\Tests\Service;

use App\Entity\Categories;
use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Entity\User;
use App\Repository\CollectionItemRepository;
use App\Service\BggProvider;
use App\Service\CollectionUpdateChecker;
use App\Service\GoogleBooksProvider;
use App\Service\HardcoverProvider;
use App\Service\IgdbProvider;
use App\Service\TmdbProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class CollectionUpdateCheckerTest extends TestCase
{
    private function entry(string $category, string $source, string $externalId, array $attributes): CollectionItem
    {
        $collection = (new Collections())->setName($category)->setCategory((new Categories())->setName($category)->setActive(true));
        $item = (new Items())->setName('old')->setSource($source)->setExternalId($externalId)->setAttributes($attributes)->setCheckedAt(null);
        if (isset($attributes['volume'])) {
            $item->setName($attributes['series'] . ' - Tome ' . $attributes['volume']);
        }

        return (new CollectionItem())->setCollection($collection)->setItem($item);
    }

    /** @param CollectionItem[] $entries */
    private function check(array $entries, array $response, int $status = 200): array
    {
        $repo = $this->createStub(CollectionItemRepository::class);
        $repo->method('editableBy')->willReturn($entries);
        $repo->method('findBy')->willReturnCallback(fn (array $by) => array_values(array_filter($entries, fn (CollectionItem $e) => $e->getItem() === $by['item'])));
        $http = new MockHttpClient(fn () => new MockResponse(json_encode($response), ['http_code' => $status]));
        $cache = new ArrayAdapter();
        $books = new GoogleBooksProvider($http, $cache, new HardcoverProvider($http, $cache, ''), '', new RateLimiterFactory(['id' => 'gb', 'policy' => 'no_limit'], new InMemoryStorage()), $this->createStub(Security::class));

        return (new CollectionUpdateChecker($repo, $this->createStub(EntityManagerInterface::class), $cache, new NullLogger(), new TmdbProvider($http, 't'), new IgdbProvider($http, $cache, 'i', 's'), new BggProvider($http, 't'), $books))->check(new User());
    }

    private function season(int $number, int $episodes): array
    {
        return ['type' => 'tv', 'season_number' => $number, 'season_list' => [['number' => $number, 'name' => "Season $number", 'episodes' => $episodes]]];
    }

    private function show(array ...$seasons): array
    {
        return ['id' => 1, 'name' => 'Show', 'seasons' => array_map(static fn (array $s) => ['season_number' => $s[0], 'name' => "Season $s[0]", 'episode_count' => $s[1], 'air_date' => $s[2]], $seasons)];
    }

    public function testAGrownSeasonIsNoLongerWatchedAndAShrunkOneLosesItsExtraTicks(): void
    {
        $grown = $this->entry('TV Shows', 'tmdb', 'tv:1:s1', $this->season(1, 8));
        $grown->applyStatus('watched');
        $shrunk = $this->entry('TV Shows', 'tmdb', 'tv:1:s2', $this->season(2, 10));
        $shrunk->applyStatus('watched');
        $wanted = $this->entry('TV Shows', 'tmdb', 'tv:1:s3', $this->season(3, 5));
        $wanted->applyStatus('want');

        $result = $this->check([$grown, $shrunk, $wanted], $this->show([1, 10, '2000-01-01'], [2, 8, '2000-01-01'], [3, 6, '2000-01-01']));

        $this->assertSame([null, 8, 10], [$grown->getStatus(), $grown->getWatchedTotal(), $grown->getEpisodeTotal()]);
        $this->assertSame(['watched', 8, 8], [$shrunk->getStatus(), $shrunk->getWatchedTotal(), $shrunk->getEpisodeTotal()]);
        $this->assertSame('want', $wanted->getStatus());
        $this->assertContains(['label' => 'Episodes', 'from' => '8', 'to' => '10'], $result['updated'][0]['changes']);
    }

    public function testOnlyAiredSeasonsAfterTheNewestOwnedOneAreNew(): void
    {
        $result = $this->check(
            [$this->entry('TV Shows', 'tmdb', 'tv:1:s2', $this->season(2, 6))],
            $this->show([1, 6, '2000-01-01'], [2, 6, '2001-01-01'], [3, 6, '2002-01-01'], [4, 6, '2999-01-01'], [5, 6, null]),
        );

        $this->assertSame(['Show — Season 3'], array_column($result['releases'], 'name'));
    }

    public function testTheOlderCombinedItemGetsTheNewSeasonListAndNoNewSeasonNotice(): void
    {
        $entry = $this->entry('TV Shows', 'tmdb', 'tv:1', $this->season(1, 6));

        $result = $this->check([$entry], $this->show([1, 6, '2000-01-01'], [2, 7, '2001-01-01']));

        $this->assertSame(13, $entry->getEpisodeTotal());
        $this->assertSame([], $result['releases']);
    }

    public function testAnOutageLeavesTheCheckIncompleteButARemovedShowDoesNot(): void
    {
        $entry = $this->entry('TV Shows', 'tmdb', 'tv:1:s1', $this->season(1, 6));

        $this->assertFalse($this->check([$entry], [], 500)['complete']);
        $this->assertTrue($this->check([$entry], [], 404)['complete']);
    }

    public function testOnlyVolumesAfterTheNewestOwnedOneAreNewAndAFailedLookupIsRetried(): void
    {
        $entry = $this->entry('Comics & Manga', 'googlebooks', 'book:v2', ['type' => 'book', 'series' => 'Saga', 'volume' => 2, 'language' => 'fr']);
        $volume = static fn (int $n, string $year = '2020') => ['id' => "v$n", 'volumeInfo' => ['title' => "Saga - Tome $n", 'publishedDate' => $year, 'language' => 'fr']];

        $this->assertFalse($this->check([$entry], [], 500)['complete']);
        $this->assertTrue($entry->getItem()->isCheckDue());

        // one response serves both the series search and the single volume
        $result = $this->check([$entry], $volume(2) + ['items' => [$volume(1), $volume(2), $volume(3), $volume(4, '2999')]]);

        $this->assertSame(['Saga - Tome 3'], array_column($result['releases'], 'name'));
        $this->assertSame('Saga', $result['releases'][0]['query']);
    }

    public function testNewBooksOfANovelSeriesAreLookedForInTheLanguageOwned(): void
    {
        $asked = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$asked) {
            if (!str_contains($url, 'hardcover')) {
                return new MockResponse('{"id": "v2", "volumeInfo": {"title": "Saga - Tome 2"}, "items": []}');
            }
            $body = json_decode($options['body'], true);
            if (str_contains($body['query'], 'search(')) {
                return new MockResponse(json_encode(['data' => ['search' => ['results' => ['hits' => [['document' => ['id' => '9', 'name' => 'Saga', 'primary_books_count' => 3]]]]]]]));
            }
            $asked[] = $body['variables']['l'];

            return new MockResponse(json_encode(['data' => ['series_by_pk' => ['name' => 'Saga'], 'book_series' => []]]));
        });
        $entry = $this->entry('Books', 'googlebooks', 'book:v2', ['type' => 'book', 'series' => 'Saga', 'volume' => 2, 'language' => 'fr']);
        $repo = $this->createStub(CollectionItemRepository::class);
        $repo->method('editableBy')->willReturn([$entry]);
        $cache = new ArrayAdapter();
        $books = new GoogleBooksProvider($http, $cache, new HardcoverProvider($http, $cache, 't'), '', new RateLimiterFactory(['id' => 'gb', 'policy' => 'no_limit'], new InMemoryStorage()), $this->createStub(Security::class));

        (new CollectionUpdateChecker($repo, $this->createStub(EntityManagerInterface::class), $cache, new NullLogger(), new TmdbProvider($http, 't'), new IgdbProvider($http, $cache, 'i', 's'), new BggProvider($http, 't'), $books))->check(new User());

        $this->assertSame('fr', $asked[0]);
    }

    public function testOnlyTheNextVolumesAreLookedUpAndAOneVolumeGapIsPassed(): void
    {
        $asked = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$asked) {
            preg_match('/Tome (\d+)/', rawurldecode($url), $m);
            $asked[] = $n = (int) $m[1];
            $items = \in_array($n, [106, 108], true) ? [['id' => "v$n", 'volumeInfo' => ['title' => "Saga - Tome $n"]]] : [];

            return new MockResponse(json_encode(['items' => $items]));
        });
        $cache = new ArrayAdapter();
        $books = new GoogleBooksProvider($http, $cache, new HardcoverProvider($http, $cache, ''), '', new RateLimiterFactory(['id' => 'gb', 'policy' => 'no_limit'], new InMemoryStorage()), $this->createStub(Security::class));

        $found = $books->nextVolumes('Saga', 'fr', 105, 'Saga - Tome 105: A subtitle');

        $this->assertSame(['book:v106', 'book:v108'], array_column($found, 'externalId'));
        $this->assertSame(range(106, 117), $asked); // 112 to 117 are all missing: the end
        $this->assertNull($books->nextVolumes('Saga', 'fr', 1, 'No number here'));
    }

    public function testItemsCheckedInTheLast24HoursAreLeftAlone(): void
    {
        $tv = $this->entry('TV Shows', 'tmdb', 'tv:1:s1', $this->season(1, 6));
        $book = $this->entry('Books', 'googlebooks', 'book:abc', ['type' => 'book']);
        $tv->getItem()->setCheckedAt(new \DateTimeImmutable('-23 hours'));
        $book->getItem()->setCheckedAt(new \DateTimeImmutable('-23 hours'));

        // any request would fail the check: the response is a 500
        $this->assertSame(['updated' => [], 'releases' => [], 'complete' => true], $this->check([$tv, $book], [], 500));

        // books are refreshed monthly, not daily
        $book->getItem()->setCheckedAt(new \DateTimeImmutable('-29 days'));
        $this->assertSame(['updated' => [], 'releases' => [], 'complete' => true], $this->check([$book], [], 500));

        $book->getItem()->setCheckedAt(new \DateTimeImmutable('-31 days'));
        $this->check([$book], ['id' => 'abc', 'volumeInfo' => ['title' => 'New']]);
        $this->assertFalse($book->getItem()->isCheckDue());
    }

    public function testASeriesIsLookedUpForNewVolumesOnceAWeek(): void
    {
        $entry = $this->entry('Comics & Manga', 'googlebooks', 'book:v2', ['type' => 'book', 'series' => 'Saga', 'volume' => 2, 'language' => 'fr']);

        // any request would fail the check: the response is a 500
        $entry->getItem()->setCheckedAt(new \DateTimeImmutable('-6 days'));
        $this->assertTrue($this->check([$entry], [], 500)['complete']);

        $entry->getItem()->setCheckedAt(new \DateTimeImmutable('-8 days'));
        $this->assertFalse($this->check([$entry], [], 500)['complete']);
    }

    public function testOnlyFiftyBooksAreRefreshedInOneRunAndTheRestStayDue(): void
    {
        $books = array_map(fn (int $i) => $this->entry('Books', 'googlebooks', "book:b$i", ['type' => 'book']), range(1, 60));

        $result = $this->check($books, ['id' => 'other', 'volumeInfo' => ['title' => 'x']]);

        $this->assertCount(10, array_filter($books, static fn (CollectionItem $e) => $e->getItem()->isCheckDue()));
        $this->assertTrue($result['complete']); // otherwise the overview would repeat the check straight away
    }

    public function testRefreshingABookKeepsItsSeriesAndAnythingTheProviderNoLongerGives(): void
    {
        $entry = $this->entry('Books', 'googlebooks', 'book:abc', ['type' => 'book', 'series' => 'Saga', 'volume' => 2, 'isbn' => '9780000000000']);

        $result = $this->check([$entry], ['id' => 'abc', 'volumeInfo' => ['title' => 'New title', 'publishedDate' => '2020']]);

        $attributes = $entry->getItem()->getAttributes();
        $this->assertSame(['New title'], array_column($result['updated'], 'name'));
        $this->assertSame(
            [['label' => 'Title', 'from' => 'Saga - Tome 2', 'to' => 'New title'], ['label' => 'Year', 'from' => null, 'to' => '2020']],
            \array_slice($result['updated'][0]['changes'], 0, 2),
        );
        $this->assertSame(['Saga', 2, '9780000000000', '2020'], [$attributes['series'], $attributes['volume'], $attributes['isbn'], $attributes['year']]);
    }
}

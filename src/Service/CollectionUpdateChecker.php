<?php

namespace App\Service;

use App\Entity\Items;
use App\Entity\User;
use App\Repository\CollectionItemRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * Re-fetches the items of a user's collections from their providers, saves what changed, and reports TV seasons and
 * book or manga volumes numbered after the newest one a collection holds. It never adds anything to a collection.
 *
 * Only items not checked for 24 hours are re-fetched.
 *
 * shortcut: runs inside a web request, so it stops after BUDGET seconds; the next login carries on. Move it to a scheduled command if collections outgrow that.
 */
final class CollectionUpdateChecker
{
    private const BUDGET = 15; // seconds
    private const BOOKS_PER_RUN = 50;

    public function __construct(
        private CollectionItemRepository $entries,
        private EntityManagerInterface $em,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
        private TmdbProvider $tmdb,
        private IgdbProvider $igdb,
        private BggProvider $bgg,
        private GoogleBooksProvider $books,
    ) {
    }

    public static function resultKey(User $user): string
    {
        return 'collection_updates_' . $user->getId();
    }

    /**
     * @return array{updated: list<array{name: string, changes: list<array{label: string, from: ?string, to: ?string}>}>, releases: list<array{collectionId: ?int, collection: ?string, name: string, externalId: string, source: string, query: string}>, complete: bool}
     */
    public function check(User $user): array
    {
        $deadline = microtime(true) + self::BUDGET;
        $shows = [];   // show id => external id => item
        $owned = [];   // collection => show id => [collection, season numbers]
        $others = [];  // source => external id => item
        $series = [];  // collection and series => the volumes it holds
        foreach ($this->entries->editableBy($user) as $entry) {
            $item = $entry->getItem();
            $id = (string) $item->getExternalId();
            if ($item->getSource() === TmdbProvider::SOURCE && preg_match('/^tv:(\d+)(?::s(\d+))?$/', $id, $m)) {
                $shows[$m[1]][$id] = $item;
                $collection = $entry->getCollection();
                if ($collection->getImportType() === 'tv') {
                    $owned[spl_object_id($collection)][$m[1]] ??= [$collection, []];
                    // 0 = the older combined item, which holds the whole show
                    $owned[spl_object_id($collection)][$m[1]][1][] = (int) ($m[2] ?? 0);
                }
            } elseif ($item->getSource() !== null && $id !== '') {
                $others[$item->getSource()][$id] = $item;
                $collection = $entry->getCollection();
                ['series' => $name, 'volume' => $volume, 'language' => $language] = ($item->getAttributes() ?? []) + ['series' => null, 'volume' => null, 'language' => null];
                if ($item->getSource() === GoogleBooksProvider::SOURCE && $name !== null && $volume !== null
                    && \in_array($collection->getImportType(), ['book', 'comic'], true)) {
                    $key = spl_object_id($collection) . '|' . $language . '|' . mb_strtolower($name);
                    $series[$key] ??= ['collection' => $collection, 'name' => $name, 'language' => $language, 'volumes' => [], 'items' => []];
                    $series[$key]['volumes'][] = $volume;
                    $series[$key]['items'][$id] = $item;
                }
            }
        }

        $updated = [];
        $releases = [];
        $complete = true;

        foreach ($shows as $showId => $items) {
            if (microtime(true) > $deadline) {
                $complete = false;
                break;
            }
            $cached = $this->cache->getItem('tmdb_show_' . $showId);
            if (!$cached->isHit()) {
                if (!array_filter($items, static fn (Items $item) => $item->isCheckDue())) {
                    continue;
                }
                try {
                    $this->cache->save($cached->set($this->tmdb->seasonsOf((int) $showId))->expiresAfter(86400));
                } catch (HttpClientException $e) {
                    $this->logger->warning('Update check failed for TMDB show {id}.', ['id' => $showId, 'exception' => $e]);
                    $complete = $complete && $this->isGone($e);
                    continue;
                }
            }
            $found = $cached->get();
            $byId = array_column($found, null, 'externalId');
            foreach ($items as $externalId => $item) {
                if (isset($byId[$externalId])) {
                    $this->refresh($item, $byId[$externalId], $updated);
                } elseif ($externalId === "tv:$showId" && $found) {
                    $list = array_merge(...array_map(static fn (array $s) => $s['attributes']['season_list'], $found));
                    $this->refresh($item, ['name' => $item->getName(), 'attributes' => ['season_list' => $list]], $updated);
                }
            }
            foreach ($items as $item) {
                if ($item->isCheckDue()) {
                    $item->setCheckedAt(new \DateTimeImmutable());
                }
            }
            foreach ($owned as $byShow) {
                [$collection, $numbers] = $byShow[$showId] ?? [null, []];
                if ($collection === null || \in_array(0, $numbers, true)) {
                    continue;
                }
                foreach ($found as $season) {
                    if ($season['attributes']['season_number'] > max($numbers) && $season['airDate'] !== null && $season['airDate'] <= date('Y-m-d')) {
                        $releases[] = ['collectionId' => $collection->getId(), 'collection' => $collection->getName(), 'name' => $season['name'], 'externalId' => $season['externalId'],
                            'source' => TmdbProvider::SOURCE, 'query' => explode(' — ', $season['name'])[0]];
                    }
                }
            }
        }
        $this->em->flush();

        $unchecked = []; // items of a series that could not be looked up: left due, so the next run tries again
        foreach ($series as ['collection' => $collection, 'name' => $name, 'language' => $language, 'volumes' => $numbers, 'items' => $items]) {
            $newest = max($numbers);
            $sample = array_find($items, static fn (Items $item) => $item->getAttributes()['volume'] == $newest)->getName();
            // the lookup starts after the newest volume owned, so that is part of the key
            $cached = $this->cache->getItem('series_' . sha1($collection->getImportType() . '|' . $language . '|' . mb_strtolower($name) . '|' . $newest));
            if (!$cached->isHit()) {
                // weekly: each look costs several requests of the small Google Books quota
                if (!array_filter($items, static fn (Items $item) => $item->isCheckDue('7 days'))) {
                    continue;
                }
                if (microtime(true) > $deadline) {
                    $complete = false;
                    $unchecked += $items;
                    continue;
                }
                try {
                    $this->cache->save($cached->set($this->volumesOf($collection->getImportType(), $name, $language, (int) $newest, $sample))->expiresAfter(7 * 86400));
                } catch (HttpClientException $e) {
                    $this->logger->warning('Update check failed for the series {series}.', ['series' => $name, 'exception' => $e]);
                    $complete = false;
                    $unchecked += $items;
                    continue;
                }
            }
            foreach ($cached->get() as $volume) {
                $number = $volume['attributes']['volume'] ?? null;
                // a later year is a pre-order, not out yet
                if ($number !== null && $number > $newest && !isset($items[$volume['externalId']]) && (int) ($volume['attributes']['year'] ?? 0) <= (int) date('Y')) {
                    $releases[] = ['collectionId' => $collection->getId(), 'collection' => $collection->getName(), 'name' => $volume['name'], 'externalId' => $volume['externalId'],
                        'source' => GoogleBooksProvider::SOURCE, 'query' => $name];
                }
            }
        }

        foreach ($others as $source => $items) {
            [$api, $size] = match ($source) {
                TmdbProvider::SOURCE => [$this->tmdb, 1], // movies: one request each, and a removed one only fails itself
                IgdbProvider::SOURCE => [$this->igdb, 20],
                BggProvider::SOURCE => [$this->bgg, 20], // BGG takes no more than 20 ids
                GoogleBooksProvider::SOURCE => [$this->books, 10],
                default => [null, 1],
            };
            if ($api === null) {
                continue;
            }
            // a book is one Google request each, out of the user's daily budget, and its record rarely changes
            $age = $source === GoogleBooksProvider::SOURCE ? '30 days' : '24 hours';
            $due = array_filter($items, static fn (Items $item, string|int $id) => $item->isCheckDue($age) && !isset($unchecked[$id]), \ARRAY_FILTER_USE_BOTH);
            if ($source === GoogleBooksProvider::SOURCE) {
                $due = \array_slice($due, 0, self::BOOKS_PER_RUN, true); // the rest stay due for a later run
            }
            foreach (array_chunk($due, $size, true) as $chunk) {
                if (microtime(true) > $deadline) {
                    $complete = false;
                    break 2;
                }
                try {
                    foreach ($api->fetchMany(array_map('strval', array_keys($chunk))) as $data) {
                        if (isset($chunk[$data['externalId']])) {
                            $this->refresh($chunk[$data['externalId']], $data, $updated);
                        }
                    }
                } catch (HttpClientException $e) {
                    $this->logger->warning('Update check failed for {source}.', ['source' => $source, 'exception' => $e]);
                    $complete = $complete && $this->isGone($e);
                    continue;
                }
                foreach ($chunk as $item) {
                    $item->setCheckedAt(new \DateTimeImmutable());
                }
                $this->em->flush();
            }
        }

        return ['updated' => $updated, 'releases' => $releases, 'complete' => $complete];
    }

    /**
     * The volumes that may be newer than $newest. Novel series are asked to Hardcover first, as at import, which lists the
     * whole series; anything it doesn't know by that exact name (and every manga) is recognised from the titles on Google
     * Books, where only the next numbers are looked up.
     */
    private function volumesOf(string $type, string $name, ?string $language, int $newest, string $sample): array
    {
        // in the language of the books owned, whatever the profile says now
        $editions = $language ?? array_key_first(HardcoverProvider::LANGUAGES);
        if ($type === 'book' && isset(HardcoverProvider::LANGUAGES[$editions])) {
            $key = array_find($this->books->novelSeriesIn($name, $editions), static fn (array $s) => mb_strtolower($s['name']) === mb_strtolower($name))['key'] ?? null;
            if ($key !== null) {
                return $this->books->seriesVolumes($key)['volumes'];
            }
        }

        return $this->books->nextVolumes($name, $language, $newest, $sample)
            ?? $this->books->seriesVolumes($this->books->seriesKey($name, $language))['volumes'];
    }

    /**
     * What differs, for display: old and new value where they are short enough to compare, otherwise just the field.
     *
     * @return list<array{label: string, from: ?string, to: ?string}>
     */
    private function changes(array $old, array $new): array
    {
        $episodes = static fn (array $a) => $a['episodes'] ?? (array_sum(array_column($a['season_list'] ?? [], 'episodes')) ?: null);
        $old['episodes'] = $episodes($old);
        $new['episodes'] = $episodes($new);

        $changes = [];
        foreach (['name' => 'Title', 'poster' => 'Poster', 'episodes' => 'Episodes', 'year' => 'Year', 'platforms' => 'Platforms'] as $key => $label) {
            if (($old[$key] ?? null) != ($new[$key] ?? null)) {
                [$from, $to] = array_map(static fn ($v) => $v === null ? null : implode(', ', (array) $v), [$old[$key] ?? null, $new[$key] ?? null]);
                $changes[] = ['label' => $label, 'from' => $from, 'to' => $to];
            }
            unset($old[$key], $new[$key]);
        }
        unset($old['season_list'], $new['season_list']); // told by the episode count
        foreach ($new as $key => $value) {
            if ($value != ($old[$key] ?? null)) {
                $changes[] = ['label' => $key === 'overview' ? 'Description' : ucfirst(str_replace('_', ' ', $key)), 'from' => null, 'to' => null];
            }
        }

        return $changes ?: [['label' => 'Season details', 'from' => null, 'to' => null]];
    }

    /** A 404 won't get better by retrying soon; anything else (outage, rate limit, bad token) might. */
    private function isGone(HttpClientException $e): bool
    {
        return $e instanceof HttpExceptionInterface && $e->getResponse()->getStatusCode() === 404;
    }

    /**
     * Takes over what the provider now says. A value it no longer gives is kept, and so are a book's series and volume,
     * which may come from Hardcover rather than from the book itself.
     *
     * @param array{name: string, attributes: array<string, mixed>} $data
     * @param list<array{name: string, changes: array}> $updated the items that changed, and how
     */
    private function refresh(Items $item, array $data, array &$updated): void
    {
        $old = $item->getAttributes() ?? [];
        $new = array_filter($data['attributes'], static fn ($v) => $v !== null);
        $new = array_merge($old, $new, array_filter(['series' => $old['series'] ?? null, 'volume' => $old['volume'] ?? null], static fn ($v) => $v !== null));
        $name = $data['name'] !== '' ? $data['name'] : $item->getName();

        // loose comparison on purpose: MySQL JSON columns don't keep the key order
        if ($new == $old && $name === $item->getName()) {
            return;
        }
        $seasonsChanged = ($new['season_list'] ?? null) != ($old['season_list'] ?? null);
        $updated[] = ['name' => $name, 'changes' => $this->changes(['name' => $item->getName()] + $old, ['name' => $name] + $new)];
        $item->setName($name)->setAttributes($new);

        if ($seasonsChanged) {
            // the item is shared, so this covers everyone's entries, not only this user's
            foreach ($this->entries->findBy(['item' => $item]) as $entry) {
                $entry->syncWithSeasons();
            }
        }
    }
}

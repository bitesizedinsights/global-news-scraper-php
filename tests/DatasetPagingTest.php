<?php

declare(strict_types=1);

use GlobalNewsScraper\Client;
use GlobalNewsScraper\Collector;
use GlobalNewsScraper\Config;
use GlobalNewsScraper\DTO\Run;
use GlobalNewsScraper\Exception\ApiException;
use GlobalNewsScraper\RunStatus;
use GlobalNewsScraper\Source;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * @param  array<mixed>  $queue
 * @param  array<int, array<string, mixed>>  $history
 */
function pagingClient(array $queue, array &$history = [], ?Config $config = null): Client
{
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));

    return (new Client(
        $config ?? new Config(maxRetries: 0),
        new HttpClient(['handler' => $stack]),
        static function (): void {},
    ))->setApifyKey('test-token');
}

/** A page of the items `$from` to `$from + $count - 1`, with the pagination headers given. */
function page(int $from, int $count, ?int $total = null, ?int $limit = null): Response
{
    $items = [];

    for ($i = $from; $i < $from + $count; $i++) {
        $items[] = ['url' => "https://a.test/{$i}"] + loadFixture('article_minimal');
    }

    $headers = array_filter(
        ['X-Apify-Pagination-Total' => $total, 'X-Apify-Pagination-Limit' => $limit],
        static fn (?int $value): bool => $value !== null,
    );

    return jsonResponse(200, $items, array_map(strval(...), $headers));
}

function finishedRun(): Run
{
    return new Run(Collector::Us, 'abc123', RunStatus::Succeeded, 'ds1');
}

/**
 * @param  array<int, array<string, mixed>>  $history
 * @return list<string>
 */
function pageQueries(array $history): array
{
    return array_values(array_map(
        static fn (array $entry): string => $entry['request']->getUri()->getQuery(),
        array_filter(
            $history,
            static fn (array $entry): bool => str_ends_with($entry['request']->getUri()->getPath(), '/items'),
        ),
    ));
}

/** @return list<string> */
function offsetQueries(int ...$offsets): array
{
    return array_map(
        static fn (int $offset): string => "format=json&offset={$offset}&limit=1000",
        array_values($offsets),
    );
}

/** @return list<string> */
function itemUrls(int ...$ranges): array
{
    $urls = [];

    foreach (array_chunk($ranges, 2) as [$from, $to]) {
        foreach (range($from, $to) as $i) {
            $urls[] = "https://a.test/{$i}";
        }
    }

    return $urls;
}

test('results read a large dataset in pages, complete and in order', function () {
    $history = [];
    $client = pagingClient([page(0, 1000, 2500), page(1000, 1000, 2500), page(2000, 500, 2500)], $history);

    $result = $client->results(finishedRun());

    expect($result->isComplete())->toBeTrue()
        ->and($result->entries->pluck('url')->all())->toBe(itemUrls(0, 2499))
        ->and(pageQueries($history))->toBe(offsetQueries(0, 1000, 2000));
});

test('scrape reads the dataset of its run in pages', function () {
    $history = [];
    $client = pagingClient([
        jsonResponse(201, ['data' => ['id' => 'abc123', 'status' => 'SUCCEEDED', 'defaultDatasetId' => 'ds1']]),
        page(0, 1000, 1001),
        page(1000, 1, 1001),
    ], $history);

    $result = $client->scrape(Source::WashingtonPost, limit: 0);

    expect($result->entries->pluck('url')->all())->toBe(itemUrls(0, 1000))
        ->and(pageQueries($history))->toBe(offsetQueries(0, 1000));
});

test('a short or empty page does not end the read while the total reaches further', function (int $count) {
    $history = [];
    $client = pagingClient([page(0, $count, 1500), page(1000, 500, 1500)], $history);

    $result = $client->results(finishedRun());
    $expected = $count === 0 ? itemUrls(1000, 1499) : itemUrls(0, $count - 1, 1000, 1499);

    // The offset advances by the requested window, not by the items received
    expect($result->entries->pluck('url')->all())->toBe($expected)
        ->and(pageQueries($history))->toBe(offsetQueries(0, 1000));
})->with([990, 0]);

test('a full page is followed by another one even when the total says it was the last', function (?int $total) {
    $history = [];
    $client = pagingClient([page(0, 1000, $total), page(1000, 0, $total)], $history);

    $result = $client->results(finishedRun());

    expect($result->entries)->toHaveCount(1000)
        ->and(pageQueries($history))->toBe(offsetQueries(0, 1000));
})->with(['exact total' => 1000, 'no pagination header' => null]);

test('items beyond a lagging total are read after a full page', function () {
    $client = pagingClient([page(0, 1000, 900), page(1000, 20, 900)]);

    expect($client->results(finishedRun())->entries)->toHaveCount(1020);
});

test('without a total a short page ends the read', function () {
    $history = [];
    $client = pagingClient([page(0, 1000), page(1000, 20)], $history);

    expect($client->results(finishedRun())->entries)->toHaveCount(1020)
        ->and(pageQueries($history))->toBe(offsetQueries(0, 1000));
});

test('a limit lowered by Apify sets the offset step and skips nothing', function () {
    $history = [];
    $client = pagingClient([page(0, 500, 700, 500), page(500, 200, 700, 500)], $history);

    $result = $client->results(finishedRun());

    expect($result->entries->pluck('url')->all())->toBe(itemUrls(0, 699))
        ->and(pageQueries($history))->toBe(offsetQueries(0, 500));
});

test('a failed later page is retried alone, without duplicates', function () {
    $history = [];
    $client = pagingClient(
        [page(0, 1000, 1200), new Response(502), page(1000, 200, 1200)],
        $history,
        new Config(maxRetries: 1, retryBaseDelay: 0.0),
    );

    $result = $client->results(finishedRun());

    expect($result->entries->pluck('url')->all())->toBe(itemUrls(0, 1199))
        ->and(pageQueries($history))->toBe(offsetQueries(0, 1000, 1000));
});

test('a later page that cannot be read fails the run without partial articles', function () {
    $client = pagingClient([page(0, 1000, 1200), new Response(404, [], '{}')]);

    $result = $client->results(finishedRun());

    expect($result->entries)->toBeEmpty()
        ->and($result->errors->first()->message)->toBe('Apify API request failed (HTTP 404)')
        ->and($result->errors->first()->runId)->toBe('abc123');
});

test('an invalid item of a later page is reported with its position in the dataset', function () {
    $client = pagingClient([page(0, 1000, 1001), jsonResponse(200, [['url' => 5]])]);

    expect($client->results(finishedRun())->errors->first()->message)
        ->toStartWith('Invalid dataset item at index 1000: ');
});

test('no further page is requested once the deadline has passed', function () {
    $history = [];
    $client = pagingClient([page(0, 1000, 1200), page(1000, 200, 1200)], $history);
    // The deadline of a public call is at least 30 seconds ahead, so a passed one is given to the reader directly
    $read = new ReflectionMethod($client, 'readDataset');

    expect(fn () => $read->invoke($client, Collector::Us, 'ds1', microtime(true) - 1, 'abc123')->wait())
        ->toThrow(ApiException::class, 'Reading the dataset did not finish in time')
        ->and($history)->toHaveCount(1);
});

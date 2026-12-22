<?php

declare(strict_types=1);

use Saloon\Http\Response;
use GuzzleHttp\Promise\Create;
use Saloon\Http\PendingRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectionException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Tests\Fixtures\Requests\UserRequest;
use Saloon\Tests\Fixtures\Requests\ErrorRequest;
use Saloon\Tests\Fixtures\Connectors\TestConnector;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Tests\Fixtures\Connectors\InvalidConnectionConnector;

test('you can create a pool on a connector', function () {
    $connector = new TestConnector;
    $successCount = 0;
    $errorCount = 0;

    $pool = $connector->pool([
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new ErrorRequest,
    ]);

    $pool->setConcurrency(6);

    $pool->withResponseHandler(function (Response $response) use (&$successCount) {
        expect($response)->toBeInstanceOf(Response::class);
        expect($response->json())->toEqual([
            'name' => 'Sammyjo20',
            'actual_name' => 'Sam',
            'twitter' => '@carre_sam',
        ]);

        $successCount++;
    });

    $pool->withExceptionHandler(function (RequestException $exception) use (&$errorCount) {
        $response = $exception->getResponse();

        expect($response)->toBeInstanceOf(Response::class);

        $errorCount++;
    });

    $promise = $pool->send();

    expect($promise)->toBeInstanceOf(PromiseInterface::class);

    $promise->wait();

    expect($successCount)->toEqual(5);
    expect($errorCount)->toEqual(1);
});

test('if a pool has a request that cannot connect it will be caught in the handleException callback', function () {
    $connector = new InvalidConnectionConnector;
    $count = 0;

    $pool = $connector->pool([
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new UserRequest,
    ]);

    $pool->setConcurrency(5);

    $pool->withExceptionHandler(function (FatalRequestException $ex) use (&$count) {
        expect($ex)->toBeInstanceOf(FatalRequestException::class);
        expect($ex->getPrevious())->toBeInstanceOf(ConnectException::class);
        expect($ex->getPendingRequest())->toBeInstanceOf(PendingRequest::class);

        $count++;
    });

    $promise = $pool->send();

    $promise->wait();

    expect($count)->toEqual(5);
});

test('a pooled promise rejected with a non-throwable reaches the exception handler as a RejectionException', function () {
    $connector = new TestConnector;
    $reasons = [];

    $pool = $connector->pool([Create::rejectionFor('nope')]);

    $pool->withExceptionHandler(function (Throwable $reason) use (&$reasons) {
        $reasons[] = $reason;
    });

    $pool->send()->wait();

    expect($reasons)->toHaveCount(1);
    expect($reasons[0])->toBeInstanceOf(RejectionException::class);
    expect($reasons[0]->getReason())->toBe('nope');
});

test('the exception handler receives keys of any type the iterable yields', function () {
    $key = new stdClass;
    $receivedKeys = [];

    $pool = (new TestConnector)->pool((function () use ($key) {
        yield $key => Create::rejectionFor('nope');
    })());

    $pool->withExceptionHandler(function (Throwable $reason, mixed $receivedKey) use (&$receivedKeys) {
        $receivedKeys[] = $receivedKey;
    });

    $pool->send()->wait();

    expect($receivedKeys)->toBe([$key]);
});

test('a pool without an exception handler settles when a promise rejects', function () {
    $pool = (new TestConnector)->pool([Create::rejectionFor('nope')]);

    expect($pool->send()->wait())->toBeNull();
});

test('you can use pool with a mock client added and it wont send real requests', function () {
    $mockResponses = [
        MockResponse::make(['name' => 'Sam']),
        MockResponse::make(['name' => 'Charlotte']),
        MockResponse::make(['name' => 'Mantas']),
        MockResponse::make(['name' => 'Emily']),
        MockResponse::make(['name' => 'Error'], 500),
    ];

    $mockClient = new MockClient($mockResponses);

    $connector = new TestConnector;
    $connector->withMockClient($mockClient);
    $successCount = 0;
    $errorCount = 0;

    $pool = $connector->pool([
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new UserRequest,
        new ErrorRequest,
    ]);

    $pool->setConcurrency(6);

    $pool->withResponseHandler(function (Response $response) use (&$successCount, $mockResponses) {
        expect($response)->toBeInstanceOf(Response::class);
        expect($response->json())->toEqual($mockResponses[$successCount]->body()->all());

        $successCount++;
    });

    $pool->withExceptionHandler(function (RequestException $exception) use (&$errorCount) {
        $response = $exception->getResponse();

        expect($response)->toBeInstanceOf(Response::class);
        expect($response->json())->toEqual(['name' => 'Error']);

        $errorCount++;
    });

    $promise = $pool->send();

    $promise->wait();

    expect($successCount)->toEqual(4);
    expect($errorCount)->toEqual(1);
});

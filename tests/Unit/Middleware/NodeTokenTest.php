<?php

declare(strict_types=1);

use App\Middleware\NodeToken;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Http\Factory\DecoratedServerRequestFactory;

beforeEach(function () {
    $_ENV['enable_rate_limit'] = false;
    $_ENV['checkNodeIp'] = false;
    $_ENV['webAPI'] = true;
    $_ENV['muKey'] = 'test_key';
});

it('accepts the request scheme declared by the request', function () {
    $_ENV['webAPIUrl'] = 'https://test.example.com';

    $request = (new DecoratedServerRequestFactory(new HttpFactory()))
        ->createServerRequest('GET', 'https://test.example.com/mod_mu/users', [
            'HTTP_HOST' => 'test.example.com',
            'REMOTE_ADDR' => '127.0.0.1',
        ])
        ->withQueryParams(['key' => 'test_key']);

    $handler = new class() implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };

    $response = (new NodeToken())->process($request, $handler);

    expect($response->getStatusCode())->toBe(200);
});

it('accepts HTTP when the request URI uses HTTP', function () {
    $_ENV['webAPIUrl'] = 'http://test.example.com';

    $request = (new DecoratedServerRequestFactory(new HttpFactory()))
        ->createServerRequest('GET', 'http://test.example.com/mod_mu/users', [
            'HTTP_HOST' => 'test.example.com',
            'REMOTE_ADDR' => '127.0.0.1',
        ])
        ->withQueryParams(['key' => 'test_key']);

    $handler = new class() implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };

    $response = (new NodeToken())->process($request, $handler);

    expect($response->getStatusCode())->toBe(200);
});

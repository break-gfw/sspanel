<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\Node;
use App\Services\RateLimit;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RedisException;
use Slim\Factory\AppFactory;
use voku\helper\AntiXSS;
use function json_encode;

final class NodeToken implements MiddlewareInterface
{
    private function unauthorized(string $message): ResponseInterface
    {
        $response = AppFactory::determineResponseFactory()
            ->createResponse(401)
            ->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode([
            'ret' => 0,
            'msg' => $message,
        ], JSON_THROW_ON_ERROR));

        return $response;
    }

    /**
     * @throws RedisException
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $key = $request->getQueryParams()['key'] ?? null;

        if ($key === null) {
            return $this->unauthorized('Invalid request.');
        }

        $antiXss = new AntiXSS();

        if ($_ENV['enable_rate_limit'] &&
            (! (new RateLimit())->checkRateLimit('webapi_ip', (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '')) ||
                ! (new RateLimit())->checkRateLimit('webapi_key', $antiXss->xss_clean($key)))
        ) {
            return $this->unauthorized('Invalid request.');
        }

        if (! $_ENV['webAPI'] ||
            $key !== $_ENV['muKey'] ||
            $request->getUri()->getScheme() . '://' . $request->getHeaderLine('Host') !== $_ENV['webAPIUrl']
        ) {
            return $this->unauthorized('Invalid request.');
        }

        if ($_ENV['checkNodeIp']) {
            $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');

            if ($ip !== '127.0.0.1' && $ip !== '::1' && $ip !== '0:0:0:0:0:0:0:1' &&
                ! (new Node())->where('ipv4', $ip)->orWhere('ipv6', $ip)->exists()
            ) {
                return $this->unauthorized('Invalid request IP.');
            }
        }

        return $handler->handle($request);
    }
}

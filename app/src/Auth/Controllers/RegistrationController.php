<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Http\Requests;
use ChatCms\Auth\RateLimiter;
use ChatCms\Error\Busy;
use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\FieldError;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** POST /oauth/register: dynamic client registration (RFC 7591) for public clients. */
final class RegistrationController
{
    private const int MAX_BODY = 16384;
    private const int RATE_LIMIT = 20;
    private const int RATE_WINDOW = 600;

    private readonly Psr17Factory $factory;

    /** @param list<string> $trustedProxies */
    public function __construct(private readonly ClientRegistry $registry, private readonly RateLimiter $limiter, private readonly array $trustedProxies = [])
    {
        $this->factory = new Psr17Factory();
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $wait = $this->limiter->hit('register', Requests::ip($request, $this->trustedProxies), self::RATE_LIMIT, self::RATE_WINDOW);
        if ($wait > 0) {
            return $this->json(429, ['error' => 'slow_down', 'error_description' => 'Too many registrations, try again later'])
                ->withHeader('Retry-After', (string) $wait);
        }

        $mediaType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0]));
        if ($mediaType !== 'application/json') {
            return $this->error('invalid_client_metadata', 'Content-Type must be application/json');
        }
        $body = $this->readBody($request);
        if ($body === null) {
            return $this->error('invalid_client_metadata', 'Request body is larger than ' . self::MAX_BODY . ' bytes');
        }
        try {
            $decoded = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error('invalid_client_metadata', 'Request body is not valid JSON');
        }
        if (!$decoded instanceof \stdClass) {
            return $this->error('invalid_client_metadata', 'Request body must be a JSON object');
        }
        /** @var array<mixed> $metadata */
        $metadata = json_decode($body, true, 32);

        try {
            $client = $this->registry->register($metadata);
        } catch (ValidationFailed $e) {
            $redirect = array_filter($e->errors, static fn (FieldError $f): bool => $f->path === '/redirect_uris');
            $errors = $redirect !== [] ? $redirect : $e->errors;
            return $this->error(
                $redirect !== [] ? 'invalid_redirect_uri' : 'invalid_client_metadata',
                implode('; ', array_map(static fn (FieldError $f): string => ltrim($f->path, '/') . ' ' . $f->message, $errors)),
            );
        } catch (Busy) {
            return $this->json(503, ['error' => 'temporarily_unavailable', 'error_description' => 'Registration is temporarily unavailable']);
        }

        $stored = $this->registry->registeredMetadata($client->clientId);
        return $this->json(201, [
            'client_id' => $client->clientId,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => $stored['grant_types'] ?? ClientRegistry::GRANT_TYPES,
            'response_types' => $stored['response_types'] ?? ClientRegistry::RESPONSE_TYPES,
            'client_id_issued_at' => $stored['client_id_issued_at'] ?? null,
        ]);
    }

    private function readBody(ServerRequestInterface $request): ?string
    {
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = '';
        while (!$stream->eof() && strlen($body) <= self::MAX_BODY) {
            $chunk = $stream->read(8192);
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        return strlen($body) > self::MAX_BODY ? null : $body;
    }

    private function error(string $error, string $description): ResponseInterface
    {
        return $this->json(400, ['error' => $error, 'error_description' => $description]);
    }

    /** @param array<string, mixed> $data */
    private function json(int $status, array $data): ResponseInterface
    {
        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->factory->createStream((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }
}

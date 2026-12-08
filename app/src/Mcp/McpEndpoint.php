<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\App;
use ChatCms\Mcp\Auth\OncePerRequestTokenValidator;
use ChatCms\Mcp\Auth\SdkValidatorAdapter;
use ChatCms\Mcp\Auth\TokenValidator;
use ChatCms\Mcp\Tools\AdminTools;
use ChatCms\Mcp\Tools\DraftTools;
use ChatCms\Mcp\Tools\EntryTools;
use ChatCms\Mcp\Tools\MediaTools;
use ChatCms\Mcp\Tools\OpsTools;
use ChatCms\Mcp\Tools\ReleaseTools;
use ChatCms\Mcp\Tools\SiteTools;
use ChatCms\Mcp\Tools\UserTools;
use ChatCms\Ops\CanonicalHost;
use ChatCms\Role;
use ChatCms\SystemClock;
use Mcp\Server\Server;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtectedResourceMetadataMiddleware;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The /mcp endpoint: one PSR-7 request in, one response out, no sessions. Built per request, so
 * config changes (users, tokens) apply to the very next request.
 */
final class McpEndpoint
{
    private const string METADATA_ROOT = '/.well-known/oauth-protected-resource';

    public function __construct(private readonly App $app, private readonly TokenValidator $tokens)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $factory = new Psr17Factory();
        $base = $this->app->config->baseUrl;

        // The SDK's DNS-rebinding check compares the host name only; the port must match too.
        if (!CanonicalHost::matches($this->app->config, $request->getHeaderLine('Host'))) {
            return $factory->createResponse(421)
                ->withHeader('Content-Type', 'text/plain')
                ->withBody($factory->createStream('Misdirected request: invalid Host header.'));
        }

        $metadata = new ProtectedResourceMetadata(
            resource: $base . '/mcp',
            authorizationServers: [$base],
            scopesSupported: ['site'],
            resourceName: $this->siteName(),
        );
        // The SDK serves the metadata at the path-suffixed URL only; the bare one is served the same document.
        if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === self::METADATA_ROOT) {
            $request = $request->withUri($request->getUri()->withPath($metadata->getMetadataPath()));
        }

        $tokens = new OncePerRequestTokenValidator($this->tokens);
        $actors = new ActorResolver($this->app->config, $this->app->users);
        $runner = new ToolRunner($actors, new ErrorPresenter($this->app->paths, new SystemClock()));
        // Only the tools the caller's role may call are offered; the others are not registered at all, so
        // tools/list leaves them out and calling one is an unknown tool. The runner still checks the role.
        $role = self::callerRole($request, $tokens, $actors);
        $definitions = array_values(array_filter(
            $this->definitions(),
            static fn (ToolDefinition $d): bool => $role === null || $role->allows($d->minRole),
        ));
        $builder = Server::builder()
            ->setServerInfo('chat-cms', self::version())
            ->setInstructions(Instructions::for($role))
            ->setSchemaValidator(self::passThroughInputValidator($definitions));
        foreach ($definitions as $definition) {
            $runner->register($builder, $definition);
        }

        $transport = new StreamableHttpTransport(
            $request,
            $factory,
            $factory,
            middleware: [
                // The Host is checked (and the port, above); any Origin may call, as only a bearer token works here.
                // Outermost, so 401s and preflights carry the headers too. No cookie is ever accepted here: '*' is safe.
                new CorsMiddleware(
                    allowedOrigins: ['*'],
                    allowedMethods: ['GET', 'POST', 'DELETE', 'OPTIONS'],
                    allowedHeaders: ['Authorization', 'Content-Type', 'Mcp-Session-Id', 'Mcp-Protocol-Version'],
                    exposedHeaders: ['WWW-Authenticate', 'Mcp-Session-Id'],
                ),
                new DnsRebindingProtectionMiddleware(allowedHosts: [(string) parse_url($base, PHP_URL_HOST)], allowedOrigins: ['*'], responseFactory: $factory, streamFactory: $factory),
                new ProtectedResourceMetadataMiddleware($metadata, $factory, $factory),
                // Safeguard: every request needs the scope site. Our validators already refuse a token without
                // it (401), so the policy's 403 insufficient_scope is not expected in practice.
                new AuthorizationMiddleware(new SdkValidatorAdapter($tokens), $metadata, new ScopePolicy(default: ['site']), responseFactory: $factory, streamFactory: $factory),
            ],
        );
        return $builder->build()->run($transport);
    }

    /**
     * The role of the bearer token's person, or null when there is none to go by: no or an invalid token
     * (the middleware answers 401), a person not on the allow-list or an unreadable users.json. Then every
     * tool is registered, so a call is answered with the reason it fails.
     */
    private static function callerRole(ServerRequestInterface $request, TokenValidator $tokens, ActorResolver $actors): ?Role
    {
        // The SDK's own pattern (AuthorizationMiddleware), so both read the same token or none.
        if (preg_match('/^Bearer +([A-Za-z0-9\-._~+\/]+=*) *$/i', $request->getHeaderLine('Authorization'), $m) !== 1) {
            return null;
        }
        try {
            $claims = $tokens->validate($m[1]);
            return $claims === null ? null : $actors->resolve($claims)->role;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<ToolDefinition> */
    private function definitions(): array
    {
        return [
            ...(new SiteTools($this->app))->definitions(),
            ...(new EntryTools($this->app))->definitions(),
            ...(new DraftTools($this->app))->definitions(),
            ...(new MediaTools($this->app))->definitions(),
            ...(new ReleaseTools($this->app))->definitions(),
            ...(new AdminTools($this->app))->definitions(),
            ...(new UserTools($this->app))->definitions(),
            ...(new OpsTools($this->app))->definitions(),
        ];
    }

    private function siteName(): ?string
    {
        try {
            $name = $this->app->draft->get('settings', 'settings')->data['siteName'] ?? null;
        } catch (\Throwable) {
            return null;
        }
        return is_string($name) && $name !== '' ? $name : null;
    }

    private static function version(): string
    {
        $file = dirname(__DIR__, 3) . '/composer.json';
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $version = is_array($json) ? ($json['version'] ?? null) : null;
        return is_string($version) && $version !== '' ? $version : '0.1.0';
    }

    /**
     * The SDK checks tool arguments against the inputSchema before the handler runs and answers a
     * mismatch with a JSON-RPC error. This validator lets tool arguments through, so ToolArgs and the
     * runner answer with a ValidationFailed tool result instead; any other schema (an outputSchema)
     * is still validated.
     *
     * @param list<ToolDefinition> $definitions
     */
    private static function passThroughInputValidator(array $definitions): SchemaValidator
    {
        $inputSchemas = [];
        foreach ($definitions as $d) {
            $inputSchemas[self::schemaKey($d->inputSchema)] = true;
        }
        return new class ($inputSchemas, self::schemaKey(...)) extends SchemaValidator {
            /** @param array<string,true> $inputSchemas */
            public function __construct(private readonly array $inputSchemas, private readonly \Closure $key)
            {
                parent::__construct();
            }

            public function validateAgainstJsonSchema(mixed $data, array|object $schema): array
            {
                if (isset($this->inputSchemas[($this->key)($schema)])) {
                    return [];
                }
                return parent::validateAgainstJsonSchema($data, $schema);
            }
        };
    }

    /** The SDK stores a tool's inputSchema with empty sub-schemas as {}: compare with {} and [] made the same. */
    private static function schemaKey(array|object $schema): string
    {
        $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        return $json === false ? '' : (string) json_encode(json_decode($json, true), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}

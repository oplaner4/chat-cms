<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Error\Forbidden;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\FieldError;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\RequestContext;

/**
 * Every MCP tool call goes through call(): resolve the actor from the token claims against the
 * current config, check the tool's minimum role, reject unknown arguments, run the handler, and
 * turn any Throwable into an error result. register() is the only SDK glue.
 */
final class ToolRunner
{
    private const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private readonly ActorResolver $actors, private readonly ErrorPresenter $errors)
    {
    }

    /**
     * Never throws.
     *
     * @param array<string,mixed> $rawArgs
     * @param array{provider:string, uid:string, client:string}|array<string,mixed>|null $claims
     * @return array{is_error:bool, structured:array<mixed>, text:string}
     */
    public function call(ToolDefinition $tool, array $rawArgs, ?array $claims): array
    {
        try {
            if (!self::wellFormed($claims)) {
                throw new NotAllowed('sign-in required');
            }
            $actor = $this->actors->resolve($claims);
            if (!$actor->role->allows($tool->minRole)) {
                throw new Forbidden($tool->minRole);
            }
            $known = array_map('strval', array_keys((array) ($tool->inputSchema['properties'] ?? [])));
            $unknown = [];
            foreach (array_keys($rawArgs) as $name) {
                if (!in_array((string) $name, $known, true)) {
                    $unknown[] = new FieldError('/' . $name, 'is not a known argument');
                }
            }
            if ($unknown !== []) {
                throw new ValidationFailed($unknown);
            }
            $structured = ($tool->handler)(new ToolArgs($rawArgs, $claims), $actor);
            if (!is_array($structured)) {
                throw new \UnexpectedValueException("Tool {$tool->name} returned " . get_debug_type($structured) . ' instead of an array');
            }
            if ($structured !== [] && array_is_list($structured)) {
                throw new \UnexpectedValueException("Tool {$tool->name} returned a list instead of a map");
            }
            $text = $structured === [] ? '{}' : json_encode($structured, self::JSON | JSON_THROW_ON_ERROR);
            return ['is_error' => false, 'structured' => $structured, 'text' => $text];
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function register(Builder $builder, ToolDefinition $tool): void
    {
        // The SDK binds a closure's parameters by name from the call's arguments, except types it
        // injects itself (RequestContext). Taking only the context and reading the arguments from
        // the request keeps the whole raw argument bag, unknown names included, for call().
        $handler = function (RequestContext $context) use ($tool): CallToolResult {
            $request = $context->getRequest();
            $args = $request instanceof CallToolRequest ? $request->arguments : [];
            $token = $context->getAccessToken();
            $claims = $token === null ? null : [
                'provider' => $token->getClaim('provider'),
                'uid' => $token->getClaim('uid'),
                'client' => $token->getClaim('client'),
            ];
            $r = $this->call($tool, $args, $claims);
            $structured = $r['structured'];
            if ($r['is_error'] && $structured['details'] === []) {
                $structured['details'] = new \stdClass();   // an object on the wire, not []
            }
            return new CallToolResult([new TextContent($r['text'])], $r['is_error'], $structured === [] ? new \stdClass() : $structured);
        };
        $a = $tool->annotations;
        $builder->addTool(
            $handler,
            name: $tool->name,
            title: $tool->title,
            description: $tool->description,
            annotations: $a === [] ? null : new ToolAnnotations(
                readOnlyHint: $a['read_only'] ?? null,
                destructiveHint: $a['destructive'] ?? null,
                idempotentHint: $a['idempotent'] ?? null,
            ),
            inputSchema: $tool->inputSchema,
        );
    }

    /** @phpstan-assert-if-true array{provider:string, uid:string, client:string} $claims */
    private static function wellFormed(?array $claims): bool
    {
        if ($claims === null) {
            return false;
        }
        foreach (['provider', 'uid', 'client'] as $k) {
            if (!isset($claims[$k]) || !is_string($claims[$k]) || ($k !== 'client' && $claims[$k] === '')) {
                return false;
            }
        }
        return true;
    }

    /** @return array{is_error:true, structured:array<mixed>, text:string} */
    private function failure(\Throwable $e): array
    {
        $p = $this->errors->present($e);
        $text = $p['error'] . ': ' . $p['message'];
        if ($p['details'] !== []) {
            $json = json_encode($p['details'], self::JSON);
            if ($json !== false) {
                $text .= "\n" . $json;
            }
        }
        return ['is_error' => true, 'structured' => $p, 'text' => $text];
    }
}

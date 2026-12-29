<?php

namespace App\Http\Middleware;

use App\Enums\TokenScope;
use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = ApiToken::findByPlaintext($request->bearerToken());

        if ($token === null || $token->isExpired()) {
            $message = $token?->isExpired() ? 'Token de API expirado' : 'Token de API inválido ou ausente';

            return response()->json([
                'jsonrpc' => '2.0',
                'error' => ['code' => -32001, 'message' => $message],
                'id' => null,
            ], 401);
        }

        $payload = $request->json()->all();
        $payload = is_array($payload) ? $payload : [];
        $requestId = $payload['id'] ?? null;

        $allRepoHeaders = $request->headers->all('x-mcp-project-repo');
        $nonEmptyHeaders = array_values(array_filter(
            $allRepoHeaders,
            static fn (mixed $value): bool => is_string($value) && trim($value) !== '',
        ));
        $hasDuplicateHeaders = count($nonEmptyHeaders) > 1;
        $hasHeader = count($nonEmptyHeaders) > 0;
        $headerRepo = $hasDuplicateHeaders ? 'invalid-duplicate-header' : ($nonEmptyHeaders[0] ?? null);
        $isDiscoveryOrHandshake = $this->isDiscoveryOrHandshake($payload);

        if ($token->effectiveScope() === TokenScope::PROJECT) {
            $reportedSlug = ($hasHeader && ! $hasDuplicateHeaders)
                ? ApiToken::normalizeRepositorySlug($headerRepo)
                : null;

            if ($hasHeader) {
                $shouldVerify = $reportedSlug !== null || ! $isDiscoveryOrHandshake;

                if ($shouldVerify) {
                    $check = $token->verifyRepositoryHandshake($headerRepo);

                    if ($check['blocked']) {
                        $message = $reportedSlug === null
                            ? "Crosscheck GitHub bloqueou a requisição: o header 'X-MCP-Project-Repo' está em formato inválido para este token exclusivo de '{$check['bound_repository']}'. Use 'owner/repo' ou uma URL GitHub válida."
                            : "Crosscheck GitHub bloqueou a requisição: este token é exclusivo de '{$check['bound_repository']}', mas foi usado em '{$check['reported_repository']}'.";

                        return $this->forbiddenResponse($requestId, $message);
                    }
                }
            } elseif ($token->isStrictRepoCheckActive()) {
                $token->loadMissing('project');
                $expectedRepo = ApiToken::normalizeRepositorySlug($token->project?->repository_slug);

                if ($expectedRepo !== null && ! $isDiscoveryOrHandshake) {
                    return $this->forbiddenResponse(
                        $requestId,
                        "Trava estrita ativa para '{$expectedRepo}': inclua o header 'X-MCP-Project-Repo: {$expectedRepo}' na configuração MCP do projeto."
                    );
                }
            }
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subSeconds(60))) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        $request->setUserResolver(fn () => $token->user);
        $request->attributes->set('mcp_token', $token);

        return $next($request);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isDiscoveryOrHandshake(array $payload): bool
    {
        $method = $payload['method'] ?? null;

        if (! is_string($method)) {
            return false;
        }

        $params = $payload['params'] ?? null;
        $toolName = is_array($params) && is_string($params['name'] ?? null)
            ? $params['name']
            : null;

        return in_array($method, ['initialize', 'tools/list', 'resources/list'], true)
            || str_starts_with($method, 'notifications/')
            || ($method === 'tools/call' && $toolName === 'project_couple_check');
    }

    private function forbiddenResponse(mixed $requestId, string $message): Response
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'error' => [
                'code' => -32003,
                'message' => $message,
            ],
            'id' => $requestId,
        ], 403);
    }
}

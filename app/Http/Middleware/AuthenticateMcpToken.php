<?php

namespace App\Http\Middleware;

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

        $headerRepo = $request->header('X-MCP-Project-Repo');

        if (is_string($headerRepo) && trim($headerRepo) !== '') {
            $check = $token->verifyRepositoryHandshake($headerRepo);

            if ($check['blocked']) {
                return response()->json([
                    'jsonrpc' => '2.0',
                    'error' => [
                        'code' => -32003,
                        'message' => "Crosscheck GitHub bloqueou a requisição: este token é exclusivo de '{$check['bound_repository']}', mas foi usado em '{$check['reported_repository']}'.",
                    ],
                    'id' => $request->input('id'),
                ], 403);
            }
        } elseif ($token->strict_repo_check) {
            $token->loadMissing('project');
            $expectedRepo = $token->project?->repository_slug;
            $method = (string) $request->input('method', '');
            $toolName = (string) $request->input('params.name', '');
            $isDiscoveryOrHandshake = in_array($method, ['initialize', 'tools/list', 'resources/list'], true)
                || str_starts_with($method, 'notifications/')
                || ($method === 'tools/call' && $toolName === 'project_couple_check');

            if ($expectedRepo !== null && ! $isDiscoveryOrHandshake) {
                return response()->json([
                    'jsonrpc' => '2.0',
                    'error' => [
                        'code' => -32003,
                        'message' => "Trava estrita ativa para '{$expectedRepo}': inclua o header 'X-MCP-Project-Repo: {$expectedRepo}' na configuração MCP do projeto.",
                    ],
                    'id' => $request->input('id'),
                ], 403);
            }
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subSeconds(60))) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        $request->setUserResolver(fn () => $token->user);
        $request->attributes->set('mcp_token', $token);

        return $next($request);
    }
}

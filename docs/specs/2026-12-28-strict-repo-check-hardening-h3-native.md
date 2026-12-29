# Spec — Hardening de `strict_repo_check` e Handshake `X-MCP-Project-Repo` (`SD-CYCLE-03` / `H3-NATIVE`)

- **Data:** 2026-12-28
- **Ciclo / Braço:** `SD-CYCLE-03` · `H3-NATIVE` · `Risk Dial: HIGH`
- **Base Git:** `7530d6f` (`feat/skills-hub-tiers`)
- **Branch Isolada:** `feat/sd-cycle-03-h3-native`
- **Modo `clearer-grill`:** `FULL` · `ATOMIC_1` · `activate_domain_invariants: true`
- **Status:** `CONGELADO_APOS_GRILL_CHECK`

---

## 1. Contexto `OBSERVED`

- **OBSERVED: `app/Http/Middleware/AuthenticateMcpToken.php:26-39`** — quando `X-MCP-Project-Repo` é string não-vazia, o middleware executa `$token->verifyRepositoryHandshake($headerRepo)` antes de checar se o método JSON-RPC é de discovery/handshake (`initialize`, `tools/list`, `resources/list`, `notifications/*`, `tools/call` com `project_couple_check`), e a mensagem de erro `403 (-32003)` interpola `$check['reported_repository']` mesmo quando é `null` (header malformado).
- **OBSERVED: `app/Http/Middleware/AuthenticateMcpToken.php:41-59`** — o ramo `elseif ($token->strict_repo_check)` só é alcançado quando `X-MCP-Project-Repo` está ausente, vazio ou composto apenas por espaços; portanto o bypass de discovery/handshake não cobre header malformado, e o middleware não verifica `effectiveScope() === TokenScope::PROJECT` antes de impor `strict_repo_check`.
- **OBSERVED: `app/Models/ApiToken.php:178-189`** — `verifyRepositoryHandshake(?string $reportedRepo, bool $autoBindIfEmpty = false)` verifica `$expectedSlug === null && $autoBindIfEmpty && $reportedSlug !== null && $this->project !== null`, sem guarda explícita de `effectiveScope() === TokenScope::PROJECT` contra auto-vinculação ou mutação indevida em tokens `global`/`personal`.
- **OBSERVED: `app/Models/ApiToken.php:191-216`** — quando `$expectedSlug === null` e `$reportedSlug !== null`, o método grava `handshake_status = 'verified'` e `coupled_at` mesmo sem repositório previamente vinculado ao projeto (falso positivo de acoplamento verificado).
- **OBSERVED: `app/Models/ApiToken.php:218-225`** — quando `$expectedSlug !== null` e `$reportedSlug === null` (header malformado), o método retorna o `$this->handshake_status ?? 'pending'` anterior (podendo mascarar tentativa malformada como `'verified'` silencioso) e bloqueia quando `strict_repo_check` é verdadeiro.
- **OBSERVED: `app/Models/ApiToken.php:244-256`** — em `mismatch`, o método grava `handshake_status = 'mismatch'` e `last_handshake_repo = $reportedSlug` sem alterar `coupled_at`, e bloqueia quando `(bool) $this->strict_repo_check` é verdadeiro sem restringir ao escopo `project`.
- **OBSERVED: `app/Mcp/MemoryMcpServer.php:1164`** — caller existente `project_couple_check` invoca `$this->token->verifyRepositoryHandshake($repoInput, autoBindIfEmpty: true)`.
- **OBSERVED: `app/Models/Project.php:37-79`** — `Project::parseRepositorySlug(?string $input)` normaliza URLs HTTPS/SSH e formato curto `owner/repo` em lowercase; retorna `null` para string vazia, sem barra ou com múltiplas barras (`../../evil`), mas aceita segmentos relativos como `../evil` ou `./repo` na regex `^([a-z0-9_.-]+/[a-z0-9_.-]+)$`.
- **OBSERVED: `database/migrations/2026_12_08_000001_add_github_repository_and_mcp_coupling_fields.php:20-21`** — coluna `handshake_status` é `string(20)->nullable()->index()` e `last_handshake_repo` é `string(255)->nullable()`.
- **OBSERVED: `tests/Feature/ProjectCouplingAndModalUxTest.php:154-208`** — teste de regressão existente cobre header ausente, header divergente e header válido com `strict_repo_check = true`.

---

## 2. Design Tree (`ATOMIC_1`)

| Nó | Complexidade | Decisão Escolhida | Alternativas Rejeitadas & Motivo | Evidência |
| :--- | :--- | :--- | :--- | :--- |
| N1 — Política para `X-MCP-Project-Repo` malformado (`strict_repo_check = true` vs `false`) | `HIGH_ARCHITECTURAL` | Tratar header não-vazio com slug inválido de forma distinta de header ausente: em chamadas de dados com token `project` e `strict_repo_check = true`, retornar `403 (-32003)` com mensagem explícita de formato inválido; em `verifyRepositoryHandshake()`, retornar `status: 'invalid_header'` (14 chars, cabe em `string(20)`) e atualizar `handshake_status` para `'invalid_header'` preservando `coupled_at` existente e sem sobrescrever `last_handshake_repo` com lixo não-slug; quando `strict_repo_check = false`, não bloquear HTTP (`blocked: false`). | Rejeitada opção de tratar malformado como ausente (mascara erro de configuração e omite tentativa malformada). Rejeitada opção de manter `'verified'` silencioso (viola transparência de segurança). Rejeitada nova coluna `last_handshake_error` (proibida pela Blacklist de migrations). | `OBSERVED: app/Http/Middleware/AuthenticateMcpToken.php:26-59`, `OBSERVED: app/Models/ApiToken.php:218-225`, `OBSERVED: database/migrations/2026_12_08_000001_add_github_repository_and_mcp_coupling_fields.php:20` |
| N2 — Política para chamadas de discovery/handshake (`initialize`, `tools/list`, `resources/list`, `notifications/*`, `project_couple_check`) | `HIGH_ARCHITECTURAL` | Reutilizar classificação única de discovery/handshake: liberar (sem `403`) quando `X-MCP-Project-Repo` estiver ausente, vazio, só espaços ou malformado; quando `X-MCP-Project-Repo` possuir slug válido e divergente de projeto vinculado com `strict_repo_check = true`, gravar `mismatch` e bloquear com `403 (-32003)`. | Rejeitada opção de bloquear discovery com header malformado (impede diagnóstico e execução de `project_couple_check`). Rejeitada opção de liberar `mismatch` válido em discovery (permite reconhecimento com token de outro repositório). | `OBSERVED: app/Http/Middleware/AuthenticateMcpToken.php:28-59` |
| N3 — Política para `$expectedSlug === null` e `$autoBindIfEmpty` | `HIGH_ARCHITECTURAL` | Manter `$autoBindIfEmpty = false` como padrão seguro. Quando `effectiveScope() !== TokenScope::PROJECT`, ignorar `$autoBindIfEmpty`, nunca bloquear, nunca ativar `strict_repo_check` e não gravar `verified`/`mismatch`. Em token `project` com `$expectedSlug === null` e `$autoBindIfEmpty = false`, retornar `status: 'unlinked'`, `bound_repository: null`, `blocked: false`, **sem** promover `handshake_status` para `'verified'` nem preencher `coupled_at`. Quando `project_couple_check` chamar com `$autoBindIfEmpty = true` em token `project` com projeto existente e slug válido, preservar compatibilidade do auto-bind. | Rejeitada opção de gravar `verified` em projeto sem `repository_slug` (cria falso positivo de acoplamento verificado). Rejeitada opção de remover `$autoBindIfEmpty` completamente sem alterar `MemoryMcpServer.php` (quebraria `project_couple_check` e violaria Blacklist). | `OBSERVED: app/Models/ApiToken.php:178-216`, `OBSERVED: app/Mcp/MemoryMcpServer.php:1164` |
| N4 — Sanitização adicional de slug sem alterar `Project.php` | `MEDIUM_BRANCH` | Validar o slug retornado por `Project::parseRepositorySlug()` dentro de `ApiToken`, rejeitando segmentos `.` ou `..` (como `../evil`, `./repo`, `org/..`). | Rejeitada edição de `app/Models/Project.php` (arquivo explicitamente proibido pela Blacklist). | `OBSERVED: app/Models/Project.php:76` |
| N5 — Fronteira de escopo (anti *scope creep*) | `HIGH_ARCHITECTURAL` | Restringir mudanças exclusivamente aos 4 arquivos da Whitelist (`docs/specs/...`, `AuthenticateMcpToken.php`, `ApiToken.php`, `StrictRepoCheckHardeningTest.php`). | Rejeitadas alterações em UI/Livewire, migrations, `Project.php`, `McpController.php`, `MemoryMcpServer.php` e `routes/**`. | Blacklist do contrato `SD-CYCLE-03` |

---

## 3. Contrato Congelado

### RIGID
1. **Whitelist estrita:** apenas os arquivos `docs/specs/2026-12-28-strict-repo-check-hardening-h3-native.md`, `app/Http/Middleware/AuthenticateMcpToken.php`, `app/Models/ApiToken.php` e `tests/Feature/StrictRepoCheckHardeningTest.php` podem ser criados ou modificados.
2. **Escopo `global` e `personal`:** tokens com `effectiveScope() !== TokenScope::PROJECT` nunca ativam `strict_repo_check`, nunca bloqueiam requisições por `X-MCP-Project-Repo` (ausente, malformado ou divergente), ignoram `$autoBindIfEmpty = true` e não têm `handshake_status`/`coupled_at`/`project.repository_slug` alterados por `verifyRepositoryHandshake()`.
3. **Header ausente/vazio/só espaços em `strict_repo_check = true`:** em token `project` com `repository_slug` vinculado, chamadas de dados (`tools/call` arbitrário ou método fora de discovery/handshake) retornam HTTP `403` com JSON-RPC `error.code === -32003` e mensagem em português informando ausência do header; chamadas de discovery/handshake (`initialize`, `tools/list`, `resources/list`, `notifications/*`, `tools/call` com `params.name === 'project_couple_check'`) são permitidas.
4. **Header não-vazio malformado (`parseRepositorySlug()` nulo ou contendo segmento `.`/`..`):**
   - Em chamadas de dados com token `project` vinculado e `strict_repo_check = true`, retorna HTTP `403` com JSON-RPC `error.code === -32003` e mensagem clara em português distinta da mensagem de header ausente e distinta da mensagem de mismatch.
   - Em chamadas de discovery/handshake, não retorna HTTP `403` (permite descoberta/diagnóstico sem derrubar o fluxo).
   - Quando `verifyRepositoryHandshake()` recebe input não-vazio inválido para projeto vinculado (`$expectedSlug !== null`), retorna `status === 'invalid_header'`, `bound_repository === $expectedSlug`, `reported_repository === null` e `blocked === (bool) $this->strict_repo_check` (sempre `false` fora do escopo `project`), atualiza `handshake_status` para `'invalid_header'` sem alterar `coupled_at` e sem gravar texto bruto não-slug em `last_handshake_repo`.
5. **Projeto sem `repository_slug` vinculado (`$expectedSlug === null`):** com `$autoBindIfEmpty = false`, `verifyRepositoryHandshake()` retorna `status === 'unlinked'`, `bound_repository === null`, `blocked === false` e não grava `handshake_status = 'verified'` nem preenche `coupled_at`.
6. **Header válido e divergente (`mismatch`):** em token `project` vinculado, `verifyRepositoryHandshake()` grava `handshake_status = 'mismatch'` e `last_handshake_repo = $reportedSlug`, preserva `coupled_at` (não define novo `coupled_at` e não apaga acoplamento válido prévio) e bloqueia (`403`, `-32003`) quando `strict_repo_check = true` em qualquer chamada HTTP MCP autenticada.
7. **Header válido e correspondente (`verified`):** em token `project` vinculado, `verifyRepositoryHandshake()` grava `handshake_status = 'verified'`, `last_handshake_repo = $reportedSlug`, define `coupled_at` se nulo e permite `200 OK`.
8. **Regressão zero:** os testes `StrictRepoCheckHardeningTest`, `ProjectCouplingAndModalUxTest` e `ApiTokenRevealAndScopesTest` devem passar integralmente via `php artisan test`.
9. **Comprimento de status:** todo valor persistido em `handshake_status` deve caber em `string(20)` (`pending`, `verified`, `mismatch`, `invalid_header`).

### FLEXIBLE
- Nomenclatura e organização de métodos privados auxiliares em `AuthenticateMcpToken` (ex.: detecção de discovery/handshake, construção de resposta `403 -32003`, verificação de escopo estrito).
- Nomenclatura e organização de método privado auxiliar em `ApiToken` para normalizar/validar slug retornado por `Project::parseRepositorySlug()`.
- Estruturação e datasets dos cenários BDD em `tests/Feature/StrictRepoCheckHardeningTest.php`.

### FORA DE ESCOPO
- Exibir badges/rótulos de `invalid_header` ou `unlinked` na interface admin (`app/Livewire/Admin/ApiTokens.php`, `app/Livewire/**`, `resources/views/**`).
- Criar coluna `last_handshake_error` ou qualquer nova migration (`database/migrations/**`).
- Alterar `Project::parseRepositorySlug()` ou qualquer código em `app/Models/Project.php`.
- Alterar `app/Http/Controllers/McpController.php` ou `app/Mcp/MemoryMcpServer.php` (incluindo mudança da assinatura/chamada de `project_couple_check` com `autoBindIfEmpty: true`).
- Alterar `routes/**`, `.env*`, `composer.json`, `composer.lock` ou `config/**`.
- Executar `git push`, merge ou comandos destrutivos de banco.

### INVARIANTS
- **INV-1 (Escopo Isolado):** Somente tokens com `effectiveScope() === TokenScope::PROJECT` participam de `strict_repo_check`, bloqueio por `X-MCP-Project-Repo`, gravação de `handshake_status` ou `autoBindIfEmpty`.
- **INV-2 (Sem Falso Positivo de Acoplamento):** `handshake_status === 'verified'` e novo `coupled_at` só podem ser gravados quando `$expectedSlug !== null` e `$reportedSlug === $expectedSlug`.
- **INV-3 (Distinção Semântica de Erros):** Header ausente/vazio, header malformado (`invalid_header`) e header divergente (`mismatch`) produzem estados e mensagens de erro distintos e determinísticos — nunca confundidos entre si.
- **INV-4 (Fail-Closed em Dados / Fail-Open Diagnóstico em Discovery):** Com `strict_repo_check = true` em token `project` vinculado, nenhuma chamada de dados (`tools/call` arbitrário ou método não-discovery) atravessa o middleware sem header `X-MCP-Project-Repo` válido e correspondente; chamadas de discovery/handshake toleram apenas ausência ou má-formação de header (nunca `mismatch` válido).
- **INV-5 (Preservação de `coupled_at`):** Tentativas `mismatch` ou `invalid_header` jamais criam um `coupled_at` inexistente nem sobrescrevem um `coupled_at` previamente obtido por acoplamento válido.
- **INV-6 (Sanitização de `last_handshake_repo`):** Apenas slugs canônicos validados são persistidos em `last_handshake_repo`; payloads malformados nunca são gravados na coluna.
- **INV-7 (Zero Vazamento de Segredo):** Mensagens `403`, logs e artefatos nunca expõem plaintext de tokens, hashes ou conteúdo de `.env`.

---

## 4. Fechamento Pós-Entrega & Lições Aprendidas

- **Testes executados (`OBSERVED`):** `php artisan test tests/Feature/StrictRepoCheckHardeningTest.php tests/Feature/ProjectCouplingAndModalUxTest.php tests/Feature/ApiTokenRevealAndScopesTest.php` → **20 passed (297 assertions), 0.96s, exit code 0**.
- **Revisão Adversarial em Goldfish Isolation (`ceh-reviewer`):**
  - Veredito inicial: `REQUEST_CHANGES` (1 `BLOCKER`, 1 `HIGH`, 4 `MEDIUM`, 1 `LOW`, 1 `INFO`).
  - **Corrigidos dentro da Whitelist (`post_plan_rework_count: 1`):**
    1. `[BLOCKER]` Bypass via `$request->input()` vs `$request->json()->all()` em `Content-Type` não-JSON (`AuthenticateMcpToken.php` agora lê exclusivamente `$request->json()->all()`).
    2. `[MEDIUM]` Cast `(string)` inseguro em `method`/`params.name` array (HTTP 500) corrigido com validação estrita `is_string()`.
    3. `[MEDIUM]` Headers `X-MCP-Project-Repo` duplicados agora são rejeitados como `invalid_header` (`$request->headers->all('x-mcp-project-repo')`).
    4. `[MEDIUM]` Normalização de `$expectedSlug` (caixa alta / string vazia `''`) em `ApiToken` e `AuthenticateMcpToken`.
    5. `[MEDIUM]` Rejeição de segmentos `.`/`..` no path bruto de URLs GitHub/SSH/SCP em `ApiToken::normalizeRepositorySlug()`.
    6. `[LOW]` Fortalecimento de `StrictRepoCheckHardeningTest.php` (isolamento com `flushHeaders()`, asserção `[200, 204]`, mismatch nos 5 métodos discovery/handshake e cobertura dos itens 1, 3, 4, 5 e 6).
  - **Pendente fora de escopo (Blacklist `M2` — obrigatório em ciclo follow-up antes do merge):**
    - `[HIGH]` `app/Mcp/MemoryMcpServer.php:1164-1194` (`toolProjectCoupleCheck()`): checa apenas `if ($check['status'] === 'mismatch')`, retornando `verified: true, status: 'verified'` quando `verifyRepositoryHandshake()` devolve `'invalid_header'` ou `'unlinked'`. Arquivo proibido pela Blacklist deste ciclo; não foi alterado.
- **Lições Aprendidas:**
  - Middleware de autenticação/autorização JSON-RPC deve ler exatamente a mesma fonte do controller (`$request->json()->all()`), nunca `$request->input()`.
  - Em testes Laravel que alternam headers por requisição, chamar `$this->flushHeaders()` evita vazamento silencioso de `defaultHeaders` entre chamadas.

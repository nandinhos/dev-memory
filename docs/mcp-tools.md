# Catálogo de Tools MCP — Dev Memory Hub

O MCP é o **único caminho programático oficial** para o hub. Todo acesso remoto é tokenizado.

## Transportes

| Transporte | Uso | Autenticação |
|---|---|---|
| **stdio** | Local, mesmo host (`php artisan mcp:serve`) | processo local (operador) |
| **HTTP** | Remoto, outros projetos (`POST /api/mcp`) | token de API (`Bearer`) |

Ambos expõem o mesmo `MemoryMcpServer` e as mesmas **25 tools**.

### Escopos de Token (Grafo Unificado com Visibilidade)

| Escopo | Leitura | Escrita | Caso de uso |
|---|---|---|---|
| **project** | `global` + `project(token)` | `project(token)` | Integração por repositório/sistema |
| **personal** | `global` + `personal(user)` | `personal(user)` | Uso pessoal/estudos entre máquinas |
| **global** | Tudo (`global`, `project`, `personal`) | Qualquer escopo (incl. `global`) | Operador/admin do hub |

> O campo `project` enviado pelo cliente em `memory_ingest` é apenas proveniência (`source_project`), nunca autorização.

### Conectar via HTTP (outro projeto)

Gere um token na UI (`/admin/tokens`) e configure o `.mcp.json` do projeto consumidor:

```json
{
  "mcpServers": {
    "dev-memory": {
      "type": "http",
      "url": "https://SEU-HUB/api/mcp",
      "headers": {
        "Authorization": "Bearer ${DEV_MEMORY_MCP_TOKEN:-}",
        "X-MCP-Project-Repo": "org/repositorio"
      }
    }
  }
}
```
> Defina `DEV_MEMORY_MCP_TOKEN=<seu-token>` apenas no `.env` local (nunca comite o token no `.mcp.json`).

### Conectar via stdio (local)

```json
{
  "mcpServers": {
    "dev-memory": { "command": "php", "args": ["artisan", "mcp:serve"] }
  }
}
```

---

## Tools (25)

### Leitura & Grafo Causal

| Tool | Argumentos | Retorno |
|---|---|---|
| `memory_list` | `type?`, `scope?`, `stack?`, `limit?=20` | Lista de memórias filtrada pelo escopo do token |
| `memory_search` | `query` (obrig.), `limit?=10` | Busca híbrida lexical + semântica (pgvector), fundida por RRF + reranker |
| `memory_get` | `id` (obrig.) | Detalhes completos, evidências e referência oficial de uma memória |
| `memory_related` | `id` (obrig.), `depth?=2`, `limit?=20`, `format?=json\|mermaid` | Memórias relacionadas no grafo causal, com caminho, confiança e evidências |
| `memory_stats` | — | Totais por tipo, escopo (`project`/`personal`/`global`) e top stacks |
| `relation_extract_propose` | `source_memory_id`, `target_memory_id` (obrig.), `relation_hint?` | Propõe relação semântica via IA (nasce `proposed` até revisão humana) |

### Escrita & Governança

| Tool | Argumentos | Comportamento |
|---|---|---|
| `memory_create` | `title`, `description`, `type` (obrig.), `stack?`, `scope?`, `probe_*?`, `official_reference?`, `reference_version?` | Cria memória no escopo do token (suporta fast-track com probe/doc oficial); `scope=global` exige admin |
| `memory_update` | `id` (obrig.), `title?`, `description?`, `type?`, `stack?`, `scope?` | Atualiza campos informados (valida enums e fronteira de escrita) |
| `memory_validate` | `id` (obrig.) | Marca memória do escopo como validada |
| `memory_promote` | `id` (obrig.) | Promove memória validada para `global` (somente admin global) |
| `memory_delete` | `id` (obrig.), `confirmation_token?` | **Destrutiva 2-fases** — 1ª chamada gera preview + token; 2ª confirma soft-delete |

### Inteligência & Curadoria

| Tool | Argumentos | Retorno |
|---|---|---|
| `hub_briefing` | `stack?`, `description?` | Consulta preventiva **ANTES** de implementar: riscos, padrões, lições e conexões do grafo |
| `memory_ingest` | `content` (obrig.), `source?=mcp`, `trigger?`, `project?` | Ingere evento bruto no pipeline assíncrono (sanitiza, deduplica e cura) |

### Portabilidade de Harness

| Tool | Argumentos | Retorno |
|---|---|---|
| `harness_paths` | `harness` (obrig.) | Caminhos recomendados separados por camada (`machine_paths`, `project_paths`, `skill_directories`) |
| `harness_capture` | `harness`, `files` (obrig.), `name?=default`, `scope?`, `description?` | Salva perfil em camada (`machine`/`project`/`hybrid`) redigindo segredos |
| `harness_list` | — | Lista perfis salvos do usuário com escopo e versão |
| `harness_provision` | `harness` (obrig.), `name?=default`, `layer?=all\|machine\|project` | Plano de instalação (`write_file` + notas), opcionalmente filtrado por camada |
| `harness_export_bundle` | `harness` (obrig.), `name?=default` | Exporta Bundle JSON portátil (`dev-memory.harness-bundle.v1`) com SHA-256 |
| `harness_import_bundle` | `bundle` (obrig.), `name?` | Importa Bundle JSON validando SHA-256, paths seguros e sanitização |
| `harness_installer_script` | `harness` (obrig.), `name?=default` | Script Bash idempotente para provisionamento |
| `harness_hook_script` | `harness` (obrig.), `hook_type?=capture\|preflight`, `mcp_url?` | Script de hook de captura contínua ou preflight guard (envia `X-MCP-Project-Repo`) |
| `project_couple_check` | `repository_url` (obrig.), `branch?`, `client?` | Handshake e crosscheck entre o `git remote` local e o GitHub vinculado ao token |

### Catálogo de Skills

| Tool | Argumentos | Retorno |
|---|---|---|
| `skill_search` | `query` (obrig.), `scope?`, `limit?=10` | Busca skills publicadas retornando apenas metadados |
| `skill_fetch` | `slug` (obrig.), `version?` | Retorna o `SKILL.md` completo sob demanda |
| `skill_scopes` | — | Lista skills publicadas agrupadas por tier (`project`/`shared`/`global`/`team`/`hub`) |

---

## Gestão de Tokens (`/admin/tokens`)

- **Revelar e Copiar**: tokens emitidos a partir desta versão são armazenados com criptografia reversível (`APP_KEY`, cast `encrypted`) + hash SHA-256 para autenticação rápida, permitindo revelar sob demanda ou copiar diretamente na lista.
- **Tokens Legados**: tokens emitidos apenas com SHA-256 exibem aviso claro e podem ser renovados em 1 clique via botão **ROTACIONAR**.
- **Catálogo Dinâmico**: a tela `/admin/tokens` renderiza dinamicamente todas as 25 tools do `MemoryMcpServer` com busca, filtro por categoria e exemplos JSON-RPC copiáveis.

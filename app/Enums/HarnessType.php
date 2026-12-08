<?php

namespace App\Enums;

enum HarnessType: string
{
    case CLAUDE_CODE = 'claude-code';
    case CODEX = 'codex';
    case ANTIGRAVITY = 'antigravity';
    case HERMES = 'hermes';

    public function label(): string
    {
        return match ($this) {
            self::CLAUDE_CODE => 'Claude Code',
            self::CODEX => 'OpenAI Codex',
            self::ANTIGRAVITY => 'Google Antigravity',
            self::HERMES => 'Hermes CLI',
        };
    }

    /**
     * Caminhos de configuração recomendados para captura neste harness.
     * O agente na máquina de origem lê os que existirem e envia ao hub.
     *
     * @return list<string>
     */
    public function recommendedPaths(): array
    {
        return array_values(array_unique([...$this->machinePaths(), ...$this->projectPaths()]));
    }

    /**
     * Caminhos globais da máquina (~/) — Camada Base Global.
     *
     * @return list<string>
     */
    public function machinePaths(): array
    {
        return match ($this) {
            self::CLAUDE_CODE => [
                '~/.claude/CLAUDE.md',
                '~/.claude/settings.json',
                '~/.claude/keybindings.json',
            ],
            self::CODEX => [
                '~/.codex/config.toml',
            ],
            self::ANTIGRAVITY => [
                '~/.gemini/config/AGENTS.md',
                '~/.gemini/antigravity/mcp_config.json',
            ],
            self::HERMES => [
                '~/.hermes/config.json',
            ],
        };
    }

    /**
     * Caminhos relativos ao repositório — Camada de Projeto.
     *
     * @return list<string>
     */
    public function projectPaths(): array
    {
        return match ($this) {
            self::CLAUDE_CODE => [
                'CLAUDE.md',
                '.mcp.json',
                '.skills.json',
            ],
            self::CODEX => [
                'AGENTS.md',
                'CLAUDE.md',
                '.mcp.json',
                '.skills.json',
            ],
            self::ANTIGRAVITY => [
                'AGENTS.md',
                '.mcp.json',
                '.skills.json',
            ],
            self::HERMES => [
                'AGENTS.md',
                '.mcp.json',
                '.skills.json',
            ],
        };
    }

    /**
     * Diretórios locais de skills/regras que podem ser incluídos no bundle do projeto.
     *
     * @return list<string>
     */
    public function skillDirectories(): array
    {
        return match ($this) {
            self::CLAUDE_CODE => ['.claude/skills', '.agents/skills'],
            self::CODEX => ['.codex/skills', '.agents/skills'],
            self::ANTIGRAVITY => ['.agents/skills', '.agent/skills'],
            self::HERMES => ['.agents/skills'],
        };
    }

    /**
     * Caminhos dos scripts de hook para captura contínua de aprendizados.
     *
     * @return list<string>
     */
    public function hookPaths(): array
    {
        return match ($this) {
            self::CLAUDE_CODE => ['~/.claude/hooks/post_tool_use.sh'],
            self::CODEX => ['~/.codex/hooks/post_execution.sh'],
            self::ANTIGRAVITY => ['.agents/hooks/post-execution.sh'],
            self::HERMES => ['~/.hermes/hooks/post_stop.sh'],
        };
    }

    /**
     * Caminhos dos scripts de hook de pre-flight guard preventiva.
     *
     * @return list<string>
     */
    public function preflightHookPaths(): array
    {
        return match ($this) {
            self::CLAUDE_CODE => ['~/.claude/hooks/pre_prompt.sh'],
            self::CODEX => ['~/.codex/hooks/pre_execution.sh'],
            self::ANTIGRAVITY => ['.agents/hooks/pre-flight-guard.sh'],
            self::HERMES => ['~/.hermes/hooks/pre_flight.sh'],
        };
    }
}

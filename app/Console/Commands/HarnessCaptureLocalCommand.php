<?php

namespace App\Console\Commands;

use App\Enums\HarnessScope;
use App\Enums\HarnessType;
use App\Models\User;
use App\Services\HarnessProfileService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class HarnessCaptureLocalCommand extends Command
{
    protected $signature = 'harness:capture-local
                            {harness=claude-code : Harness a capturar}
                            {--name=default : Nome do perfil}
                            {--layer=all : Camada: all, machine ou project}
                            {--include-skills : Inclui arquivos SKILL.md dos diretórios locais do projeto}
                            {--user= : E-mail do administrador dono do perfil}';

    protected $description = 'Captura a configuração local de um harness para o hub (segredos redigidos)';

    public function handle(HarnessProfileService $service): int
    {
        $harness = HarnessType::tryFrom($this->argument('harness'));

        if ($harness === null) {
            $this->error("Harness inválido: {$this->argument('harness')}");

            return self::FAILURE;
        }

        $this->info("=== Capturando config de {$harness->label()} ===");

        $layer = (string) $this->option('layer');
        $paths = match ($layer) {
            'machine' => $harness->machinePaths(),
            'project' => $harness->projectPaths(),
            default => $harness->recommendedPaths(),
        };

        $files = [];

        foreach ($paths as $path) {
            $resolved = $this->resolvePath($path);

            if ($resolved !== null && is_file($resolved) && is_readable($resolved)) {
                $files[] = ['path' => $path, 'content' => file_get_contents($resolved)];
                $this->line("  <fg=green>✓</> {$path}");
            } else {
                $this->line("  <fg=gray>–</> {$path} (não encontrado)");
            }
        }

        if ($this->option('include-skills') && $layer !== 'machine') {
            foreach ($harness->skillDirectories() as $skillDir) {
                $absDir = base_path($skillDir);
                if (! is_dir($absDir)) {
                    continue;
                }
                foreach (File::allFiles($absDir) as $fileInfo) {
                    if ($fileInfo->getFilename() !== 'SKILL.md') {
                        continue;
                    }
                    $relPath = ltrim(str_replace(base_path(), '', $fileInfo->getPathname()), '/');
                    $files[] = ['path' => $relPath, 'content' => $fileInfo->getContents()];
                    $this->line("  <fg=green>✓</> {$relPath}");
                }
            }
        }

        if ($files === []) {
            $this->warn('Nenhum arquivo de configuração encontrado.');

            return self::FAILURE;
        }

        $owner = $this->resolveOwner();

        if ($owner === null) {
            return self::FAILURE;
        }

        $explicitScope = match ($layer) {
            'machine' => HarnessScope::MACHINE,
            'project' => HarnessScope::PROJECT,
            default => null,
        };

        $profile = $service->capture($harness, $files, $this->option('name'), owner: $owner, scope: $explicitScope);

        $this->newLine();
        $this->info("Perfil salvo: {$harness->value}/{$profile->name} v{$profile->version} — ".count($profile->files).' arquivo(s)');

        $redacted = collect($profile->files)->filter(fn ($f) => ! empty($f['redactions']))->pluck('path');
        if ($redacted->isNotEmpty()) {
            $this->warn('Segredos redigidos em: '.$redacted->implode(', '));
        }

        return self::SUCCESS;
    }

    private function resolvePath(string $path): ?string
    {
        if (str_starts_with($path, '~/')) {
            $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null);

            return $home ? rtrim($home, '/').'/'.substr($path, 2) : null;
        }

        return base_path($path);
    }

    private function resolveOwner(): ?User
    {
        $email = $this->option('user');

        if (is_string($email) && $email !== '') {
            $user = User::where('email', $email)->where('is_admin', true)->first();

            if ($user === null) {
                $this->error("Administrador não encontrado: {$email}");
            }

            return $user;
        }

        $owners = User::where('is_admin', true)->limit(2)->get();

        if ($owners->count() === 1) {
            return $owners->first();
        }

        $this->error('Informe --user=<email-do-administrador> para definir o dono do perfil.');

        return null;
    }
}

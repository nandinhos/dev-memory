<?php

namespace App\Livewire\Admin;

use App\Enums\HarnessScope;
use App\Models\HarnessProfile;
use App\Models\Project;
use App\Services\HarnessProfileService;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

#[Title('Harness')]
class HarnessProfiles extends Component
{
    use WithFileUploads;
    use WithPagination;

    public ?string $expandedId = null;

    public string $scopeFilter = 'all';

    public bool $showImportModal = false;

    public string $bundleJson = '';

    public mixed $bundleFile = null;

    public string $importName = '';

    public ?string $importProjectId = null;

    public function updatedScopeFilter(): void
    {
        $this->resetPage();
    }

    public function toggle(string $id): void
    {
        $this->expandedId = $this->expandedId === $id ? null : $id;
    }

    public function delete(string $id): void
    {
        $deleted = $this->ownedProfilesQuery()->whereKey($id)->delete();

        if ($deleted === 0) {
            $this->dispatch('show-toast', message: 'Perfil não encontrado ou sem permissão', type: 'erro');

            return;
        }

        if ($this->expandedId === $id) {
            $this->expandedId = null;
        }

        $this->dispatch('show-toast', message: 'Perfil removido', type: 'aviso');
    }

    public function importBundle(HarnessProfileService $service): void
    {
        $raw = trim($this->bundleJson);

        if ($this->bundleFile !== null) {
            $raw = trim((string) file_get_contents($this->bundleFile->getRealPath()));
        }

        if ($raw === '') {
            $this->addError('bundleJson', 'Informe o JSON do bundle ou envie um arquivo .harness.json.');

            return;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            $this->addError('bundleJson', 'JSON inválido. Verifique a estrutura do bundle.');

            return;
        }

        $projectId = null;
        if ($this->importProjectId) {
            $projectId = Project::where('id', $this->importProjectId)
                ->where('user_id', auth()->id())
                ->value('id');
        }

        try {
            $profile = $service->importBundle(
                bundle: $decoded,
                owner: auth()->user(),
                overrideName: trim($this->importName) !== '' ? trim($this->importName) : null,
                projectId: $projectId,
            );
        } catch (\InvalidArgumentException $e) {
            $this->addError('bundleJson', $e->getMessage());

            return;
        }

        $this->bundleJson = '';
        $this->bundleFile = null;
        $this->importName = '';
        $this->importProjectId = null;
        $this->showImportModal = false;
        $this->expandedId = $profile->id;

        $this->dispatch('show-toast', message: "Bundle importado: {$profile->harness->label()} ({$profile->name} v{$profile->version})", type: 'sucesso');
    }

    private function ownedProfilesQuery(): Builder
    {
        $userId = auth()->id();

        return HarnessProfile::query()->where(function (Builder $query) use ($userId) {
            $query->where('user_id', $userId)
                ->orWhereNull('user_id');
        });
    }

    public function render()
    {
        $query = $this->ownedProfilesQuery()
            ->with('project:id,name,slug')
            ->when(
                $this->scopeFilter !== 'all' && HarnessScope::tryFrom($this->scopeFilter) !== null,
                fn (Builder $q) => $q->where('scope', $this->scopeFilter),
            )
            ->orderBy('harness')
            ->orderBy('name');

        return view('livewire.admin.harness-profiles', [
            'profiles' => $query->paginate(20),
            'projects' => Project::where('user_id', auth()->id())->orderBy('name')->get(['id', 'name', 'slug']),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Enums\HarnessType;
use App\Models\HarnessProfile;
use App\Services\HarnessInstallerGenerator;
use App\Services\HarnessProfileService;
use Illuminate\Http\Response;

class HarnessInstallerController extends Controller
{
    public function __construct(
        private HarnessInstallerGenerator $generator,
        private HarnessProfileService $profileService,
    ) {}

    public function download(string $harness, string $name = 'default'): Response
    {
        $profile = $this->resolveProfile($harness, $name);

        if ($profile instanceof Response) {
            return $profile;
        }

        $script = $this->generator->generateScript($profile);

        return response($script, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"install-{$harness}-{$name}.sh\"",
        ]);
    }

    public function downloadBundle(string $harness, string $name = 'default'): Response
    {
        $profile = $this->resolveProfile($harness, $name);

        if ($profile instanceof Response) {
            return $profile;
        }

        $bundle = $this->profileService->exportBundle($profile);
        $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return response((string) $json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$harness}-{$name}.harness.json\"",
        ]);
    }

    private function resolveProfile(string $harness, string $name): HarnessProfile|Response
    {
        abort_unless(auth()->user()?->is_admin === true, 403);

        $harnessEnum = HarnessType::tryFrom($harness);

        if (! $harnessEnum) {
            return response("Harness inválido: {$harness}\n", 404, ['Content-Type' => 'text/plain']);
        }

        $user = auth()->user();
        $profile = HarnessProfile::where('harness', $harnessEnum->value)
            ->where('name', $name)
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user?->id)
                    ->orWhereNull('user_id');
            })
            ->first();

        if (! $profile) {
            return response("Perfil de harness não encontrado: {$harness}/{$name}\n", 404, ['Content-Type' => 'text/plain']);
        }

        return $profile;
    }
}

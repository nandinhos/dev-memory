<?php

namespace Tests\Unit;

use App\Enums\SkillScope;
use App\Services\Skills\SkillTierService;
use PHPUnit\Framework\TestCase;

class SkillTierServiceTest extends TestCase
{
    public function test_scope_labels_are_defined(): void
    {
        $this->assertSame('Projeto', SkillScope::PROJECT->label());
        $this->assertSame('Compartilhada', SkillScope::SHARED->label());
        $this->assertSame('Global', SkillScope::GLOBAL->label());
        $this->assertSame('Time', SkillScope::TEAM->label());
        $this->assertSame('Hub', SkillScope::HUB->label());
    }

    public function test_global_skill_respects_include_global_and_consume(): void
    {
        $svc = new SkillTierService();

        $this->assertTrue($svc->appliesToProject(
            ['scope' => 'global'],
            ['project' => 'x', 'consume' => ['global'], 'includeGlobal' => true],
        ));

        $this->assertFalse($svc->appliesToProject(
            ['scope' => 'global'],
            ['project' => 'x', 'consume' => ['shared'], 'includeGlobal' => true],
        ));

        $this->assertFalse($svc->appliesToProject(
            ['scope' => 'global'],
            ['project' => 'x', 'consume' => ['global'], 'includeGlobal' => false],
        ));
    }

    public function test_shared_skill_only_applies_to_listed_projects(): void
    {
        $svc = new SkillTierService();
        $skill = ['scope' => 'shared', 'projects' => ['a', 'b']];

        $this->assertTrue($svc->appliesToProject($skill, ['project' => 'a', 'consume' => ['shared']]));
        $this->assertFalse($svc->appliesToProject($skill, ['project' => 'c', 'consume' => ['shared']]));
        $this->assertFalse($svc->appliesToProject($skill, ['project' => 'a', 'consume' => ['global']]));
    }

    public function test_project_skill_only_for_owner(): void
    {
        $svc = new SkillTierService();
        $skill = ['scope' => 'project', 'projects' => ['bca_scrap_v2']];

        $this->assertTrue($svc->appliesToProject($skill, ['project' => 'bca_scrap_v2', 'consume' => ['project']]));
        $this->assertFalse($svc->appliesToProject($skill, ['project' => 'outro', 'consume' => ['project']]));
    }

    public function test_harness_dirs_maps_known_harnesses(): void
    {
        $svc = new SkillTierService();
        $dirs = $svc->harnessDirs(['claude', 'codex', 'unknown']);

        $this->assertSame(['claude' => '.claude/skills', 'codex' => '.codex/skills'], $dirs);
    }
}

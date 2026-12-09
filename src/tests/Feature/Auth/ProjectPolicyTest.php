<?php

namespace Tests\Feature\Auth;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// プロジェクトはメンバーだけが見られる・変えられる（docs/api.md 1章「権限」）
class ProjectPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_members_can_view_and_update_project(): void
    {
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member);

        $this->assertTrue($member->can('view', $project));
        $this->assertTrue($member->can('update', $project));
        $this->assertFalse($outsider->can('view', $project));
        $this->assertFalse($outsider->can('update', $project));
    }

    public function test_creator_who_is_not_member_cannot_view(): void
    {
        // 作った人も members に入れる決まり（docs/db.md §2）。入っていなければ見られない
        $creator = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $creator->id]);

        $this->assertFalse($creator->can('view', $project));
    }
}

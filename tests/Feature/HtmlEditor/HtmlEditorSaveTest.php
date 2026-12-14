<?php

namespace Tests\Feature\HtmlEditor;

use App\Project;
use App\ProjectDescription;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HtmlEditorSaveTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $user = User::query()->whereNotNull('email_verified_at')->get()->first(fn (User $u) => $u->can('Html editor'));
        if (! $user) {
            $this->markTestSkipped('Нет пользователя с правом Html editor');
        }

        return $user;
    }

    private function project(User $user): Project
    {
        return Project::query()->create([
            'user_id' => $user->id,
            'project_name' => 'Тест промежуточного сохранения',
            'short_description' => 'тест',
        ]);
    }

    public function testAjaxCreateReturnsEditUrlAndUpdateSavesInPlace(): void
    {
        $user = $this->user();
        $project = $this->project($user);

        $create = $this->actingAs($user)->postJson(route('save.description'), [
            'project_id' => $project->id,
            'title' => '  Главная —   блок преимуществ ',
            'description' => '<p>Первая версия текста</p>',
        ]);
        $create->assertOk()->assertJson(['ok' => true]);
        $id = (int) $create->json('id');
        $this->assertSame(route('edit.description', $id), $create->json('edit_url'));
        $this->assertSame(route('save.edit.description'), $create->json('update_url'));
        $this->assertSame('Главная — блок преимуществ', ProjectDescription::query()->findOrFail($id)->title);

        $this->actingAs($user)->postJson(route('save.edit.description'), [
            'description_id' => $id,
            'title' => 'Главная — FAQ',
            'description' => '<p>Вторая версия текста</p>',
        ])->assertOk()->assertJson(['ok' => true, 'id' => $id]);

        $saved = ProjectDescription::query()->findOrFail($id);
        $this->assertSame('<p>Вторая версия текста</p>', $saved->description);
        $this->assertSame('Главная — FAQ', $saved->title);

        $this->actingAs($user)->get(route('HTML.editor', ['project' => $project->id]))
            ->assertOk()
            ->assertSee('cabinet-he-text-link--titled')
            ->assertSee('Главная — FAQ');
        $this->actingAs($user)->get(route('edit.description', $id))
            ->assertOk()
            ->assertSee('value="Главная — FAQ"', false);

        $this->actingAs($user)->postJson(route('save.edit.description'), [
            'description_id' => $id,
            'title' => '   ',
            'description' => '<p>Вторая версия текста</p>',
        ])->assertOk();
        $this->assertNull(ProjectDescription::query()->findOrFail($id)->title);
        $this->assertSame(1, ProjectDescription::query()->where('project_id', $project->id)->count());
    }

    public function testAjaxEmptyTextIs422(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        $description = ProjectDescription::query()->create(['project_id' => $project->id, 'description' => '<p>Текст для теста</p>']);

        $this->actingAs($user)->postJson(route('save.edit.description'), [
            'description_id' => $description->id,
            'description' => '<p>&nbsp;</p><p>&nbsp;</p>',
        ])->assertStatus(422)->assertJson(['ok' => false]);
    }

    public function testAjaxForeignDescriptionIs404(): void
    {
        $user = $this->user();
        $otherUserId = User::query()->where('id', '!=', $user->id)->value('id');
        if (! $otherUserId) {
            $this->markTestSkipped('Нужен второй пользователь');
        }
        $foreign = Project::query()->create(['user_id' => $otherUserId, 'project_name' => 'чужой', 'short_description' => 'x']);
        $description = ProjectDescription::query()->create(['project_id' => $foreign->id, 'description' => '<p>Чужой текст</p>']);

        $this->actingAs($user)->postJson(route('save.edit.description'), [
            'description_id' => $description->id,
            'description' => '<p>Попытка перезаписи</p>',
        ])->assertNotFound();
    }

    public function testCannotDeleteForeignTextOrProject(): void
    {
        $user = $this->user();
        $otherUserId = User::query()->where('id', '!=', $user->id)->value('id');
        if (! $otherUserId) {
            $this->markTestSkipped('Нужен второй пользователь');
        }
        $foreign = Project::query()->create(['user_id' => $otherUserId, 'project_name' => 'чужой', 'short_description' => 'x']);
        $description = ProjectDescription::query()->create(['project_id' => $foreign->id, 'description' => '<p>Чужой текст</p>']);

        $this->actingAs($user)->delete(route('delete.description', $description->id))->assertNotFound();
        $this->actingAs($user)->delete(route('delete.project', $foreign->id))->assertNotFound();
        $this->actingAs($user)->get('/project/delete/' . $foreign->id)->assertStatus(405);

        $this->assertNotNull(ProjectDescription::query()->find($description->id));
        $this->assertNotNull(Project::query()->find($foreign->id));
    }

    public function testOwnerCanDeleteTextAndProject(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        $first = ProjectDescription::query()->create(['project_id' => $project->id, 'description' => '<p>Первый</p>']);

        $this->actingAs($user)->delete(route('delete.description', $first->id))->assertRedirect();
        $this->assertNull(ProjectDescription::query()->find($first->id));

        $this->actingAs($user)->delete(route('delete.project', $project->id))->assertRedirect();
        $this->assertNull(Project::query()->find($project->id));
    }

    public function testNativeSubmitStillRedirects(): void
    {
        $user = $this->user();
        $project = $this->project($user);

        $this->actingAs($user)->post(route('save.description'), [
            'project_id' => $project->id,
            'description' => '<p>Сохранить и выйти</p>',
            'exit' => 1,
        ])->assertRedirect(route('HTML.editor', ['project' => $project->id]));
    }
}

<?php

namespace Tests\Feature\Wordstat;

use App\User;
use App\Wordstat\WordstatGroup;
use App\Wordstat\WordstatPhrase;
use App\Wordstat\WordstatPreset;
use App\Wordstat\WordstatProject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WordstatEditingTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $user = User::query()->whereNotNull('email_verified_at')->get()->first(fn (User $u) => $u->can('Wordstat keywords'));
        if (! $user) {
            $this->markTestSkipped('Нет пользователя с правом Wordstat keywords');
        }

        return $user;
    }

    private function seedProject(User $user): array
    {
        $project = WordstatProject::query()->create(['user_id' => $user->id, 'domain' => 'example.ru', 'region_ids' => [213]]);
        $a = WordstatGroup::query()->create(['project_id' => $project->id, 'name' => 'А']);
        $b = WordstatGroup::query()->create(['project_id' => $project->id, 'name' => 'Б']);
        $p1 = WordstatPhrase::query()->create(['project_id' => $project->id, 'group_id' => $a->id, 'phrase' => 'окна', 'phrase_key' => 'окна', 'freq' => 1000, 'source' => 'manual']);
        $p2 = WordstatPhrase::query()->create(['project_id' => $project->id, 'group_id' => $a->id, 'phrase' => 'окна пвх', 'phrase_key' => 'окна пвх', 'freq' => 300, 'source' => 'left']);

        return [$project, $a, $b, $p1, $p2];
    }

    public function testBulkMoveMinusAndMerge(): void
    {
        $user = $this->user();
        [$project, $a, $b, $p1, $p2] = $this->seedProject($user);

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.phrases.bulk', $project->id), ['ids' => [$p2->id], 'action' => 'move', 'group_id' => $b->id])
            ->assertOk()->assertJson(['affected' => 1]);
        $this->assertSame($b->id, (int) $p2->fresh()->group_id);

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.phrases.bulk', $project->id), ['ids' => [$p1->id], 'action' => 'minus'])->assertOk();
        $this->assertSame('minus', $p1->fresh()->status);

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.groups.merge', [$project->id, $b->id]), ['target_id' => $a->id])->assertOk();
        $this->assertNull(WordstatGroup::query()->find($b->id));
        $this->assertSame($a->id, (int) $p2->fresh()->group_id);

        $list = $this->actingAs($user)->getJson(route('pages.wordstat-keywords.phrases', $project->id) . '?group_id=' . $a->id);
        $list->assertOk();
        $this->assertSame(['окна пвх'], array_column($list->json('phrases'), 'phrase'));

        $copyActive = $this->actingAs($user)->getJson(route('pages.wordstat-keywords.phrases.copy', $project->id) . '?group_id=' . $a->id . '&sort=phrase&dir=asc');
        $copyActive->assertOk()->assertJson(['ok' => true, 'count' => 1, 'text' => 'окна пвх']);

        $copyFreq = $this->actingAs($user)->getJson(route('pages.wordstat-keywords.phrases.copy', $project->id) . '?group_id=' . $a->id . '&mode=freq&sort=phrase&dir=asc');
        $copyFreq->assertOk()->assertJson(['ok' => true, 'count' => 1, 'text' => "Фраза\tЧастота в Wordstat\nокна пвх\t300"]);

        $copyAll = $this->actingAs($user)->getJson(route('pages.wordstat-keywords.phrases.copy', $project->id) . '?group_id=' . $a->id . '&mode=all&sort=phrase&dir=asc');
        $copyAll->assertOk()->assertJson([
            'ok' => true,
            'count' => 1,
            'text' => "Группа\tФраза\tЧастота в Wordstat\tФразовая частота\tОткуда\nА\tокна пвх\t300\t\tЗапрос с вашей фразой",
        ]);

        $copyMinus = $this->actingAs($user)->getJson(route('pages.wordstat-keywords.phrases.copy', $project->id) . '?group_id=' . $a->id . '&status=minus');
        $copyMinus->assertOk()->assertJson(['ok' => true, 'count' => 1, 'text' => 'окна']);
    }

    public function testRenameGroupRejectsDuplicateName(): void
    {
        $user = $this->user();
        [$project, $a] = $this->seedProject($user);
        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.groups.update', [$project->id, $a->id]), ['name' => 'Б'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.groups.update', [$project->id, $a->id]), ['name' => 'Окна'])
            ->assertOk()->assertJson(['group' => ['name' => 'Окна']]);
    }

    public function testCreateGroupAndViewSeveralGroups(): void
    {
        $user = $this->user();
        [$project, $a, $b, $p1] = $this->seedProject($user);

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.groups.store', $project->id), ['name' => 'А'])->assertStatus(422);
        $created = $this->actingAs($user)->postJson(route('pages.wordstat-keywords.groups.store', $project->id), ['name' => '  Новая   группа '])
            ->assertOk()->assertJson(['group' => ['name' => 'Новая группа', 'count' => 0]]);
        $c = (int) $created->json('group.id');

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.phrases.bulk', $project->id), ['ids' => [$p1->id], 'action' => 'move', 'group_id' => $c])->assertOk();
        WordstatPhrase::query()->create(['project_id' => $project->id, 'group_id' => $b->id, 'phrase' => 'двери', 'phrase_key' => 'двери', 'freq' => 50, 'source' => 'manual']);

        $list = $this->actingAs($user)->getJson(route('pages.wordstat-keywords.phrases', $project->id) . '?group_ids=' . $c . ',' . $b->id);
        $list->assertOk();
        $phrases = array_column($list->json('phrases'), 'phrase');
        sort($phrases);
        $this->assertSame(['двери', 'окна'], $phrases);

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.phrases.bulk', $project->id), ['ids' => [$p1->id], 'action' => 'delete'])->assertOk();
        $this->assertNull(WordstatPhrase::query()->find($p1->id));

        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.groups.destroy', [$project->id, $b->id]))->assertOk();
        $this->assertSame(0, WordstatPhrase::query()->where('group_id', $b->id)->count());
    }

    public function testClearRemovesAllGroupsAndPhrases(): void
    {
        $user = $this->user();
        [$project, $a, $b, $p1, $p2] = $this->seedProject($user);
        WordstatPhrase::query()->whereKey($p1->id)->update(['status' => 'minus']);

        $res = $this->actingAs($user)->postJson(route('pages.wordstat-keywords.clear', $project->id));
        $res->assertOk()->assertJson(['ok' => true, 'groups' => 2, 'phrases' => 2]);
        $this->assertSame(0, WordstatGroup::query()->where('project_id', $project->id)->count());
        $this->assertSame(0, WordstatPhrase::query()->where('project_id', $project->id)->count());

        $empty = $this->actingAs($user)->postJson(route('pages.wordstat-keywords.clear', $project->id));
        $empty->assertOk()->assertJson(['ok' => true, 'groups' => 0, 'phrases' => 0]);
    }

    public function testPresetCrudAndOwnership(): void
    {
        $user = $this->user();
        $res = $this->actingAs($user)->postJson(route('pages.wordstat-keywords.presets.store'), [
            'title' => 'Москва, обе колонки', 'settings' => ['region_ids' => [213], 'left_limit' => 500],
        ]);
        $res->assertOk()->assertJson(['preset' => ['title' => 'Москва, обе колонки', 'mine' => true]]);
        $this->assertSame(500, WordstatPreset::query()->find($res->json('preset.id'))->settings['left_limit']);

        $foreign = WordstatPreset::query()->create(['user_id' => 999001, 'title' => 'чужой', 'settings' => []]);
        $this->actingAs($user)->postJson(route('pages.wordstat-keywords.presets.destroy', $foreign->id))->assertNotFound();
    }

    public function testExportReturnsXlsx(): void
    {
        $user = $this->user();
        [$project] = $this->seedProject($user);
        $res = $this->actingAs($user)->get(route('pages.wordstat-keywords.export', $project->id));
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $res->headers->get('content-type'));
    }

    public function testPhrasesPaginationAndSearchAcrossAllPages(): void
    {
        $user = $this->user();
        [$project, $a, $b] = $this->seedProject($user);
        WordstatPhrase::query()->create(['project_id' => $project->id, 'group_id' => $b->id, 'phrase' => 'редкая фраза хвост', 'phrase_key' => 'редкая фраза хвост', 'freq' => 10, 'source' => 'left']);

        $url = route('pages.wordstat-keywords.phrases', $project->id) . '?group_ids=' . $a->id . ',' . $b->id;
        $p1 = $this->actingAs($user)->getJson($url . '&per_page=2&page=1')->assertOk();
        $p1->assertJson(['total' => 3, 'page' => 1, 'per_page' => 2, 'last_page' => 2]);
        $this->assertCount(2, $p1->json('phrases'));

        $p2 = $this->actingAs($user)->getJson($url . '&per_page=2&page=2')->assertOk();
        $p2->assertJson(['total' => 3, 'page' => 2, 'last_page' => 2]);
        $this->assertSame(['редкая фраза хвост'], array_column($p2->json('phrases'), 'phrase'));

        // Поиск находит фразу со второй страницы на странице 1
        $found = $this->actingAs($user)->getJson($url . '&per_page=2&page=1&q=' . urlencode('хвост'))->assertOk();
        $found->assertJson(['total' => 1, 'page' => 1, 'last_page' => 1]);
        $this->assertSame(['редкая фраза хвост'], array_column($found->json('phrases'), 'phrase'));

        // Сортировка по группе работает на сервере
        $byGroup = $this->actingAs($user)->getJson($url . '&sort=group&dir=desc')->assertOk();
        $this->assertSame('редкая фраза хвост', $byGroup->json('phrases.0.phrase'));
    }
}

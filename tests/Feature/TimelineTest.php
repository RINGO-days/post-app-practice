<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/reply.md「タイムラインが変わっていないことの確認」（#16〜19）
 */
class TimelineTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $other;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create(['name' => 'はるか']);
        $this->other = User::factory()->create(['name' => 'だいち']);
        $this->category = Category::create(['name' => '雑記']);
    }

    private function makePost(User $author, string $title): Post
    {
        return Post::create([
            'user_id' => $author->id,
            'category_id' => $this->category->id,
            'title' => $title,
            'content' => '本文',
        ]);
    }

    // 16. 一覧の表示
    public function test_一覧が新しい順に表示される(): void
    {
        $old = $this->makePost($this->other, '古いポスト');
        $new = $this->makePost($this->other, '新しいポスト');
        $old->forceFill(['created_at' => now()->subDay()])->save();

        $this->actingAs($this->me)
            ->get(route('posts.index'))
            ->assertOk()
            ->assertSeeInOrder(['新しいポスト', '古いポスト']);
    }

    // 17. タイトルのリンク
    public function test_タイトルが詳細画面へのリンクになっている(): void
    {
        $post = $this->makePost($this->other, 'リンクになるタイトル');

        $this->actingAs($this->me)
            ->get(route('posts.index'))
            ->assertSee('<a href="'.route('posts.show', $post).'">リンクになるタイトル</a>', false);
    }

    // 18. 編集・削除ボタン
    public function test_編集と削除は自分のポストにだけ出る(): void
    {
        $mine = $this->makePost($this->me, '自分のポスト');
        $theirs = $this->makePost($this->other, '他人のポスト');

        $this->actingAs($this->me)
            ->get(route('posts.index'))
            ->assertSee('href="'.route('posts.edit', $mine).'"', false)
            ->assertSee('action="'.route('posts.destroy', $mine).'"', false)
            ->assertDontSee('href="'.route('posts.edit', $theirs).'"', false)
            ->assertDontSee('action="'.route('posts.destroy', $theirs).'"', false);
    }

    // 19. ポストの編集・削除
    public function test_自分のポストは編集と削除ができ他人のポストは403になる(): void
    {
        $mine = $this->makePost($this->me, '自分のポスト');
        $theirs = $this->makePost($this->other, '他人のポスト');
        $this->actingAs($this->me);

        $this->get(route('posts.edit', $mine))->assertOk();
        $this->put(route('posts.update', $mine), [
            'title' => '更新後のタイトル',
            'content' => '更新後の本文',
            'category_id' => $this->category->id,
        ])->assertRedirect(route('posts.index'));
        $this->assertSame('更新後のタイトル', $mine->fresh()->title);

        $this->get(route('posts.edit', $theirs))->assertForbidden();
        $this->put(route('posts.update', $theirs), [
            'title' => '乗っ取り',
            'content' => '乗っ取り',
            'category_id' => $this->category->id,
        ])->assertForbidden();
        $this->delete(route('posts.destroy', $theirs))->assertForbidden();
        $this->assertDatabaseHas('posts', ['id' => $theirs->id, 'title' => '他人のポスト']);

        $this->delete(route('posts.destroy', $mine))->assertRedirect(route('posts.index'));
        $this->assertDatabaseMissing('posts', ['id' => $mine->id]);
    }
}

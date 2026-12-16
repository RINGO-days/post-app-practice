<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\Reply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/reply.md「テスト観点」に対応するテスト（番号は設計書の # と同じ）
 */
class ReplyTest extends TestCase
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

    private function makePost(?User $author = null, string $title = 'ポストのタイトル'): Post
    {
        return Post::create([
            'user_id' => ($author ?? $this->other)->id,
            'category_id' => $this->category->id,
            'title' => $title,
            'content' => 'ポストの本文です。',
        ]);
    }

    private function makeReply(Post $post, User $author, string $content = 'リプライです'): Reply
    {
        return Reply::create([
            'user_id' => $author->id,
            'post_id' => $post->id,
            'content' => $content,
        ]);
    }

    // 1. 詳細の表示
    public function test_詳細画面にポストとリプライが表示される(): void
    {
        $post = $this->makePost(title: '詳細で見るポスト');
        $this->makeReply($post, $this->other, '最初のリプライ');

        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertOk()
            ->assertSee('詳細で見るポスト')
            ->assertSee('ポストの本文です。')
            ->assertSee('だいち')
            ->assertSee('最初のリプライ');
    }

    // 2. 他のポストのリプライは出ない
    public function test_他のポストのリプライは表示されない(): void
    {
        $post = $this->makePost();
        $another = $this->makePost(title: '別のポスト');
        $this->makeReply($post, $this->other, 'このポストへのリプライ');
        $this->makeReply($another, $this->other, '別のポストへのリプライ');

        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertSee('このポストへのリプライ')
            ->assertDontSee('別のポストへのリプライ');
    }

    // 3. リプライの順序
    public function test_リプライは古い順に並ぶ(): void
    {
        $post = $this->makePost();
        $new = $this->makeReply($post, $this->other, '新しいリプライ');
        $old = $this->makeReply($post, $this->me, '古いリプライ');
        $new->forceFill(['created_at' => now()->subHour()])->save();
        $old->forceFill(['created_at' => now()->subHours(3)])->save();

        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertSeeInOrder(['古いリプライ', '新しいリプライ']);
    }

    // 4. リプライがないとき
    public function test_リプライがないときは空の表示が出る(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertOk()
            ->assertSee('まだリプライがありません。');
    }

    // 5. 送信できる
    public function test_リプライを送ると増えて詳細画面に戻る(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->me)
            ->post(route('replies.store', $post), ['content' => 'はじめまして'])
            ->assertRedirect(route('posts.show', $post));

        $this->assertDatabaseHas('replies', [
            'user_id' => $this->me->id,
            'post_id' => $post->id,
            'content' => 'はじめまして',
        ]);

        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertSee('はじめまして')
            ->assertDontSee('まだリプライがありません。');
    }

    // 6. 本文が空
    public function test_本文が空だとエラーになりリプライは増えない(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->me)
            ->from(route('posts.show', $post))
            ->post(route('replies.store', $post), ['content' => ''])
            ->assertRedirect(route('posts.show', $post))
            ->assertSessionHasErrors(['content' => '本文を入力してください。']);

        $this->assertDatabaseCount('replies', 0);
    }

    public function test_本文が空のときエラー文が画面に出る(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->me)
            ->from(route('posts.show', $post))
            ->followingRedirects()
            ->post(route('replies.store', $post), ['content' => ''])
            ->assertSee('本文を入力してください。');
    }

    public function test_入力欄にブラウザ標準の必須チェックを付けない(): void
    {
        $post = $this->makePost();

        // required 属性があると、ブラウザの英語/標準メッセージが先に出て、日本語のエラーが見えなくなる
        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertSee('<textarea id="content" name="content">', false);
    }

    // 7. 空白だけ
    public function test_空白だけの本文は空として弾かれる(): void
    {
        $post = $this->makePost();

        foreach (['   ', '　　　', " \n 　 "] as $blank) {
            $this->actingAs($this->me)
                ->from(route('posts.show', $post))
                ->post(route('replies.store', $post), ['content' => $blank])
                ->assertSessionHasErrors(['content' => '本文を入力してください。']);
        }

        $this->assertDatabaseCount('replies', 0);
    }

    // 8. 文字数の境界
    public function test_140字ちょうどは保存できる(): void
    {
        $post = $this->makePost();
        $text = str_repeat('あ', 140);

        $this->actingAs($this->me)
            ->post(route('replies.store', $post), ['content' => $text])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('posts.show', $post));

        $this->assertDatabaseHas('replies', ['post_id' => $post->id, 'content' => $text]);
    }

    public function test_141字は保存されず日本語のエラーが出る(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->me)
            ->from(route('posts.show', $post))
            ->post(route('replies.store', $post), ['content' => str_repeat('あ', 141)])
            ->assertSessionHasErrors(['content' => '本文は140字以内で入力してください。']);

        $this->assertDatabaseCount('replies', 0);
    }

    // 9. 自分のリプライを消せる
    public function test_自分のリプライは削除できる(): void
    {
        $post = $this->makePost();
        $reply = $this->makeReply($post, $this->me);

        $this->actingAs($this->me)
            ->delete(route('replies.destroy', $reply))
            ->assertRedirect(route('posts.show', $post));

        $this->assertDatabaseMissing('replies', ['id' => $reply->id]);
    }

    // 10. 他人のリプライは消せない
    public function test_他人のリプライは削除できない(): void
    {
        $post = $this->makePost();
        $reply = $this->makeReply($post, $this->other);

        $this->actingAs($this->me)
            ->delete(route('replies.destroy', $reply))
            ->assertForbidden();

        $this->assertDatabaseHas('replies', ['id' => $reply->id]);
    }

    // 11. 削除ボタンの出し分け
    public function test_削除ボタンは自分のリプライにだけ出る(): void
    {
        $post = $this->makePost();
        $mine = $this->makeReply($post, $this->me, '自分のリプライ');
        $theirs = $this->makeReply($post, $this->other, '他人のリプライ');

        $this->actingAs($this->me)
            ->get(route('posts.show', $post))
            ->assertSee('action="'.route('replies.destroy', $mine).'"', false)
            ->assertDontSee('action="'.route('replies.destroy', $theirs).'"', false);
    }

    // 12. ログインしていない人
    public function test_ログインしていないとどの操作もログイン画面へ移動する(): void
    {
        $post = $this->makePost();
        $reply = $this->makeReply($post, $this->other);

        $this->get(route('posts.show', $post))->assertRedirect(route('login'));
        $this->post(route('replies.store', $post), ['content' => 'こんにちは'])->assertRedirect(route('login'));
        $this->delete(route('replies.destroy', $reply))->assertRedirect(route('login'));

        $this->assertDatabaseCount('replies', 1);
        $this->assertDatabaseMissing('replies', ['content' => 'こんにちは']);
    }

    // 13. 存在しないポスト
    public function test_存在しないポストやリプライは404になる(): void
    {
        $this->actingAs($this->me);

        $this->get('/posts/999999')->assertNotFound();
        $this->post('/posts/999999/replies', ['content' => 'こんにちは'])->assertNotFound();
        $this->delete('/replies/999999')->assertNotFound();
    }

    // 14. ポストを消したとき
    public function test_リプライ付きのポストを削除するとリプライも消える(): void
    {
        $post = $this->makePost($this->me);
        $this->makeReply($post, $this->other, 'リプライ1');
        $this->makeReply($post, $this->me, 'リプライ2');

        $this->actingAs($this->me)
            ->delete(route('posts.destroy', $post))
            ->assertRedirect(route('posts.index'));

        $this->assertDatabaseMissing('posts', ['id' => $post->id]);
        $this->assertDatabaseCount('replies', 0);
    }

    // 15. 本人以外の入力を信じない
    public function test_リクエストにuser_idを混ぜてもログイン中の人になる(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->me)
            ->post(route('replies.store', $post), [
                'content' => 'なりすまし',
                'user_id' => $this->other->id,
                'post_id' => 999999,
            ])
            ->assertRedirect(route('posts.show', $post));

        $this->assertDatabaseHas('replies', [
            'content' => 'なりすまし',
            'user_id' => $this->me->id,
            'post_id' => $post->id,
        ]);
    }
}

<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Xpressengine\Category\CategoryHandler;
use Xpressengine\Http\Request;
use Xpressengine\Plugins\Board\Components\Modules\BoardModule;
use Xpressengine\Plugins\Board\Components\Widgets\ArticleList\ArticleListWidget;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Board\Models\BoardGalleryThumb;
use Xpressengine\Plugins\Board\Plugin\Resources;
use Xpressengine\Plugins\Board\Services\BoardService;
use Xpressengine\User\Models\User;

class BoardPageTest extends TestCase
{
    use DatabaseTransactions;

    private $boardId;
    private $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->boardId = DB::table('instance_route')->where('url', 'board')
            ->where('module', BoardModule::getId())->value('instance_id');
        $this->author = User::where('login_id', 'admin')->firstOrFail();
    }

    private function createArticle(array $attributes = [])
    {
        return app('xe.board.handler')->add($attributes + [
            'instance_id' => $this->boardId,
            'title' => 'Board test', 'content' => 'Body', 'slug' => bin2hex(random_bytes(8)),
            'allow_comment' => '1', '_hashTags' => [],
        ], $this->author, app('xe.board.config')->get($this->boardId));
    }

    public function testFavoritesKeepTheAuthorWhenFilteredByCategory()
    {
        $reader = bin2hex(random_bytes(8));
        $user = new User;
        $user->forceFill([
            'login_id' => $reader, 'display_name' => $reader, 'email' => $reader.'@example.test',
            'rating' => 'user', 'status' => 'activated', 'password' => bcrypt($reader),
        ])->save();
        $categories = app(CategoryHandler::class);
        $category = $categories->createCate(['name' => $reader]);
        $item = $categories->createItem($category, ['word' => 'Selected']);
        $post = $this->createArticle(['category_item_id' => $item->id]);
        $other = $this->createArticle();
        $this->actingAs($user);
        foreach ([$post, $other] as $favorite) {
            app('xe.board.handler')->addFavorite($favorite->id, $user->id);
        }

        $config = clone app('xe.board.config')->get($this->boardId);
        $config->set('category', true);
        $config->set('favorite', true);
        $service = app(BoardService::class);
        $request = Request::create('/board', 'GET', ['category_item_id' => $item->id]);
        $list = $service->getItems($request, $config);
        self::assertSame(1, $list->total());
        self::assertSame($post->id, $list->first()->id);
        self::assertSame($this->author->id, $list->first()->user_id);
        $request->query->set('user_id', $user->id);
        self::assertSame(0, $service->getItems($request, $config)->total());
    }

    public function testTagsFollowSavedPositionAfterReordering()
    {
        $tags = ['alpha', 'bravo', 'charlie'];
        $post = $this->createArticle(['_hashTags' => $tags]);
        $order = [$tags[2], $tags[0], $tags[1]];
        app('xe.tag')->set($post->id, $order, $this->boardId);
        self::assertSame($order, $post->tags->pluck('word')->all());
    }

    public function testGuestCannotSeeOtherGuestPostsAsTheirOwn()
    {
        $post = $this->createArticle();
        Board::division($this->boardId)->whereKey($post->id)->update([
            'type' => BoardModule::getId(), 'user_id' => '', 'user_type' => Board::USER_TYPE_GUEST,
        ]);
        $options = ['@attributes' => ['title' => 'Posts'], 'board_id' => $this->boardId];
        $widget = new class($options) extends ArticleListWidget {
            public function renderSkin(array $data): string
            {
                return $data['list']->implode('id', ',');
            }
        };
        self::assertStringContainsString($post->id, $widget->render());
        $widget->setting($options + ['display_my_posts' => 'on']);
        self::assertSame('', $widget->render());
    }

    public function testEditingASlugNormalizesItWithoutTakingAnotherArticlesUrl()
    {
        $this->actingAs($this->author);
        $base = 'article-'.bin2hex(random_bytes(8));
        $post = $this->createArticle(['slug' => $base.'?a']);
        $post = Board::division($this->boardId)->findOrFail($post->id);
        self::assertSame($base.'a', $post->boardSlug->slug);

        $this->createArticle(['slug' => $base.'b']);
        $config = app('xe.board.config')->get($this->boardId);
        $args = [
            'instance_id' => $this->boardId, 'title' => 'Updated article',
            'content' => 'Updated body', '_files' => [], '_hashTags' => [],
        ];
        $handler = app('xe.board.handler');
        $handler->put($post, $args + ['slug' => $base.'a?'], $config);
        self::assertSame($base.'a', $post->boardSlug()->value('slug'));

        $handler->put($post, $args + ['slug' => $base.'?b'], $config);
        $this->get('/board/'.$base.'b-1?from=list')->assertOk()->assertSee('Updated article');
    }

    public function testSeoSkipsAMissingThumbnailFile()
    {
        $disk = Storage::fake('private');
        $post = $this->createArticle();
        $file = app('xe.storage')->create(
            file_get_contents(__DIR__.'/../icon.png'), 'editor', 'cover.png', 'private', null, $this->author
        );
        BoardGalleryThumb::create([
            'target_id' => $post->id, 'board_thumbnail_file_id' => $file->id,
            'board_thumbnail_external_path' => '', 'board_thumbnail_path' => $file->getPathname(),
        ]);
        self::assertCount(1, $post->getImages());
        $disk->delete($file->getPathname());
        self::assertSame([], $post->getImages());
    }

    public function testMyPostsLabelUsesThePageLanguage()
    {
        Resources::putLang();
        $this->actingAs($this->author);
        $this->get('/board?_l=en&user_id='.$this->author->id)->assertOk()
            ->assertSeeText('My posts')->assertDontSeeText('내가 쓴 글');
    }

    public function testDetailAndModalExposeTheCommentCountForTheCurrentPost()
    {
        $this->actingAs($this->author);
        $slug = bin2hex(random_bytes(8));
        $post = $this->createArticle(['slug' => $slug]);
        Board::division($this->boardId)->whereKey($post->id)->update(['comment_count' => 1234]);
        $counter = '<span data-xe-comment-count="'.$post->getUid().'">1,234</span>';

        $this->get('/board/'.$slug)->assertOk()->assertSee($counter, false);
        $modal = $this->getJson('/board/show/modal/'.$post->id)->assertOk();
        self::assertStringContainsString($counter, $modal->json('result'));
    }

    public function testAttachmentAndShareLinksHaveKoreanLabels()
    {
        Resources::putLang();
        $this->actingAs($this->author);
        Storage::fake('private');
        $file = app('xe.storage')->create('attachment', 'editor', 'note.txt', 'private', null, $this->author);
        $slug = bin2hex(random_bytes(8));
        $this->createArticle(['slug' => $slug, '_files' => [$file->id]]);
        $this->get('/board/'.$slug.'?_l=ko')->assertOk()
            ->assertSee('<span class="xe-sr-only">공유</span>', false)
            ->assertSee('<span class="blind">첨부파일 목록</span>', false);
    }
}

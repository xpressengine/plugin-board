<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function detailPageSizes()
    {
        foreach (['guest', 'admin'] as $reader) {
            yield $reader.' zero' => [$reader, 0, 10, 2];
            yield $reader.' invalid' => [$reader, 'invalid', 10, 2];
            yield $reader.' one' => [$reader, 1, 1, 11];
            yield $reader.' string one' => [$reader, '1', 1, 11];
        }
    }

    #[DataProvider('detailPageSizes')]
    public function testDetailPagesUseTheInheritedPageSizeWithoutChangingIt($reader, $size, $expectedSize, $expectedPage)
    {
        $configs = app('xe.board.config');
        $global = $configs->getDefault();
        // ConfigEntity::set casts numeric strings to integers.
        $global->fill(['vars' => json_encode(['perPage' => $size] + $global->getPureAll())]);
        $configs->modify($global);
        $configs->modify($configs->get($this->boardId)->set('perPage', null));

        $marker = bin2hex(random_bytes(8));
        $ids = [];
        for ($i = 0; $i < 11; ++$i) {
            $ids[] = $this->createArticle(['title' => $marker.' '.$i])->id;
        }
        $post = Board::division($this->boardId)->whereIn('id', $ids)->orderBy('head')->firstOrFail();
        $url = $post->boardSlug->slug.'?title_pure_content='.$marker;

        if ($reader === 'admin') {
            $this->actingAs($this->author);
        }
        foreach (['/board/', '/archives/'] as $path) {
            $this->get($path.$url)->assertOk()->assertSeeText($post->title);
            $page = \XePresenter::getData()['paginate'];
            self::assertSame($expectedSize, $page->perPage());
            self::assertSame($expectedPage, $page->currentPage());
            self::assertSame($post->id, $page->first()->id);
            self::assertSame($size, $configs->getDefault()->get('perPage'));
            self::assertNull($configs->get($this->boardId)->getPure('perPage'));
        }
    }

    public function testDetailPaginationRejectsPartlyNumericOverridesWithoutCoreInterception()
    {
        $configs = app('xe.board.config');
        $config = $configs->get($this->boardId);
        $marker = bin2hex(random_bytes(8));
        $first = $this->createArticle(['title' => $marker]);
        $second = $this->createArticle(['title' => $marker]);
        $config->set('perPage', '1post');
        $service = new BoardService(app('xe.board.handler'), $configs);

        $request = Request::create('/board', 'GET', ['title_pure_content' => $marker]);
        $page = $service->getItems($request, $config, $first->head < $second->head ? $first->id : $second->id);
        self::assertSame(1, $request->query('page'));
        self::assertSame(10, $page->perPage());
        self::assertCount(2, $page);
        self::assertSame('1post', $config->get('perPage'));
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

    public function testManagerSearchKeepsEscapedKeywordsWithinTheSelectedColumns()
    {
        $this->actingAs($this->author);
        $marker = bin2hex(random_bytes(6));
        foreach (['A&B', 'A&amp;B', '5 < 7'] as $term) {
            foreach (['title', 'body'] as $column) {
                $this->post('/board/store', [
                    'title' => $column === 'title' ? $marker . $term : 'Other title',
                    'content' => $column === 'body'
                        ? '<p>' . $marker . htmlspecialchars($term, ENT_COMPAT, 'UTF-8', false) . '</p>' : 'Other body',
                    'slug' => bin2hex(random_bytes(8)), 'display' => Board::DISPLAY_VISIBLE, 'allow_comment' => '1',
                ])->assertRedirect()->assertSessionHasNoErrors();
            }
        }

        foreach (['title', 'pure_content', 'title_pure_content'] as $target) {
            foreach (['A&B' => 2, 'A&amp;B' => 2, '5 < 7' => 1] as $term => $count) {
                $this->withSession([config('auth.admin.session') => time() + 600]);
                $this->get(route('settings.board.board.docs.index', [
                    'search_target' => $target, 'search_keyword' => $marker . $term,
                ], false))->assertOk();
                $page = \XePresenter::getData()['documents'];
                self::assertSame($target === 'title_pure_content' ? 2 * $count : $count, $page->total());
                if ($target !== 'title_pure_content') {
                    foreach ($page as $row) {
                        self::assertStringContainsString($marker, $row->{$target});
                    }
                }
            }
        }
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

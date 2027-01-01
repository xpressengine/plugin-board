<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Xpressengine\Category\CategoryHandler;
use Xpressengine\Http\Request;
use Xpressengine\Plugins\Board\ArticleAttachments;
use Xpressengine\Plugins\Board\Components\Modules\BoardModule;
use Xpressengine\Plugins\Board\Components\Widgets\ArticleList\ArticleListWidget;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Board\Services\BoardService;
use Xpressengine\User\Models\User;

class ArticleRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    private function boardId($url)
    {
        return DB::table('instance_route')->where('url', $url)->value('instance_id');
    }

    private function postData($id)
    {
        return ['instance_id' => $id, 'title' => 'Example', 'slug' => bin2hex(random_bytes(7)),
            'content' => 'Article text', '_hashTags' => [], 'allow_comment' => '1'];
    }

    public function testMoreLinkMatchesAllSelectedCategoriesAndChildren()
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        $id = $this->boardId('board');
        $other = $this->boardId('notice');
        $categories = app(CategoryHandler::class);
        $category = $categories->createCate(['name' => 'Example']);
        $make = function ($word, $parent = null) use ($categories, $category) {
            return $categories->createItem($category, ['word' => $word, 'description' => '', 'parent_id' => $parent]);
        };
        $a = $make('A');
        $child = $make('Child', $a->id);
        $b = $make('B');
        $outside = $make('Outside');
        $configs = app('xe.board.config');
        $config = $configs->get($id)->set('category', true)->set('categoryId', $category->id);
        $configs->modify($config);
        $ids = [];
        foreach ([[$id, $a], [$id, $child], [$id, $b], [$id, $outside], [$other, $child]] as [$boardId, $item]) {
            $args = $this->postData($boardId) + ['category_item_id' => $item->id];
            $post = app('xe.board.handler')->add($args, $author, $configs->get($boardId));
            // XE 3.2.6 does not persist the module type on new documents.
            if ($post->type !== BoardModule::getId()) {
                Board::division($boardId)->whereKey($post->id)->update(['type' => BoardModule::getId()]);
            }
            $ids[] = $post->id;
        }
        $widget = new class(['@attributes' => ['title' => 'Selected'], 'board_id' => ['item' => [
            $id, 'category.' . $a->id, 'category.' . $b->id,
        ]], 'take' => 10, 'more' => true]) extends ArticleListWidget {
            public $result;
            public function renderSkin(array $data): string
            {
                $this->result = $data;
                return $data['list']->implode('id', ',');
            }
        };
        $widget->render();
        $data = $widget->result;
        self::assertTrue($data['more']);
        self::assertEqualsCanonicalizing(array_slice($ids, 0, 3), $data['list']->pluck('id')->all());
        $request = Request::create($data['urlMore']);
        self::assertSame('/board', $request->getPathInfo());
        $page = app(BoardService::class)->getItems($request, $config);
        self::assertSame(3, $page->total());
        self::assertEqualsCanonicalizing(array_slice($ids, 0, 3), $page->pluck('id')->all());

        $options = $widget->setting();
        $options['board_id']['item'] = [$id, $other];
        $widget->setting($options);
        $widget->render();
        self::assertFalse($widget->result['more']);
        self::assertNull($widget->result['urlMore']);

        $options['board_id']['item'] = [$id, 'category.'.$child->id];
        $widget->setting($options);
        $widget->render();
        $request = Request::create($widget->result['urlMore']);
        self::assertSame([$ids[1]], app(BoardService::class)->getItems($request, $config)->pluck('id')->all());
    }

    public function testStandaloneCoverIsCheckedButNotAddedToTheAttachmentList()
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        Storage::fake('private');
        $id = $this->boardId('board');
        $cover = app('xe.storage')->create(file_get_contents(__DIR__ . '/../icon.png'), 'editor', 'cover.png', 'private', null, $author);
        $args = $this->postData($id) + ['_files' => [], '_coverId' => $cover->id];
        $validated = ArticleAttachments::validate($args, $author);
        self::assertSame([], $validated['_files']);
        self::assertSame($cover->id, $validated['_coverId']);
        $cover->user_id = app('xe.keygen')->generate();
        $cover->save();
        $this->expectException(HttpException::class);
        ArticleAttachments::validate($args, $author);
    }

    public function testFailedCreateRestoresStandaloneCoverWithoutBodyFiles()
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        Storage::fake('private');
        $cover = app('xe.storage')->create(file_get_contents(__DIR__.'/../icon.png'), 'editor', 'cover.png', 'private', null, $author);
        $args = $this->postData($this->boardId('board')) + ['_coverId' => $cover->id];
        $args['title'] = '';
        $this->from('/board/create')->post('/board/store', $args)->assertRedirect('/board/create');
        $this->get('/board/create')->assertOk()
            ->assertSee('"coverId":"'.$cover->id.'"', false)
            ->assertSee('"files":[]', false);
    }

    public function testManagerCanRetainAnotherAuthorsCoverButCannotAttachItToTheBody()
    {
        $manager = User::where('login_id', 'admin')->firstOrFail();
        $marker = bin2hex(random_bytes(8));
        $author = new User;
        $author->forceFill([
            'login_id' => $marker, 'display_name' => $marker, 'email' => $marker.'@example.test',
            'rating' => 'user', 'status' => 'activated', 'password' => bcrypt($marker),
        ])->save();
        $this->actingAs($author);
        Storage::fake('private');
        $id = $this->boardId('board');
        $config = app('xe.board.config')->get($id);
        $handler = app('xe.board.handler');
        $storage = app('xe.storage');
        $cover = $storage->create(file_get_contents(__DIR__.'/../icon.png'), 'editor', 'cover.png', 'private', null, $author);
        $file = $storage->create('body', 'editor', 'body.txt', 'private', null, $author);
        $args = $this->postData($id) + ['_coverId' => $cover->id, '_files' => [$file->id]];
        $post = $handler->add($args, $author, $config);

        $this->actingAs($manager);
        $this->withSession(['_old_input' => $args])->get('/board/edit/'.$post->id)
            ->assertOk()->assertSee('"coverId":"'.$cover->id.'"', false)
            ->assertSee($file->id)->assertDontSee('cover.png');

        $args['title'] = 'Changed by manager';
        $handler->put(Board::division($id)->findOrFail($post->id), $args, $config);
        $saved = Board::division($id)->findOrFail($post->id);
        self::assertSame($args['title'], $saved->title);
        self::assertSame($cover->id, $saved->thumb->board_thumbnail_file_id);
        self::assertSame([$file->id], $saved->getFileIds());

        $args['_files'][] = $cover->id;
        try {
            $handler->put($saved, $args, $config);
            self::fail('A standalone cover cannot be reused as another author’s body attachment.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame([$file->id], Board::findOrFail($post->id)->getFileIds());
    }

    public function testRecoveryExcludesAnotherUsersFilesAndCover()
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        Storage::fake('private');
        $storage = app('xe.storage');
        $file = $storage->create('test', 'editor', 'restore.txt', 'private', null, $author);
        $other = $storage->create(file_get_contents(__DIR__.'/../icon.png'), 'editor', 'foreign.png', 'private', null, $author);
        $other->user_id = app('xe.keygen')->generate();
        $other->save();

        $this->withSession(['_old_input' => ['_files' => [$other->id, $file->id], '_coverId' => $other->id]])
            ->get('/board/create')->assertOk()->assertSee($file->id)->assertDontSee($other->id);
    }

    public function testFailedSubmissionRestoresFilesAndResubmitsOnce()
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        Storage::fake('private');
        $id = $this->boardId('board');
        $storage = app('xe.storage');
        $file = $storage->create('test', 'editor', 'restore.txt', 'private', null, $author);
        $other = $storage->create('other', 'editor', 'other.txt', 'private', null, $author);
        $other->user_id = app('xe.keygen')->generate();
        $other->save();
        $image = $storage->create(file_get_contents(__DIR__.'/../icon.png'), 'editor', 'photo.png', 'private', null, $author);
        $args = $this->postData($id) + ['_files' => [$image->id, $file->id, $file->id], '_coverId' => $image->id];
        $this->from('/board/create')->post('/board/store', array_merge($args, ['title' => '']))->assertRedirect('/board/create');
        $this->get('/board/create')->assertOk()->assertSeeInOrder([$image->id, $file->id]);

        $handler = app('xe.board.handler');
        $config = app('xe.board.config')->get($id);
        $article = $handler->add($args, $author, $config);
        self::assertSame($image->id, $handler->getThumb($article->id)->board_thumbnail_file_id);
        self::assertEqualsCanonicalizing([$image->id, $file->id], Board::findOrFail($article->id)->getFileIds());
        $args['_files'][] = $other->id;
        try {
            $handler->put($article, $args, $config);
            self::fail('Another member’s attachment was accepted.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertEqualsCanonicalizing([$image->id, $file->id], Board::findOrFail($article->id)->getFileIds());
    }
}

<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\User\Models\User;

class EditorAttachmentTest extends TestCase
{
    use DatabaseTransactions;

    private $author;
    private $handler;
    private $storage;
    private $config;
    private $args;
    private $article;
    private $body;
    private $outside;
    private $otherEditor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($this->author);
        $id = DB::table('instance_route')->where('url', 'board')->value('instance_id');
        $this->config = app('xe.board.config')->get($id);
        $this->handler = app('xe.board.handler');
        $this->storage = app('xe.storage');
        $this->body = $this->file('body', 'media_library');
        $this->outside = $this->file('outside', 'editor');
        $this->otherEditor = $this->file('summary', 'editor');
        $this->args = [
            'instance_id' => $id, 'slug' => bin2hex(random_bytes(8)), 'title' => 'Mixed '.bin2hex(random_bytes(8)),
            'content' => 'Post', '_hashTags' => [], '_files' => [$this->body->id],
        ];
        $article = $this->handler->add($this->args, $this->author, $this->config);
        $this->storage->bind($article->id, $this->outside);
        $this->storage->syncEditor($article->id, 'summary', [$this->otherEditor->id]);
        $this->article = Board::findOrFail($article->id);
    }

    private function file($name, $path)
    {
        return $this->storage->create($name, $path, $name.'.txt', 'private', null, $this->author);
    }

    private function editorIds(Board $post)
    {
        return array_column(app('xe.editor')->getFiles($post->id, $post->getInstanceId()), 'id');
    }

    public function testResavingAndClearingOnlyAffectsTheCurrentEditor()
    {
        $this->handler->put($this->article, $this->args, $this->config);
        self::assertSame([$this->body->id], $this->editorIds($this->article));
        $this->args['_files'] = [];
        $this->handler->put($this->article, $this->args, $this->config);
        self::assertFalse($this->storage->isAttached($this->article->id, $this->body));
        foreach ([$this->outside, $this->otherEditor] as $file) {
            self::assertTrue($this->storage->isAttached($this->article->id, $file));
            self::assertSame(1, (int) $file->fresh()->use_count);
        }
    }

    public function testUploaderCannotRestoreOrAdoptFilesLinkedByAnotherSource()
    {
        $this->args['_files'] = [$this->outside->id, $this->body->id, $this->otherEditor->id];
        $this->withSession(['_old_input' => $this->args])->get('/board/edit/'.$this->article->id)
            ->assertOk()->assertSee($this->body->id)
            ->assertDontSee($this->outside->id)->assertDontSee($this->otherEditor->id);
        try {
            $this->handler->put($this->article, $this->args, $this->config);
            self::fail('An outside attachment was accepted as a body file.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame([$this->body->id], $this->editorIds($this->article));
    }

    public function testCopyAndMoveKeepEditorOwnershipSeparate()
    {
        $destination = DB::table('instance_route')->where('url', 'notice')->value('instance_id');
        $config = app('xe.board.config')->get($destination);
        $this->handler->copy($this->article, $this->author, $config);
        $copy = Board::where('instance_id', $destination)->where('title', $this->args['title'])->sole();
        self::assertSame([$this->body->id], $this->editorIds($copy));
        self::assertSame([$this->body->id], $copy->getFileIds());

        $this->handler->move($this->article, $config, $this->config);
        self::assertSame([$this->body->id], $this->editorIds($this->article));
        self::assertTrue($this->storage->isAttached($this->article->id, $this->outside));
        self::assertSame([$this->otherEditor->id], array_column(app('xe.editor')->getFiles($this->article->id, 'summary'), 'id'));
    }
}

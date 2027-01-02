<?php

declare(strict_types=1);

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationUserTestCase;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\Plugins\Comment\Models\Target;
use Xpressengine\User\Models\User;

final class BoardCommentCleanupTest extends ApplicationUserTestCase
{
    public function test_board_removal_restores_parent_and_comment_then_retries_without_losing_shared_bytes(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $board = $this->board($user);
        $unrelated = $this->board($user);
        $comments = app('xe.comment');
        $comment = $this->writeComment($board, Board::class, $user);
        $keepComment = $this->writeComment($unrelated, Board::class, $user);
        $disk = Storage::fake('private');
        $storage = app('xe.storage');
        $file = $storage->create('keep-board-file', 'editor', 'shared.txt', 'private', null, $user);
        $storage->attach($comment->id, $file);
        $storage->attach($unrelated->id, $file);
        $config = app('xe.board.config')->get($board->instance_id);

        DB::beginTransaction();
        try {
            app('xe.board.handler')->remove($board, $config);
            self::assertFalse(Board::whereKey($board->id)->exists());
            self::assertFalse(Comment::whereKey($comment->id)->exists());
            self::assertFalse(Target::where('doc_id', $comment->id)->exists());
            $disk->assertExists($file->getPathname());
        } finally {
            DB::rollBack();
        }
        $board = Board::findOrFail($board->id);
        self::assertNotNull($comment->fresh());
        self::assertTrue(Target::where('doc_id', $comment->id)->exists());
        self::assertTrue($storage->isAttached($comment->id, $file));
        self::assertSame(2, (int) $file->fresh()->use_count);

        app('xe.board.handler')->remove($board, $config);
        self::assertFalse(Board::whereKey($board->id)->exists());
        self::assertFalse(Comment::whereKey($comment->id)->exists());
        self::assertTrue(Target::where('doc_id', $keepComment->id)->exists());
        self::assertTrue($storage->isAttached($unrelated->id, $file));
        self::assertSame(1, (int) $file->fresh()->use_count);
        self::assertSame('keep-board-file', $disk->get($file->getPathname()));
    }

    private function board(User $author): Board
    {
        $instance = DB::table('instance_route')->where('url', 'board')->value('instance_id');

        return app('xe.board.handler')->add([
            'instance_id' => $instance, 'title' => 'Target', 'slug' => bin2hex(random_bytes(8)),
            'content' => 'Body', 'allow_comment' => '1', '_hashTags' => [], '_files' => [],
        ], $author, app('xe.board.config')->get($instance));
    }

    private function writeComment($target, string $type, User $author): Comment
    {
        $handler = app('xe.comment');

        return $handler->create([
            'instance_id' => $handler->getInstanceId($target->getInstanceId()), 'target_type' => $type,
            'target_id' => $target->getUid(), 'target_author_id' => $author->id,
            'content' => 'Discussion', 'display' => Comment::DISPLAY_VISIBLE, 'format' => Comment::FORMAT_NONE,
        ], $author);
    }
}

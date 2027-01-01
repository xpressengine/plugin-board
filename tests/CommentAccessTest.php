<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\User\Models\User;

class CommentAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function testCommentCountOnLegacyBoardPostWithoutType()
    {
        $id = DB::table('instance_route')->where('url', 'board')
            ->where('module', 'module/board@board')->value('instance_id');
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        $post = app('xe.board.handler')->add([
            'instance_id' => $id,
            'title' => 'Comment counts',
            'content' => 'Body',
            'slug' => 'counts-' . bin2hex(random_bytes(8)),
            'allow_comment' => '1',
            '_hashTags' => [],
        ], $author, app('xe.board.config')->get($id));
        Board::division($id)->whereKey($post->id)->update(['type' => '']);

        $handler = app('xe.comment');
        $comment = $handler->create([
            'instance_id' => $handler->getInstanceId($id),
            'target_type' => Board::class,
            'target_id' => $post->id,
            'target_author_id' => $author->id,
            'content' => 'Visible comment',
            'format' => Comment::FORMAT_NONE,
            'display' => Comment::DISPLAY_VISIBLE,
        ], $author);
        self::assertSame(1, (int) Board::division($id)->findOrFail($post->id)->comment_count);
        $handler->trash($comment);
        self::assertSame(0, (int) Board::division($id)->findOrFail($post->id)->comment_count);
        $handler->restore($comment);
        self::assertSame(1, (int) Board::division($id)->findOrFail($post->id)->comment_count);
    }

    public function testCommentListFollowsParentVisibility()
    {
        $boardId = DB::table('instance_route')->where('url', 'board')
            ->where('module', 'module/board@board')->value('instance_id');
        $handler = app('xe.comment');
        $marker = 'comment-' . bin2hex(random_bytes(8));
        $author = new User;
        $author->forceFill([
            'display_name' => $marker,
            'login_id' => $marker,
            'email' => $marker . '@example.test',
            'rating' => 'user',
            'status' => 'activated',
            'password' => bcrypt($marker),
        ])->save();
        $post = app('xe.document')->add([
            'instance_id' => $boardId,
            'user_id' => $author->getId(),
            'user_type' => Board::USER_TYPE_USER,
            'writer' => $author->display_name,
            'title' => 'Parent',
            'content' => 'Public body',
        ]);
        $params = [
            'instance_id' => $handler->getInstanceId($boardId),
            'target_type' => Board::class,
            'target_id' => $post->id,
        ];
        $handler->create($params + [
            'target_author_id' => $post->user_id,
            'content' => $marker,
            'format' => Comment::FORMAT_NONE,
            'display' => Comment::DISPLAY_VISIBLE,
        ], $author);
        $url = route('comment::index', $params, false);
        $this->getJson($url)->assertOk()->assertSee($marker);

        foreach ([
            ['display', Board::DISPLAY_SECRET, 403],
            ['display', Board::DISPLAY_HIDDEN, 401],
            ['status', Board::STATUS_TRASH, 401],
            ['approved', Board::APPROVED_WAITING, 401],
            ['published', Board::PUBLISHED_RESERVED, 401],
        ] as [$field, $restricted, $status]) {
            $query = Board::division($boardId)->whereKey($post->id);
            $original = $query->value($field);
            $query->update([$field => $restricted]);
            $this->getJson($url)->assertStatus($status)->assertDontSee($marker);
            $query->update([$field => $original]);
        }

        $configs = app('xe.board.config');
        $config = $configs->get($boardId);
        $config->set('useConsultation', true);
        $configs->modify($config);
        $this->getJson($url)->assertUnauthorized()->assertDontSee($marker);
        $this->actingAs($author)->getJson($url)->assertOk()->assertSee($marker);
    }
}

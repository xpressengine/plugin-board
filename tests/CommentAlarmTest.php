<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ApplicationUserTestCase;
use Xpressengine\Plugins\Board\Components\Modules\BoardModule;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\Support\Notifications\Notice;
use Xpressengine\User\Models\Guest;
use Xpressengine\User\Models\User;

class CommentAlarmTest extends ApplicationUserTestCase
{
    private $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(NotificationSending::class, function ($event) {
            if ($event->notification instanceof Notice) {
                $this->messages[] = $event->notification->toMail($event->notifiable)->viewData;
            }
            return false;
        });
        BoardModule::registerCommentAlarmIntercept();
    }

    private function target($alarm = true)
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        $id = DB::table('instance_route')->where('url', 'board')->value('instance_id');
        $article = app('xe.board.handler')->add([
            'instance_id' => $id, 'title' => 'Discussion', 'content' => 'Test',
            'slug' => bin2hex(random_bytes(8)), 'use_alarm' => $alarm ? '1' : '0',
            'allow_comment' => '1', '_hashTags' => [], 'email' => 'recipient@example.test',
        ], $author, app('xe.board.config')->get($id));

        return [
            'instance_id' => app('xe.comment')->getInstanceId($id), 'target_type' => Board::class,
            'target_id' => $article->id, 'target_author_id' => $author->id,
            'content' => 'A & B', 'format' => Comment::FORMAT_NONE,
        ];
    }

    public function testOnlyPublicApprovedCommentsOnSubscribedPostsSendMail()
    {
        $writer = $this->user();
        $comments = app('xe.comment');
        $comments->create($this->target(false), $writer);
        $target = $this->target();
        foreach ([Comment::DISPLAY_SECRET, Comment::DISPLAY_HIDDEN] as $display) {
            $comments->create($target + ['display' => $display], $writer);
        }
        $comments->create($target + ['approved' => Comment::APPROVED_WAITING], $writer);
        self::assertSame([], $this->messages);

        $comments->create($target, $writer);
        self::assertCount(1, $this->messages);
        self::assertSame('recipient@example.test', $this->messages[0]['mail']);
        self::assertStringContainsString($writer->display_name, $this->messages[0]['contents']);
        self::assertStringContainsString('A &amp; B', $this->messages[0]['contents']);
    }

    public function testAnonymousReplyUsesOnlyItsSavedNameAndEscapesMarkup()
    {
        $target = $this->target();
        $comments = app('xe.comment');
        $parent = $comments->create($target, $this->user());
        $this->messages = [];
        $writer = $this->user();
        $comments->create($target + [
            'parent_id' => $parent->id, 'user_type' => Comment::USER_TYPE_ANONYMITY,
            'writer' => 'Anonymous <reader> & guest',
        ], $writer);
        self::assertCount(1, $this->messages);
        $body = $this->messages[0]['contents'];
        self::assertStringContainsString('Anonymous &lt;reader&gt; &amp; guest', $body);
        self::assertStringNotContainsString($writer->display_name, $body);
    }

    public function testGuestWithoutAccountOrEmailStillNotifiesThePostAuthor()
    {
        app('xe.comment')->create($this->target() + ['writer' => 'Visitor'], new Guest());
        self::assertCount(1, $this->messages);
        self::assertSame('recipient@example.test', $this->messages[0]['mail']);
    }
}

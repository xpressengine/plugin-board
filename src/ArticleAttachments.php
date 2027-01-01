<?php

namespace Xpressengine\Plugins\Board;

use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Storage\File;
use Xpressengine\User\UserInterface;

final class ArticleAttachments
{
    /**
     * Keep the submitted order. A file without an owner can only be kept on its existing post.
     *
     * @return File[] keyed by file ID
     */
    private static function allowed(array $ids, UserInterface $user, ?Board $post): array
    {
        if (!$ids) {
            return [];
        }

        $existing = $post ? array_flip($post->getFileIds()) : [];
        $owner = $user->getId();
        $files = File::whereIn('id', $ids)->where('site_key', \XeSite::getCurrentSiteKey())->get()->keyBy('id');
        $allowed = [];
        foreach ($ids as $id) {
            $file = $files->get($id);
            if ($file && (isset($existing[$id]) || ($owner && $file->user_id === $owner))) {
                $allowed[$id] = $file;
            }
        }

        return $allowed;
    }

    public static function validate(array $args, UserInterface $user, ?Board $post = null): array
    {
        $ids = (array) ($args['_files'] ?? []);
        abort_unless(array_filter($ids, 'is_string') === $ids, 422);
        $ids = array_values(array_unique($ids));
        $cover = $args['_coverId'] ?? null;
        $requested = $ids;
        if ($cover === '' || $cover === []) {
            $args['_coverId'] = $cover = null;
        }
        if ($cover !== null) {
            abort_unless(is_string($cover), 422);
            // Check standalone covers without attaching them to the article body.
            if (!in_array($cover, $requested, true)) {
                $requested[] = $cover;
            }
        }

        $files = self::allowed($requested, $user, $post);
        abort_unless(count($files) === count($requested), 403);
        if ($cover !== null) {
            abort_unless(strpos($files[$cover]->mime, 'image/') === 0, 422);
        }
        $args['_files'] = $ids;

        return $args;
    }

    public static function editor(string $instanceId, ?Board $post = null, ?string $cover = null): string
    {
        $args = ['content' => old('content', $post ? $post->content : null), 'cover' => true];
        if (!session()->hasOldInput('_files')) {
            return editor($instanceId, $args, $post ? $post->id : null, $cover);
        }

        $ids = array_filter((array) old('_files'), 'is_string');
        $files = self::allowed($ids, auth()->user(), $post);
        foreach ($files as $file) {
            $file->setAttribute('url', $file->url())->makeVisible('url');
        }
        $editor = app('xe.editor')->get($instanceId);
        $editor->setArguments($args);
        $editor->setFiles(array_values($files));
        $cover = old('_coverId');
        if (is_string($cover) && isset($files[$cover]) && strpos($files[$cover]->mime, 'image/') === 0) {
            $editor->setCover($cover);
        }

        return $editor->render();
    }
}

<?php

namespace Xpressengine\Plugins\Board;

use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Storage\File;
use Xpressengine\Storage\Repositories\FileRepository;
use Xpressengine\User\UserInterface;

final class ArticleAttachments
{
    /**
     * An explicit false means another source owns the link, even for the uploader.
     *
     * @return array<string, bool> Editor membership by linked file ID.
     */
    public static function editorMembership(Board $post): array
    {
        $links = app(FileRepository::class)->fetchAttachmentLinks($post->getKey());
        $membership = [];
        foreach ($links as $link) {
            $membership[$link->id] = FileRepository::belongsToEditor($link, $post->getInstanceId());
        }

        return $membership;
    }

    /**
     * @return array{0: File[], 1: File|null} Ordered body attachments and the cover, respectively.
     */
    private static function allowed(array $ids, ?string $cover, UserInterface $user, ?Board $post): array
    {
        if (!$ids && $cover === null) {
            return [[], null];
        }

        $requested = array_fill_keys($ids, true);
        if ($cover !== null && !isset($requested[$cover])) {
            $requested[$cover] = false;
        }

        $existing = $post ? self::editorMembership($post) : [];
        $files = File::whereIn('id', array_keys($requested))
            ->where('site_key', \XeSite::getCurrentSiteKey())->get()->keyBy('id');
        $attachments = [];
        $coverFile = null;
        foreach ($requested as $id => $inBody) {
            $file = $files->get($id);
            if (!$file) {
                continue;
            }

            $canAttach = $existing[$id] ?? $file->isOwnedBy($user);
            if ($inBody && $canAttach) {
                $attachments[] = $file;
            }
            // Keeping an existing cover does not grant permission to attach it to the body.
            if ($file->id === $cover && ($canAttach || ($post->thumb->board_thumbnail_file_id ?? null) === $cover)) {
                $coverFile = $file;
            }
        }

        return [$attachments, $coverFile];
    }

    public static function validate(array $args, UserInterface $user, ?Board $post = null): array
    {
        $ids = (array) ($args['_files'] ?? []);
        abort_unless(array_filter($ids, 'is_string') === $ids, 422);
        $ids = array_values(array_unique($ids));
        $cover = $args['_coverId'] ?? null;
        if ($cover === '' || $cover === []) {
            $args['_coverId'] = $cover = null;
        }
        abort_unless($cover === null || is_string($cover), 422);

        [$files, $coverFile] = self::allowed($ids, $cover, $user, $post);
        abort_unless(count($files) === count($ids), 403);
        if ($cover !== null) {
            abort_unless($coverFile !== null, 403);
            abort_unless(strpos($coverFile->mime, 'image/') === 0, 422);
        }
        $args['_files'] = $ids;

        return $args;
    }

    public static function editor(string $instanceId, ?Board $post = null, ?string $cover = null): string
    {
        $args = ['content' => old('content', $post ? $post->content : null), 'cover' => true];
        $old = session()->getOldInput();
        if (!array_key_exists('_files', $old) && !array_key_exists('_coverId', $old)) {
            return editor($instanceId, $args, $post ? $post->id : null, $cover);
        }

        $ids = array_filter((array) ($old['_files'] ?? []), 'is_string');
        $cover = $old['_coverId'] ?? null;
        [$files, $coverFile] = self::allowed($ids, is_string($cover) && $cover !== '' ? $cover : null, auth()->user(), $post);
        foreach ($files as $file) {
            $file->setAttribute('url', $file->url())->makeVisible('url');
        }
        $editor = app('xe.editor')->get($instanceId);
        $editor->setArguments($args);
        $editor->setFiles($files);
        if ($coverFile && strpos($coverFile->mime, 'image/') === 0) {
            $editor->setCover($coverFile->id);
        }

        return $editor->render();
    }
}

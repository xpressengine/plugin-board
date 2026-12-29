<?php

namespace Xpressengine\Plugins\Board\Components\Skins\Board\Gallery;

trait ResolvesGalleryImage
{
    protected static function getImagePathFromContent($content)
    {
        if (!preg_match('/<img[^>]*src="([^"]+)"[^>]*>/', $content, $matches)) {
            return '';
        }

        $path = $matches[1];
        $origin = request()->getSchemeAndHttpHost();

        return strpos($path, $origin.'/') === 0 ? substr($path, strlen($origin)) : $path;
    }
}

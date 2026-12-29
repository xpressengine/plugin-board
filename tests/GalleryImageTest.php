<?php

namespace Xpressengine\Plugins\Board\Tests;

use Illuminate\Http\Request;
use Tests\TestCase;
use Xpressengine\Plugins\Board\Components\Skins\Board\Gallery\GallerySkin;
use Xpressengine\Plugins\Board\Components\Skins\Board\XEGallery\XEGallery;

class GalleryImageTest extends TestCase
{
    public function testImageOriginFollowsTheRequestWithoutServerHost()
    {
        $previous = $_SERVER['HTTP_HOST'] ?? null;
        unset($_SERVER['HTTP_HOST']);
        try {
            foreach ([GallerySkin::class, XEGallery::class] as $skin) {
                $method = new \ReflectionMethod($skin, 'getImagePathFromContent');
                if (PHP_VERSION_ID < 80100) {
                    $method->setAccessible(true);
                }
                $this->app->instance('request', Request::create('https://site.test:8443/gallery'));
                $image = '<img src="https://site.test:8443/photo.jpg?size=2">';
                $this->assertSame('/photo.jpg?size=2', $method->invoke(null, $image));
                $this->assertSame('', $method->invoke(null, 'No image'));
                $this->app->instance('request', Request::create('https://site.test/gallery'));
                foreach (['/photo.jpg', 'https://site.test:8443/photo.jpg', 'https://site.test.other/photo.jpg',
                    'http://site.test/photo.jpg', 'https://cdn.test/?url=https://site.test/photo.jpg'] as $url) {
                    $this->assertSame($url, $method->invoke(null, '<img src="'.$url.'">'));
                }
            }
        } finally {
            if ($previous !== null) {
                $_SERVER['HTTP_HOST'] = $previous;
            }
        }
    }
}

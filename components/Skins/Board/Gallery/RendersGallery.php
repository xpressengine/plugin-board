<?php

namespace Xpressengine\Plugins\Board\Components\Skins\Board\Gallery;

trait RendersGallery
{
    public function render()
    {
        if (in_array($this->view, ['index', 'show'], true)) {
            // The controller has already fetched notices. Keep filtering and ordering local to this skin.
            $orders = $this->data['orders'] ?? $this->data['handler']->getOrders();
            if (!in_array('exceptNotice', array_column($orders, 'value'), true)) {
                $orders[] = ['value' => 'exceptNotice', 'text' => 'board::exceptNotice'];
            }
            $this->data['galleryOrders'] = $orders;

            if (isset($this->data['paginate'])) {
                static::attachThumbnail($this->data['paginate']);
            }
            if (isset($this->data['notices'])) {
                $order = request()->input('order_type', $this->data['config']->get('orderType'));
                if ($order === 'exceptNotice') {
                    $this->data['notices'] = [];
                } else {
                    static::attachThumbnail($this->data['notices']);
                }
            }
        }

        // A parent skin may temporarily select its own path for missing views or frames.
        $path = static::$path;
        try {
            return parent::render();
        } finally {
            static::$path = $path;
        }
    }
}

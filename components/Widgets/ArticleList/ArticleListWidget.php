<?php
/**
 * ListWidget
 *
 * PHP version 7
 *
 * @category    Board
 * @package     Xpressengine\Plugins\Board
 * @author      XE Developers <developers@xpressengine.com>
 * @copyright   2019 Copyright XEHub Corp. <https://www.xehub.io>
 * @license     http://www.gnu.org/licenses/lgpl-3.0-standalone.html LGPL
 * @link        https://xpressengine.io
 */

namespace Xpressengine\Plugins\Board\Components\Widgets\ArticleList;

use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use View;
use Xpressengine\Category\Models\Category;
use Xpressengine\Category\Models\CategoryItem;
use Xpressengine\Config\ConfigEntity;
use Xpressengine\Menu\Models\MenuItem;
use Xpressengine\Menu\Repositories\MenuItemRepository;
use Xpressengine\Plugins\Board\Components\Modules\BoardModule;
use Xpressengine\Plugins\Board\ConfigHandler;
use Xpressengine\Plugins\Board\Handler;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Board\UrlHandler;
use Xpressengine\Widget\AbstractWidget;

/**
 * ListWidget
 *
 * @category    Board
 * @package     Xpressengine\Plugins\Board
 * @author      XE Developers <developers@xpressengine.com>
 * @copyright   2019 Copyright XEHub Corp. <https://www.xehub.io>
 * @license     http://www.gnu.org/licenses/lgpl-3.0-standalone.html LGPL
 * @link        https://xpressengine.io
 */
class ArticleListWidget extends AbstractWidget
{
    /**
     * @var string
     */
    protected static $path = 'board/components/Widgets/ArticleList';

    /**
     * @var Handler;
     */
    protected $boardHandler;

    /**
     * @var ConfigHandler
     */
    protected $boardConfigHandler;

    /**
     * @var UrlHandler
     */
    protected $boardUrlHandler;

    /**
     * Article Lis tWidget __construct
     *
     * @param array|null $config
     */
    public function __construct(?array $config = null)
    {
        parent::__construct($config);

        $this->boardHandler = app('xe.board.handler');
        $this->boardConfigHandler = app('xe.board.config');
        $this->boardUrlHandler = app('xe.board.url');
    }

    /**
     * Get the evaluated contents of the object.
     *
     * @return string
     */
    public function render()
    {
        $widgetConfig = $this->setting();
        $title = $widgetConfig['@attributes']['title'];

        // board config
        $take = Arr::get($widgetConfig, 'take');
        $recent_date = (int)Arr::get($widgetConfig, 'recent_date', 0);
        $orderType = Arr::get($widgetConfig, 'order_type', '');
        $noticeInList = array_get($widgetConfig, 'noticeInList', array_get($widgetConfig, 'notice_type', 'withOutNotice'));

        // more
        $more = array_has($widgetConfig, 'more');
        $moreMenuItem = null;
        $moreBoardConfig = null;
        $urlMore = null;

        // pagination
        $pagination = array_has($widgetConfig, 'pagination');
        $pageName = Arr::get($widgetConfig, 'page_name');

        if (array_has($widgetConfig, 'board_id') === false) {
            $widgetConfig['board_id']['item'] = [];
        }

        $selectedCategories = (is_array($widgetConfig['board_id']) === true) ?
            $widgetConfig['board_id']['item'] :
            [$widgetConfig['board_id']];

        $selectedCategories = collect($selectedCategories);
        $selectedBoardIds = $this->getSelectedBoardIds($selectedCategories);
        $hasCategories = $selectedCategories->count() > $selectedBoardIds->count();
        $selectedCategoryItemIds = $this->getSelectedCategoryItemIds($selectedCategories);

        if (!$hasCategories && $selectedBoardIds->count() === 1) {
            $boardId = $selectedBoardIds->first();
            $query = Board::division($boardId)->newQuery();
            $config = $this->boardConfigHandler->get($boardId);
            // The default list query omits fields that are neither searchable nor sortable.
            if ($config && $config->get('documentGroup')) {
                $fields = app('xe.dynamicField');
                foreach ($this->boardConfigHandler->getDynamicFields($config) as $field) {
                    if ($field->get('use') && $fields->getConfigHandler()->isTableMethodCreate($field)) {
                        $fields->getByConfig($field)->join($query->getQuery());
                    }
                }
            }
        } else {
            $query = Board::query();
        }

        $query->where('type', BoardModule::getId());

        if ($selectedBoardIds->isNotEmpty()) {
            $query->whereIn('instance_id', $selectedBoardIds);
        }
        if ($hasCategories) {
            $query->whereHas('boardCategory', function ($query) use ($selectedCategoryItemIds) {
                $query->whereIn('item_id', $selectedCategoryItemIds);
            });
        }

        // display only my posts
        if (array_has($widgetConfig, 'display_my_posts')) {
            if (auth()->check()) {
                $query->where('user_id', auth()->id());
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // display only my favorite posts
        if (array_has($widgetConfig, 'display_favorite_posts')) {
            $targetUserId = auth()->id() ?: '';
            $query->whereHas('favoriteUsers', function ($query) use ($targetUserId) {
                $query->where('id', $targetUserId);
            });
        }

        switch ($noticeInList) {
            case 'onlyNotice':
                $query->notice();
                break;

            case 'on':
            case 'withNotice':
                $query->visibleWithNotice();
                break;

            default:
                $query->visible();
                break;
        }

        if(!$pagination) {
            $query->when(
                $take,
                function ($query, $take) {
                    $query->take($take);
                }
            );
        }

        $query->when(
            $recent_date !== 0,
            function ($query) use ($recent_date) {
                $current = Carbon::now();
                $after = $current->addDay(-1 * $recent_date)->startOfDay();
                $before = $current->addDay($recent_date)->endOfDay();

                $query->where(
                    ['created_at', '>=', $after],
                    ['created_at', '<=', $before]
                );
            }
        );

        $query->when(
            $orderType,
            function ($query, $orderType) {
                $query->when(
                    $orderType === '',
                    function ($query) {
                        $query->orderBy('head', 'desc');
                    }
                );

                $query->when(
                    $orderType === 'assent_count',
                    function ($query) {
                        $query->orderBy('assent_count', 'desc')->orderBy('head', 'desc');
                    }
                );

                $query->when(
                    $orderType === 'read_count',
                    function ($query) {
                        $query->orderBy('read_count', 'desc')->orderBy('head', 'desc');
                    }
                );

                $query->when(
                    $orderType === 'recentlyCreated',
                    function ($query) {
                        $query->orderBy(Board::CREATED_AT, 'desc')->orderBy('head', 'desc');
                    }
                );

                $query->when(
                    $orderType === 'recentlyUpdated',
                    function ($query) {
                        $query->orderBy(Board::UPDATED_AT, 'desc')->orderBy('head', 'desc');
                    }
                );

                $query->when(
                    $orderType === 'random',
                    function ($query) {
                        $query->inRandomOrder();
                    }
                );
            }
        );

        $query->with(['thumb', 'slug', 'boardCategory', 'boardCategory.categoryItem']);
        if($pagination) {
            $boardList = $query->paginate($take, ['*'], empty($pageName) ? 'page' : $pageName);
        } else {
            $boardList = $query->get();
        }

        $boardList->transform(function ($item) {
            $item->boardConfig = $this->boardConfigHandler->get($item->instance_id);
            $thumb = $item->thumb;

            if ($thumb !== null) {
                $item->setAttribute('target_id', $thumb->target_id);
                $item->setAttribute('board_thumbnail_file_id', $thumb->board_thumbnail_file_id);
                $item->setAttribute('board_thumbnail_external_path', $thumb->board_thumbnail_external_path);
                $item->setAttribute('board_thumbnail_path', $thumb->board_thumbnail_path);
            }

            return $item;
        });

        // more 더보기 처리
        if ($more && (!$hasCategories || $selectedCategoryItemIds->isNotEmpty())) {
            $moreMenuItem = $this->getMoreMenuItem($selectedBoardIds, $selectedCategoryItemIds);
        }
        $more = $moreMenuItem !== null;
        if ($more) {
            $moreBoardConfig = $this->boardConfigHandler->get($moreMenuItem->id);
            $params = [];
            if ($selectedCategoryItemIds->isNotEmpty()) {
                $params = $selectedCategoryItemIds->count() === 1
                    ? ['category_item_id' => $selectedCategoryItemIds->first()]
                    : ['category_item_ids' => $selectedCategoryItemIds->all()];
            }
            $urlMore = instance_route('index', $params, $moreMenuItem->id);
        }

        return $this->renderSkin(
            [
                'list' => $boardList,
                'boardConfig' => $moreBoardConfig,
                'menuItem' => $moreMenuItem,
                'widgetConfig' => $widgetConfig,
                'urlHandler' => $this->boardUrlHandler,
                'title' => $title,
                'more' => $more,
                'pagination' => $pagination,
                'boardIds' => $selectedBoardIds->toArray(),
                'categoryIds' => $selectedCategoryItemIds->toArray(),
                'urlMore' => $urlMore
            ]
        );
    }

    /**
     * Get Selected Board Ids
     *
     * @param Collection $selectedCategories
     * @return Collection
     */
    protected function getSelectedBoardIds(Collection $selectedCategories)
    {
        return $selectedCategories->filter(
            function ($item) {
                return starts_with($item, 'category.') === false;
            }
        );
    }

    /**
     * Get Selected Category Item Ids
     *
     * @param Collection $selectedCategories
     * @return Collection
     */
    protected function getSelectedCategoryItemIds(Collection $selectedCategories)
    {
        return $selectedCategories
            ->filter(
                function ($item) {
                    return starts_with($item, 'category.') === true;
                }
            )
            ->transform(function (string $id) {
                $item = CategoryItem::find(mb_substr($id, 9));

                if ($item === null) {
                    return [];
                }

                return $item->getDescendantTree(true)->getNodes()->pluck('id');
            })
            ->flatten()->unique()->values();
    }

    /**
     * Only link to a board when the selection identifies one unambiguous destination.
     *
     * @return MenuItem|null
     */
    protected function getMoreMenuItem(Collection $selectedBoardIds, Collection $selectedCategoryItemIds)
    {
        if ($selectedBoardIds->count() > 1) {
            return null;
        }

        $boardId = $selectedBoardIds->first();
        if ($selectedCategoryItemIds->isEmpty()) {
            return $boardId ? MenuItem::find($boardId) : null;
        }

        $categories = CategoryItem::whereIn('id', $selectedCategoryItemIds)->distinct()->pluck('category_id');
        if ($categories->count() !== 1) {
            return null;
        }

        $categoryId = (string) $categories->first();
        $configs = $boardId ? [$this->boardConfigHandler->get($boardId)] : $this->boardConfigHandler->gets();
        $destination = null;
        foreach ($configs as $config) {
            if (!$config || !$config->get('category') || (string) $config->get('categoryId') !== $categoryId) {
                continue;
            }
            if ($destination !== null) {
                return null;
            }
            $destination = $config->get('boardId');
        }

        return $destination ? MenuItem::find($destination) : null;
    }

    /**
     * 위젯 설정 페이지에 출력할 폼을 출력한다.
     *
     * @param array $args 설정값
     *
     * @return string
     */
    public function renderSetting(array $args = [])
    {
        return View::make(sprintf('%s/views/setting', static::$path), [
            'args' => $args,
            'boardList' => $this->getBoardList(),
        ]);
    }

    /**
     * get board list
     *
     * @return array
     */
    protected function getBoardList()
    {
        $configHandler = app('xe.board.config');
        $boards = $configHandler->gets();
        $boardList = [];

        /** @var ConfigEntity $config */
        foreach ($boards as $config) {
            $boardName = $config->get('boardName');
            if ($boardName === null || $boardName === '' || xe_trans($boardName) == null) {
                $menuItem = app(MenuItemRepository::class)->fetchIn([$config->get('boardId')], [])->first();
                $boardName = $menuItem->title ?? $config->get('boardId');
            }
            $categories = [];

            if ($config->get('category')) {
                $nodes = Category::find($config->get('categoryId'))->getTree()->getTreeNodes();

                $categories = $nodes->map(function ($item) {
                    return $this->getCategoryList($item);
                })->toArray();
            }

            $boardList[] = [
                'value' => $config->get('boardId'),
                'text' => $boardName,
                'categories' => $categories
            ];
        }
        return $boardList;
    }

    /**
     * get category list
     *
     * @param CategoryItem $categoryItem
     * @return array
     */
    private function getCategoryList(CategoryItem $categoryItem)
    {
        $result = [
            'id' => $categoryItem->id,
            'name' => xe_trans($categoryItem->word),
            'children' => []
        ];

        $categoryItem->getChildren()->each(function (CategoryItem $categoryItem) use (&$result) {
            $result['children'][] = $this->getCategoryList($categoryItem);
        });

        return $result;
    }
}

@if ($scriptInit)
    {{ XeFrontend::js('plugins/board/assets/js/BoardTags.js')->appendTo('body')->load() }}
@endif
<div id="{{ $id }}" class="{{ $class }}">
    <xe-board-tags data-tags="{{ $strTags }}" data-url="{{ $url }}">
        <input type="text" autocomplete="off" placeholder="{{ $placeholder }}" aria-label="{{ $placeholder }}">
    </xe-board-tags>
</div>
<style>
    .xe-select-label { height: auto; }
    xe-board-tags {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        min-height: 55px;
        border-bottom: 1px solid #e0e0e0;
    }
    xe-board-tags > input[type=text] {
        flex: 1 1 10rem;
        min-width: 0;
        border: 0;
        font-size: 14px;
        line-height: 25px;
    }
    xe-board-tags > button {
        background: #333;
        border: none;
        color: white;
        border-radius: 3px;
        padding: 4px 8px;
        line-height: 1.4;
        overflow-wrap: anywhere;
    }
</style>

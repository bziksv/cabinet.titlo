<style>
    /* moono-lisa на hover меняет border 0 → 1px и padding 4/6 → 3/5. При дробном масштабе экрана
       (125%, 150%) рамка рисуется тоньше 1px, кнопка «худеет», и группы тулбара перескакивают между рядами.
       Держим рамку всегда, меняем только цвет. */
    .cke .cke_toolgroup a.cke_button,
    .cke .cke_toolgroup a.cke_button:hover,
    .cke .cke_toolgroup a.cke_button:focus,
    .cke .cke_toolgroup a.cke_button:active {
        border: 1px solid transparent;
        padding: 3px 5px;
    }
    .cke .cke_toolgroup a.cke_button.cke_button_expandable,
    .cke .cke_toolgroup a.cke_button.cke_button_expandable:hover,
    .cke .cke_toolgroup a.cke_button.cke_button_expandable:focus,
    .cke .cke_toolgroup a.cke_button.cke_button_expandable:active {
        padding: 3px 4px;
    }
    .cke .cke_toolgroup a.cke_button.cke_button_on,
    .cke .cke_toolgroup a.cke_button.cke_button_off:hover,
    .cke .cke_toolgroup a.cke_button.cke_button_off:focus,
    .cke .cke_toolgroup a.cke_button.cke_button_off:active,
    .cke .cke_toolgroup a.cke_button.cke_button_disabled:focus {
        border-color: #bcbcbc;
    }
</style>
<script src="{{ asset('/plugins/ckeditor/ckeditor.js') }}" charset="utf-8"></script>
<script src="{{ asset('/plugins/ckeditor/adapters/jquery.js') }}" charset="utf-8"></script>
<script>
    // Иначе CKEditor вешает плавающий тулбар на любой contenteditable (блок подсветки Есенина и т.п.).
    if (window.CKEDITOR) {
        window.CKEDITOR.disableAutoInline = true;
        // Кнопка «Установка языка» ставит lang="…" на фрагмент; по умолчанию там арабский/французский/испанский.
        window.CKEDITOR.config.language_list = [
            'ru:Русский',
            'en:Английский',
            'uk:Украинский',
            'be:Белорусский',
            'kk:Казахский',
            'uz:Узбекский',
            'de:Немецкий',
            'fr:Французский',
            'es:Испанский',
            'it:Итальянский',
            'tr:Турецкий',
            'zh:Китайский',
        ];
    }
</script>

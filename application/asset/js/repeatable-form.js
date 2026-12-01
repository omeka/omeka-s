$(document).ready(function () {
    const updateButtons = function ($container) {
        const minRows = $container.data('minRows') || 0;
        const maxRows = $container.data('maxRows') || null;
        const count = $container.find('.repeatable-rows > li').length;

        $container.find('.repeatable-add').prop('disabled', maxRows !== null && count >= maxRows);
        $container.find('.repeatable-remove').prop('disabled', count <= minRows);
    };

    $('.repeatable-form-element').each(function () {
        const $container = $(this);
        if ($container.is('[data-sortable]')) {
            new Sortable($container.find('.repeatable-rows')[0], {
                draggable: 'li',
                handle: '.sortable-handle',
            });
        }
        updateButtons($container);
    });

    $('#content').on('click', '.repeatable-add', function () {
        const $container = $(this).closest('.repeatable-form-element');
        const index = $container.data('nextIndex');
        $container.data('nextIndex', index + 1);
        // template.content is a DocumentFragment, which jQuery cannot clone, so importNode is required.
        const template = $container.find('template.repeatable-row-template')[0];
        const row = document.importNode(template.content, true);
        // Name new rows after the hidden input's current name, since a surrounding
        // script may have renamed live inputs but can't reach the template. For
        // example, o:block[__blockIndex__][o:data][hero][__rowIndex__][image]
        // becomes o:block[4][o:data][hero][2][image].
        // Row numbers only need to be unique; the server reads rows in page order.
        const renderedName = $container.attr('data-name');
        const currentName = $container.children('input[type="hidden"]').attr('name');
        row.querySelectorAll('[name]').forEach(function (input) {
            const fieldPart = input.name.slice(renderedName.length).replace('[__rowIndex__]', '[' + index + ']');
            input.name = currentName + fieldPart;
        });
        $container.find('.repeatable-rows').append(row);
        updateButtons($container);
    });

    $('#content').on('click', '.repeatable-remove', function () {
        const $container = $(this).closest('.repeatable-form-element');
        $(this).closest('li').remove();
        updateButtons($container);
    });
});

define(['mage/translate'], function ($t) {
    'use strict';

    var locale = document.documentElement.lang.replace(/_/g, '-') || undefined,
        dateFormatter = new Intl.DateTimeFormat(locale, {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC'
        }),
        timeFormatter = new Intl.DateTimeFormat(locale, {
            hour: 'numeric',
            minute: 'numeric',
            timeZone: 'UTC'
        });

    function phrase(translation, first, second) {
        return translation.replace(/%[12]/g, function (placeholder) {
            return placeholder === '%1' ? first : second;
        });
    }

    return {
        phrase: phrase,
        date: function (date) {
            return dateFormatter.format(new Date(date + 'T00:00:00Z'));
        },
        window: function (slot) {
            var bounds = slot.split('-');

            return phrase(
                $t('%1 to %2'),
                timeFormatter.format(new Date('1970-01-01T' + bounds[0] + ':00Z')),
                timeFormatter.format(new Date('1970-01-01T' + bounds[1] + ':00Z'))
            );
        }
    };
});

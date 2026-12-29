/*
 * The date range boxes. A page calls
 *
 *   initDateRange('#date', { onChange: function (start, end) { ... } });
 *
 * The box holds "DD-MMM-YYYY - DD-MMM-YYYY", which the server reads. It stays
 * empty until the user chooses a range. Options, both of them optional:
 *
 *   onChange  runs after the box changes. start and end are "DD-MMM-YYYY", or
 *             empty after Clear.
 *   clear     shows Clear, which empties the box, in place of Cancel.
 *
 * templates/partials/date-ranges.phtml loads this file and its labels.
 */
(function ($) {
  'use strict';

  var FORMAT = 'DD-MMM-YYYY';
  var SEPARATOR = ' - ';

  function ranges(labels) {
    var list = {};
    list[labels.today] = [moment(), moment()];
    list[labels.yesterday] = [moment().subtract(1, 'days'), moment().subtract(1, 'days')];
    list[labels.last7Days] = [moment().subtract(6, 'days'), moment()];
    list[labels.last30Days] = [moment().subtract(29, 'days'), moment()];
    list[labels.thisMonth] = [moment().startOf('month'), moment().endOf('month')];
    list[labels.lastMonth] = [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')];
    list[labels.last6Months] = [moment().subtract(6, 'months'), moment()];
    list[labels.last12Months] = [moment().subtract(12, 'months'), moment()];
    list[labels.last18Months] = [moment().subtract(18, 'months'), moment()];
    list[labels.last2Years] = [moment().subtract(2, 'years'), moment()];
    return list;
  }

  // Names for the calendar only. The box keeps English month names, which the server reads.
  function names(language, options, dates) {
    var format = new Intl.DateTimeFormat(language, options);
    return dates.map(function (date) {
      return format.format(date).replace('.', '');
    });
  }

  function monthNames(language) {
    return names(language, { month: 'short' }, Array.from({ length: 12 }, function (_, month) {
      return new Date(2023, month, 1);
    }));
  }

  // 1 January 2023 is a Sunday, the first day of the calendar's week.
  function dayNames(language) {
    return names(language, { weekday: 'short' }, Array.from({ length: 7 }, function (_, day) {
      return new Date(2023, 0, 1 + day);
    }));
  }

  // Pages also fill, copy and empty the boxes, so the picker reads its box each time it opens.
  function readBox(box, picker) {
    var dates = box.value.split(SEPARATOR);
    var start = moment(dates[0], FORMAT, true);
    var end = moment(dates[1], FORMAT, true);
    if (!start.isValid() || !end.isValid()) {
      start = moment().subtract(29, 'days');
      end = moment();
    }
    picker.setStartDate(start);
    picker.setEndDate(end);
    picker.oldStartDate = picker.startDate.clone();
    picker.oldEndDate = picker.endDate.clone();
    picker.updateView();
  }

  window.initDateRange = function (selector, options) {
    var labels = window.dateRangeLabels;
    options = options || {};

    function change(box, start, end) {
      box.value = start ? start + SEPARATOR + end : '';
      if (options.onChange) {
        options.onChange(start, end);
      }
    }

    $(selector).daterangepicker({
      autoUpdateInput: false,
      showDropdowns: true,
      startDate: moment().subtract(29, 'days'),
      endDate: moment(),
      maxDate: moment(),
      ranges: ranges(labels),
      locale: {
        format: FORMAT,
        separator: SEPARATOR,
        applyLabel: labels.apply,
        cancelLabel: options.clear ? labels.clear : labels.cancel,
        customRangeLabel: labels.customRange,
        monthNames: monthNames(labels.language),
        daysOfWeek: dayNames(labels.language)
      }
    }).on('show.daterangepicker', function (event, picker) {
      readBox(this, picker);
    }).on('apply.daterangepicker', function (event, picker) {
      change(this, picker.startDate.format(FORMAT), picker.endDate.format(FORMAT));
    }).on('cancel.daterangepicker', function () {
      if (options.clear) {
        change(this, '', '');
      }
    });
  };
})(jQuery);

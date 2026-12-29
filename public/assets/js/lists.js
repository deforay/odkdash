/*
 * The lists. A page calls
 *
 *   var table = initList('#example', {
 *     url: '/users/index',
 *     columns: [{ className: 'center' }, { className: 'center', orderable: false }],
 *     order: [[0, 'desc']],
 *     filters: function () { return { level: $('#level').val() }; },
 *     onData: function (answer) { $('#total').text(answer.iTotalDisplayRecords); }
 *   });
 *
 * The server sends one page of rows at a time. filters and onData are optional.
 * filters gives the extra fields of each request. onData gets each answer
 * before the rows show. Other options, such as pageLength, go to DataTables.
 * table is the DataTables API: table.draw() reloads the list.
 *
 * A list whose rows are in the page calls $(...).DataTable() itself.
 * templates/partials/lists.phtml loads this file and sets window.listLabels.
 */
(function ($) {
  'use strict';

  $.extend(true, $.fn.dataTable.defaults, {
    language: window.listLabels,
    // DataTables has no option for the name that screen readers read for the page links.
    initComplete: function () {
      $(this.api().table().container()).find('.dt-paging nav').attr('aria-label', window.listLabels.pages);
    },
    layout: {
      topStart: 'pageLength',
      topEnd: 'search',
      bottomStart: 'info',
      bottomEnd: { paging: { type: 'simple_numbers' } }
    }
  });
  // A click on a heading changes the direction of the sort. It never removes the sort.
  $.fn.dataTable.defaults.column.orderSequence = ['asc', 'desc'];
  // The pages choose how a column lines up, not the kind of value in it.
  $.fn.dataTable.ext.type.className = {};

  // Dates such as 09-Jul-2026 sort by date in the lists whose rows are in the page.
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  function dateNumber(text) {
    var parts = /^\s*(\d{2})-([A-Z][a-z]{2})-(\d{4})\s*$/.exec(text);
    var month = parts ? MONTHS.indexOf(parts[2]) : -1;
    return month < 0 ? null : parts[3] * 10000 + month * 100 + Number(parts[1]);
  }

  $.fn.dataTable.type('odkdash-date', {
    detect: {
      oneOf: function (value) { return dateNumber(value) !== null; },
      allOf: function (value) { return value === '' || value === null || dateNumber(value) !== null; }
    },
    order: {
      pre: function (value) { return dateNumber(value) || 0; }
    }
  });

  // The fields of a request, under the names that src/Db/DataTables.php reads.
  function requestFields(request) {
    var fields = [
      { name: 'sEcho', value: request.draw },
      { name: 'iDisplayStart', value: request.start },
      { name: 'iDisplayLength', value: request.length },
      { name: 'sSearch', value: request.search.value },
      { name: 'iSortingCols', value: request.order.length }
    ];
    request.columns.forEach(function (column, i) {
      fields.push({ name: 'bSortable_' + i, value: column.orderable });
    });
    request.order.forEach(function (order, i) {
      fields.push({ name: 'iSortCol_' + i, value: order.column });
      fields.push({ name: 'sSortDir_' + i, value: order.dir });
    });
    return fields;
  }

  // The chosen values of a filter as fields that PHP reads as a list. A list
  // sent as one field is joined with commas, which splits a name that has one.
  window.listField = function (name, values) {
    var fields = {};
    (values || []).forEach(function (value, i) {
      fields[name + '[' + i + ']'] = value;
    });
    return fields;
  };

  window.initList = function (selector, options) {
    var url = options.url;
    var filters = options.filters || function () { return {}; };
    var onData = options.onData || function () {};
    var settings = $.extend({ processing: true, serverSide: true }, options, {
      ajax: function (request, showRows) {
        var fields = requestFields(request);
        $.each(filters(), function (name, value) {
          fields.push({ name: name, value: value });
        });
        $.ajax({
          url: url,
          type: 'POST',
          dataType: 'json',
          data: fields,
          success: function (answer) {
            onData(answer);
            showRows({
              draw: answer.sEcho,
              recordsTotal: answer.iTotalRecords,
              recordsFiltered: answer.iTotalDisplayRecords,
              data: answer.aaData
            });
          }
        });
      }
    });
    delete settings.url;
    delete settings.filters;
    delete settings.onData;
    return $(selector).DataTable(settings);
  };
})(jQuery);

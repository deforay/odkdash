/**
 * Pages cover themselves with $.blockUI() and uncover with $.unblockUI().
 * BlockBlock draws the card.
 */
(function ($) {
  'use strict';

  $.blockUI = function () { BlockBlock.show(); };
  $.unblockUI = function () { BlockBlock.hide(); };
})(jQuery);

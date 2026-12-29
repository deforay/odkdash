/**
 * The token list of Add User and Edit User.
 *
 * The form sends #token, the tokens as one text with commas. A user without a
 * token sees every audit, so text that is pasted or typed but not yet added
 * must not be lost: it becomes a token when the list closes, which a click on
 * Submit does. Escape cancels the text.
 */
(function ($) {
  'use strict';

  window.initTokenList = function (placeholder) {
    var list = $('#tokens');
    var picked = false;

    function add(text) {
      var chosen = list.val() || [];
      text.split(',').forEach(function (token) {
        token = token.trim();
        if (token === '' || chosen.indexOf(token) !== -1) {
          return;
        }
        var known = list.find('option').filter(function () { return this.value === token; });
        if (!known.length) {
          list.append(new Option(token, token));
        }
        chosen.push(token);
      });
      list.val(chosen).trigger('change');
    }

    list.on('change', function () {
      $('#token').val((list.val() || []).join(','));
    });
    list.mentat({ width: '100%', tags: true, countAfter: 0, tokenSeparators: [','], placeholder: placeholder });

    var box = list.next('.select2-container');
    box.on('paste', '.select2-search__field', function (e) {
      var pasted = e.originalEvent.clipboardData.getData('text');
      e.preventDefault();
      add(this.value.slice(0, this.selectionStart) + pasted + this.value.slice(this.selectionEnd));
      this.value = '';
    });
    // A row the user picks replaces the letters typed to find it. Letters typed
    // after that are a new token. Mentat stops this event, so listen before it.
    box[0].addEventListener('input', function () { picked = false; }, true);
    box[0].addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        box.find('.select2-search__field').val('');
      }
    }, true);
    list.on('select2:open', function () { picked = false; });
    list.on('select2:selecting', function () { picked = true; });
    list.on('select2:closing', function () {
      var field = box.find('.select2-search__field');
      var text = field.val() || '';
      if (!picked && text.trim() !== '') {
        field.val('');
        add(text);
      }
    });
  };
})(jQuery);
